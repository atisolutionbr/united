<?php

namespace App\Service;

use App\Entity\ErpConnection;
use Doctrine\DBAL\Connection;

final class ProcurementStore
{
    public function __construct(private readonly Connection $db, private readonly OperationalAudit $audit, private readonly ConnectionSecretCipher $cipher) {}

    public function suppliers(int $connection): array
    {
        return $this->db->fetchAllAssociative('SELECT s.*, ROUND(AVG(r.rating),1) AS rating, COUNT(r.id) AS reviews FROM kflow_procurement_supplier s LEFT JOIN kflow_supplier_review r ON r.supplier_id=s.id AND r.connection_id=s.connection_id WHERE s.connection_id=? GROUP BY s.id ORDER BY s.name', [$connection]);
    }
    public function reviewSupplier(ErpConnection $c, int $supplier, int $actor, array $input): void
    {
        $rating = round(ProcurementFlow::number($input, 'rating', true), 1);
        if ($rating < .5 || $rating > 5) throw new \InvalidArgumentException('A avaliação deve ficar entre 0,5 e 5 estrelas.');
        $comment = ProcurementFlow::text($input, 'comment');
        if (!$this->db->fetchOne('SELECT id FROM kflow_procurement_supplier WHERE id=? AND connection_id=?', [$supplier,$c->getId()])) throw new \InvalidArgumentException('Fornecedor indisponível.');
        $this->db->insert('kflow_supplier_review',['connection_id'=>$c->getId(),'supplier_id'=>$supplier,'actor_id'=>$actor,'rating'=>$rating,'comment'=>$comment]);
        $this->audit->record('supplier.review','Fornecedor',(string)$supplier,$c->getCompany()?->getId(),[],['rating'=>$rating,'comment'=>$comment]);
    }
    public function supplier(ErpConnection $c, array $i): void
    {
        $score = ProcurementFlow::number($i, 'score');
        if ($score > 100 || floor($score) !== $score) throw new \InvalidArgumentException('Score deve ser inteiro entre 0 e 100.');
        $email = mb_substr(trim((string) ($i['email'] ?? '')), 0, 180);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Informe um e-mail válido para o convite.');
        $data = ['connection_id' => $c->getId(), 'name' => ProcurementFlow::text($i, 'name'), 'document' => ProcurementFlow::text($i, 'document'), 'category' => ProcurementFlow::text($i, 'category'), 'score' => (int) $score, 'email' => $email ?: null];
        if (mb_strlen($data['name']) > 180 || mb_strlen($data['document']) > 30 || mb_strlen($data['category']) > 120) throw new \InvalidArgumentException('Nome, documento ou categoria muito longo.');
        $this->db->transactional(function () use ($data, $c): void {
            if ($this->db->fetchOne('SELECT id FROM kflow_procurement_supplier WHERE connection_id = ? AND document = ?', [$c->getId(), $data['document']])) throw new \InvalidArgumentException('Fornecedor já cadastrado para esta conexão.');
            $inserted = $this->db->fetchOne('INSERT INTO kflow_procurement_supplier(connection_id, name, document, category, score, email) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(connection_id, document) DO NOTHING RETURNING id', array_values($data));
            if (!$inserted) throw new \InvalidArgumentException('Fornecedor já cadastrado para esta conexão.');
            $this->audit->record('procurement.supplier', 'Fornecedor convidado', null, $c->getCompany()?->getId(), [], $data);
        });
    }
    public function start(ErpConnection $c, int $documentId, array $input): int
    {
        return $this->db->transactional(function () use ($c, $documentId, $input): int {
            $doc = $this->db->fetchAssociative("SELECT * FROM kflow_document WHERE id = ? AND connection_id = ? AND kind IN ('requisitions', 'requests') FOR UPDATE", [$documentId, $c->getId()]);
            if (!$doc) throw new \InvalidArgumentException('Solicitação ou requisição não encontrada nesta empresa e ERP.');
            if ($doc['stage'] !== array_key_last(PurchasingCatalog::STAGES)) throw new \InvalidArgumentException('Conclua as etapas de validação da solicitação ou requisição antes de iniciar o processo de compras.');
            if (!in_array($doc['delivery_status'], ['draft', 'sent'], true)) throw new \InvalidArgumentException('O envio ao ERP exige conferência antes de iniciar a cotação.');
            $payload = json_decode((string) $doc['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (isset($payload['_approval_cycle']) && !PortalApproval::status($payload)['approved']) {
                throw new \InvalidArgumentException('Conclua as aprovações do documento no KFlow360 antes de iniciar a compra.');
            }
            if (!empty($payload['new_product']) && 'confirmed' !== ($payload['_registration_status'] ?? '')) throw new \InvalidArgumentException('O novo produto precisa concluir o fluxo e ser confirmado no ERP antes da cotação.');
            if ($this->db->fetchOne('SELECT id FROM kflow_procurement WHERE document_id = ?', [$documentId])) throw new \InvalidArgumentException('Este documento já tem um fluxo de compras.');
            $state = ProcurementFlow::initial($payload, $input);
            $id = (int) $this->db->fetchOne('INSERT INTO kflow_procurement (connection_id, document_id, state) VALUES (?, ?, ?) RETURNING id', [$c->getId(), $documentId, json_encode($state, JSON_THROW_ON_ERROR)]);
            $this->audit->record('procurement.start', 'Compras', (string) $id, $c->getCompany()?->getId(), [], $state + ['source_kind' => $doc['kind']]);
            return $id;
        });
    }
    public function get(int $connection, int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM kflow_procurement WHERE id = ? AND connection_id = ?', [$id, $connection]);
        if (!$row) throw new \InvalidArgumentException('Processo não encontrado nesta empresa e ERP.');
        $row['state'] = json_decode($row['state'], true, 512, JSON_THROW_ON_ERROR);
        return $row;
    }
    public function change(ErpConnection $c, int $id, int $revision, string $action, array $input, string $actor, ?int $actorId = null): void
    {
        $this->db->transactional(function () use ($c, $id, $revision, $action, $input, $actor, $actorId): void {
            $this->db->fetchOne('SELECT id FROM kflow_procurement WHERE id = ? AND connection_id = ? FOR UPDATE', [$id, $c->getId()]);
            $row = $this->get($c->getId(), $id);
            if ((int) $row['revision'] !== $revision) throw new \InvalidArgumentException('O processo foi atualizado. Recarregue antes de repetir a operação.');
            if (in_array($action,['approve','rfq','award'],true)) {
                $raw = $this->db->fetchOne('SELECT payload FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE',[$row['document_id'],$c->getId()]);
                $source = json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
                if (isset($source['_approval_cycle']) && !PortalApproval::status($source)['approved']) {
                    throw new \InvalidArgumentException('Conclua as aprovações da versão atual antes de prosseguir com a compra.');
                }
            }
            if (in_array($action, ['rfq', 'bid', 'award'], true)) {
                $ids = 'rfq' === $action ? (array) ($input['suppliers'] ?? []) : [$input['supplier'] ?? 0];
                foreach ($ids as $supplier) if (!$this->db->fetchOne('SELECT id FROM kflow_procurement_supplier WHERE id = ? AND connection_id = ? AND active = TRUE', [(int) $supplier, $c->getId()])) throw new \InvalidArgumentException('Fornecedor indisponível nesta empresa e ERP.');
            }
            $next = ProcurementFlow::transition($row['state'], $action, $input, $actor, date('Y-m-d'));
            if ('award' === $action) {
                $next['order']['document_id'] = $this->createOrderDocument($c, $row, $next, $actorId);
            }
            $this->db->update('kflow_procurement', ['state' => json_encode($next, JSON_THROW_ON_ERROR), 'revision' => $revision + 1, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id, 'connection_id' => $c->getId()]);
            if ('rfq' === $action) foreach ($next['rfq']['suppliers'] as $supplier) {
                $token = bin2hex(random_bytes(32));
                $this->db->executeStatement('INSERT INTO kflow_quote_invitation(procurement_id,supplier_id,token_hash,token_encrypted,expires_at) VALUES (?,?,?,?,?) ON CONFLICT(procurement_id,supplier_id) DO NOTHING', [$id, $supplier, hash('sha256', $token), $this->cipher->encrypt($token), $next['rfq']['due'].' 23:59:59']);
            }
            $this->audit->record('procurement.'.$action, 'Compras', (string) $id, $c->getCompany()?->getId(), $row['state'], $next);
        });
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $state */
    private function createOrderDocument(ErpConnection $connection, array $row, array $state, ?int $actorId): int
    {
        $source = $this->db->fetchAssociative('SELECT actor_id, payload FROM kflow_document WHERE id=? AND connection_id=?', [(int) $row['document_id'], $connection->getId()]);
        if (!$source) throw new \InvalidArgumentException('Documento de origem não encontrado para gerar a ordem de compra.');
        $sourcePayload = json_decode((string) $source['payload'], true, 512, JSON_THROW_ON_ERROR);
        $items = is_array($sourcePayload['items'] ?? null) && array_is_list($sourcePayload['items']) ? $sourcePayload['items'] : [[
            'sequence' => 1,
            'type' => 'product',
            'code' => $sourcePayload['product'] ?? '',
            'product_code' => $sourcePayload['product'] ?? '',
            'service_code' => '',
            'description' => $sourcePayload['_labels']['product'] ?? $sourcePayload['product'] ?? '',
            'quantity' => $sourcePayload['quantity'] ?? 0,
            'unit' => '',
            'estimated_unit_price' => ($state['order']['unit'] ?? 0) / 100,
        ]];
        $orderItems = $state['order']['items'] ?? [];
        foreach ($items as $index => &$item) {
            if (!is_array($item)) continue;
            $quote = $orderItems[$index] ?? [];
            if (isset($quote['unit'])) $item['estimated_unit_price'] = round(((float) $quote['unit']) / 100, 6);
            if (isset($quote['freight'])) $item['freight'] = round(((float) $quote['freight']) / 100, 6);
            $item['sequence'] = $index + 1;
        }
        unset($item);
        $supplier = $this->db->fetchAssociative('SELECT name, document FROM kflow_procurement_supplier WHERE id=? AND connection_id=?', [(int) ($state['order']['supplier'] ?? 0), $connection->getId()]) ?: [];
        $payload = [
            'source_document_id' => (int) $row['document_id'],
            'source_procurement_id' => (int) $row['id'],
            'company_code' => (string) ($sourcePayload['company_code'] ?? ''),
            'branch_code' => (string) ($sourcePayload['branch_code'] ?? ''),
            'requester' => (string) ($sourcePayload['requester'] ?? ''),
            'delivery_address' => (string) ($sourcePayload['delivery_address'] ?? ''),
            'cost_center' => (string) ($sourcePayload['cost_center'] ?? $state['cost_center'] ?? ''),
            'notes' => (string) ($state['award_note'] ?? $sourcePayload['notes'] ?? ''),
            'supplier_code' => '',
            'supplier_name' => (string) ($supplier['name'] ?? ''),
            'order_number' => '',
            'purchase_transaction_product' => '',
            'purchase_transaction_service' => '',
            'order_date' => (string) ($state['order']['date'] ?? date('Y-m-d')),
            'freight_total' => round(((float) ($state['order']['freight'] ?? 0)) / 100, 6),
            'payment_term' => (string) ($state['order']['payment'] ?? ''),
            'close_order' => '2',
            'processing_type' => '1',
            'system_identifier' => 'KFLOW360',
            'external_identifier' => (string) $row['id'],
            'items' => $items,
            'item_count' => count($items),
            'estimated_total' => round(((float) ($state['order']['total'] ?? 0)) / 100, 6),
            'product' => (string) ($items[0]['description'] ?? $items[0]['code'] ?? ''),
            'quantity' => (float) ($items[0]['quantity'] ?? 0),
            '_labels' => ['product' => (string) ($items[0]['description'] ?? $items[0]['code'] ?? '')],
        ];
        $id = $this->db->fetchOne('INSERT INTO kflow_document(connection_id,kind,actor_id,payload,stage,delivery_status,request_key) VALUES (?,?,?,?,?,?,?) RETURNING id', [
            $connection->getId(),
            'purchase-orders',
            $actorId ?: (int) $source['actor_id'],
            json_encode($payload, JSON_THROW_ON_ERROR),
            'erp-integration',
            'draft',
            bin2hex(random_bytes(24)),
        ]);
        if (!$id) throw new \RuntimeException('Não foi possível preparar a ordem de compra para integração.');

        $this->audit->record('procurement.order.prepared', 'Ordem de compra', (string) $id, $connection->getCompany()?->getId(), [], ['source_procurement' => (int) $row['id']]);

        return (int) $id;
    }
    public function invitations(int $connection, int $procurement): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT i.*, s.name, s.email FROM kflow_quote_invitation i JOIN kflow_procurement p ON p.id=i.procurement_id JOIN kflow_procurement_supplier s ON s.id=i.supplier_id WHERE p.connection_id=? AND p.id=? ORDER BY s.name', [$connection, $procurement]);
        foreach ($rows as &$row) $row['token'] = $this->cipher->decrypt($row['token_encrypted']);
        return $rows;
    }
    public function submitExternalBid(string $token, array $input, string $actor): array
    {
        return $this->db->transactional(function () use ($token, $input, $actor): array {
            $invitation = $this->db->fetchAssociative('SELECT i.*, p.connection_id, p.state, p.revision, c.company_id FROM kflow_quote_invitation i JOIN kflow_procurement p ON p.id=i.procurement_id JOIN erp_connection c ON c.id=p.connection_id WHERE i.token_hash=? FOR UPDATE', [hash('sha256', $token)]);
            if (!$invitation || $invitation['expires_at'] < date('Y-m-d H:i:s')) throw new \InvalidArgumentException('Convite inválido ou expirado.');
            $state = json_decode($invitation['state'], true, 512, JSON_THROW_ON_ERROR);
            $input['supplier'] = (int) $invitation['supplier_id'];
            $next = ProcurementFlow::transition($state, 'bid', $input, $actor, date('Y-m-d'));
            $this->db->update('kflow_procurement', ['state'=>json_encode($next, JSON_THROW_ON_ERROR),'revision'=>(int)$invitation['revision']+1,'updated_at'=>date('Y-m-d H:i:s')], ['id'=>$invitation['procurement_id'],'connection_id'=>$invitation['connection_id']]);
            $this->db->update('kflow_quote_invitation', ['submitted_at'=>date('Y-m-d H:i:s')], ['id'=>$invitation['id']]);
            $this->audit->record('procurement.bid.external', 'Compras', (string)$invitation['procurement_id'], (int)$invitation['company_id'], ProcurementFlow::visibleState($state), ProcurementFlow::visibleState($next));
            return $invitation + ['state'=>$next];
        });
    }
    public function listing(int $connection, string $view, string $search, int $page): array
    {
        $condition = match ($view) {
            'rfq' => "p.state->>'status' IN ('approved', 'rfq', 'comparison', 'ordered', 'paid')",
            'portal' => "p.state->>'status' = 'rfq'", 'comparison' => "p.state->>'status' IN ('comparison','ordered','paid')",
            'orders', 'receipts', 'invoices' => "jsonb_exists(p.state, 'order')", 'payments' => "jsonb_exists(p.state, 'payment')",
            'approvals' => "p.state->>'status' IN ('pending','analysis')", default => 'TRUE',
        };
        $where = 'p.connection_id = ? AND '.$condition." AND (p.state->>'description' ILIKE ? OR CAST(p.document_id AS TEXT) = ?)";
        $args = [$connection, '%'.$search.'%', $search];
        $from = ' FROM kflow_procurement p JOIN kflow_document d ON d.id = p.document_id AND d.connection_id = p.connection_id WHERE ';
        $total = (int) $this->db->fetchOne('SELECT COUNT(*)'.$from.$where, $args);
        $rows = $this->db->fetchAllAssociative('SELECT p.*, d.kind AS document_kind'.$from.$where.' ORDER BY p.id DESC LIMIT 15 OFFSET '.(($page - 1) * 15), $args);
        foreach ($rows as &$row) { $row['state'] = ProcurementFlow::visibleState(json_decode($row['state'], true, 512, JSON_THROW_ON_ERROR)); $row['match'] = ProcurementFlow::match($row['state']); }
        return ['rows' => $rows, 'total' => $total];
    }
    public function metrics(int $connection): array
    {
        return $this->db->fetchAssociative("SELECT COUNT(*) FILTER (WHERE state->>'status' NOT IN ('rejected','paid')) AS opened, COUNT(*) FILTER (WHERE state->>'status' IN ('pending','analysis')) AS approvals, COUNT(*) FILTER (WHERE state->>'status' = 'rfq') AS rfqs, COUNT(*) FILTER (WHERE state->>'status' = 'ordered') AS orders, COALESCE(SUM((COALESCE(state->>'estimated_total', ((state->>'unit')::numeric * (state->>'quantity')::numeric)::text))::numeric - (state->'order'->>'total')::numeric) FILTER (WHERE jsonb_exists(state, 'order')), 0) AS saving FROM kflow_procurement WHERE connection_id = ?", [$connection]);
    }
}
