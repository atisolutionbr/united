<?php

namespace App\Service;

/** Pure state transitions; persistence, authorization and locking belong to ProcurementStore. */
final class ProcurementFlow
{
    public const STATUS = ['pending' => 'Aguardando análise', 'analysis' => 'Em análise', 'approved' => 'Aprovada', 'rejected' => 'Rejeitada', 'rfq' => 'Em cotação', 'comparison' => 'Mapa comparativo', 'ordered' => 'Pedido emitido', 'paid' => 'Pago'];
    public const ACTIONS = ['replace' => 'Solicitar substituição', 'return-part' => 'Devolução parcial', 'return-item' => 'Devolução total do item', 'return-order' => 'Devolução total do pedido', 'missing' => 'Aguardar entrega complementar', 'discount' => 'Aceitar com desconto', 'quarantine' => 'Quarentena', 'block' => 'Bloquear pagamento', 'other' => 'Outra ação'];

    public static function text(array $input, string $key, bool $required = true): string
    {
        $value = $input[$key] ?? '';
        if (!is_scalar($value)) throw new \InvalidArgumentException('Campo inválido: '.$key);
        $value = trim((string) $value);
        if (($required && '' === $value) || mb_strlen($value) > 2000) throw new \InvalidArgumentException('Preencha corretamente: '.$key);
        return $value;
    }

    public static function number(array $input, string $key, bool $positive = false): float
    {
        $v = $input[$key] ?? null;
        if (!is_scalar($v) || !is_numeric($v) || !is_finite((float) $v) || (float) $v < 0 || ($positive && (float) $v <= 0) || (float) $v > 1000000000) throw new \InvalidArgumentException('Número inválido: '.$key);
        $value = round((float) $v, 4);
        if ($positive && $value <= 0) throw new \InvalidArgumentException('Precisão mínima de quantidade: 0,0001.');
        return $value;
    }

    public static function money(array $input, string $key, bool $positive = false): int
    {
        $value = (int) round(self::number($input, $key, $positive) * 100);
        if ($positive && $value < 1) throw new \InvalidArgumentException('Valor mínimo: R$ 0,01.');
        return $value;
    }
    public static function date(array $input, string $key): string
    {
        $v = self::text($input, $key); $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$date || $date->format('Y-m-d') !== $v) throw new \InvalidArgumentException('Data inválida: '.$key);
        return $v;
    }
    private static function check(bool $condition, string $message): void { if (!$condition) throw new \InvalidArgumentException($message); }

    public static function initial(array $document, array $input): array
    {
        $fallbackUnit = null;
        if (isset($input['unit']) && '' !== trim((string) $input['unit'])) $fallbackUnit = self::money($input, 'unit', true);
        $sourceItems = is_array($document['items'] ?? null) && array_is_list($document['items']) && [] !== $document['items'] ? $document['items'] : [[
            'sequence' => 1,
            'type' => 'product',
            'code' => $document['product'] ?? '',
            'description' => $document['_labels']['product'] ?? $document['product'] ?? '',
            'quantity' => $document['quantity'] ?? 0,
            'estimated_unit_price' => $fallbackUnit / 100,
        ]];
        $items = [];
        foreach ($sourceItems as $index => $item) {
            if (!is_array($item)) continue;
            $quantity = self::number($item, 'quantity', true);
            $estimated = isset($item['estimated_unit_price']) && is_numeric($item['estimated_unit_price']) && (float) $item['estimated_unit_price'] > 0
                ? (int) round((float) $item['estimated_unit_price'] * 100)
                : $fallbackUnit;
            if (null === $estimated || $estimated < 1) throw new \InvalidArgumentException('Informe o preço estimado do item '.($index + 1).' ou um valor unitário de referência.');
            $items[] = [
                'index' => count($items),
                'sequence' => (int) ($item['sequence'] ?? ($index + 1)),
                'type' => (string) ($item['type'] ?? 'product'),
                'code' => (string) ($item['code'] ?? $item['product_code'] ?? $item['service_code'] ?? ''),
                'description' => (string) ($item['description'] ?? $item['code'] ?? ''),
                'quantity' => $quantity,
                'unit' => (string) ($item['unit'] ?? ''),
                'estimated_unit' => $estimated,
                'warehouse' => (string) ($item['warehouse'] ?? ''),
                'delivery_date' => (string) ($item['delivery_date'] ?? ''),
            ];
        }
        self::check([] !== $items, 'A requisição precisa ter pelo menos um item válido.');
        $first = $items[0];
        $estimatedTotal = array_sum(array_map(static fn (array $item): int => (int) round($item['estimated_unit'] * $item['quantity']), $items));
        return ['status' => 'pending', 'description' => $first['description'], 'requester' => $document['_labels']['requester'] ?? $document['requester'], 'quantity' => $first['quantity'],
            'unit' => $first['estimated_unit'], 'items' => $items, 'estimated_total' => $estimatedTotal, 'budget' => self::money($input, 'budget'), 'cost_center' => self::text($input, 'cost_center'), 'category' => self::text($input, 'category'),
            'project' => $document['project'] ?? '', 'justification' => self::text($input, 'justification'), 'location' => $document['delivery_address'] ?? '', 'receipts' => [], 'invoices' => [], 'history' => []];
    }

    public static function accepted(array $s): float { return array_sum(array_column($s['receipts'], 'ok')); }
    public static function acceptedFor(array $s, int $item): float
    {
        return array_sum(array_map(static fn (array $receipt): float => (int) ($receipt['item'] ?? 0) === $item ? (float) $receipt['ok'] : 0.0, $s['receipts'] ?? []));
    }

    /** @return array<string, mixed>|null */
    private static function itemByIndex(array $s, int $item): ?array
    {
        foreach ($s['items'] ?? [] as $line) if (is_array($line) && (int) ($line['index'] ?? -1) === $item) return $line;

        return null;
    }
    public static function allItemsAccepted(array $s): bool
    {
        foreach ($s['items'] ?? [['index' => 0, 'quantity' => $s['quantity'] ?? 0]] as $item) if (self::acceptedFor($s, (int) ($item['index'] ?? 0)) + 0.00001 < (float) ($item['quantity'] ?? 0)) return false;

        return true;
    }
    public static function allBidsReceived(array $s): bool
    {
        $invited = $s['rfq']['suppliers'] ?? [];
        return $invited !== [] && array_diff($invited, array_keys($s['rfq']['bids'] ?? [])) === [];
    }
    public static function visibleState(array $s): array
    {
        if (isset($s['rfq']) && !self::allBidsReceived($s)) {
            foreach ($s['rfq']['bids'] as $id => $bid) $s['rfq']['bids'][$id] = ['supplier' => $bid['supplier'], 'sealed' => true];
        }
        return $s;
    }
    public static function blocked(array $s): bool { return count(array_filter($s['receipts'], static fn ($r) => ($r['defect'] > 0 || $r['missing'] > 0 || in_array($r['action'], ['block', 'quarantine', 'return-order', 'return-item', 'discount'], true)) && empty($r['resolution']))) > 0; }
    public static function match(array $s): array
    {
        $total = array_sum(array_column($s['invoices'], 'amount'));
        $order = $s['order']['total'] ?? 0;
        $delta = $order ? abs($total - $order) / $order * 100 : 100;
        return ['ok' => $order > 0 && $total > 0 && self::allItemsAccepted($s) && !self::blocked($s) && $delta <= 2.000001, 'total' => $total, 'delta' => round($delta, 2), 'accepted' => self::accepted($s), 'blocked' => self::blocked($s)];
    }

    /** @param array<string, mixed> $s @param array<string, mixed> $input @return list<array{item: int, unit: int, freight: int, lead: float}> */
    private static function bidItems(array $s, array $input): array
    {
        $stateItems = $s['items'] ?? [['index' => 0, 'quantity' => $s['quantity'] ?? 0]];
        $submitted = $input['bid_items'] ?? null;
        $items = [];
        foreach ($stateItems as $index => $stateItem) {
            $line = is_array($submitted) && isset($submitted[$index]) && is_array($submitted[$index]) ? $submitted[$index] : $input;
            $items[] = [
                'item' => (int) ($stateItem['index'] ?? $index),
                'unit' => self::money($line, 'unit', true),
                'freight' => self::money($line, 'freight'),
                'lead' => self::number($line, 'lead', true),
            ];
        }

        return $items;
    }

    /** @param array<string, mixed> $s @param array<string, mixed> $bid */
    private static function bidTotal(array $s, array $bid): int
    {
        $items = $s['items'] ?? [['index' => 0, 'quantity' => $s['quantity'] ?? 0]];
        $quoted = $bid['items'] ?? [['item' => 0, 'unit' => $bid['unit'] ?? 0, 'freight' => $bid['freight'] ?? 0]];
        $total = 0;
        foreach ($items as $index => $item) {
            $quote = $quoted[$index] ?? null;
            if (!is_array($quote)) throw new \InvalidArgumentException('A proposta não contém preço para todos os itens.');
            $total += (int) round((float) $quote['unit'] * (float) ($item['quantity'] ?? 0)) + (int) $quote['freight'];
        }

        return $total;
    }

    public static function transition(array $s, string $action, array $i, string $actor, string $today): array
    {
        $status = $s['status'];
        switch ($action) {
            case 'analysis': case 'approve': case 'reject':
                self::check(in_array($status, ['pending', 'analysis'], true), 'Esta requisição já recebeu decisão.');
                $s['decision_note'] = self::text($i, 'note');
                if ('approve' === $action) self::check(($s['estimated_total'] ?? $s['unit'] * $s['quantity']) <= $s['budget'], 'Valor acima do orçamento informado. Revise a requisição antes de aprovar.');
                $s['status'] = ['analysis' => 'analysis', 'approve' => 'approved', 'reject' => 'rejected'][$action];
                break;
            case 'rfq':
                self::check('approved' === $status, 'A requisição precisa estar aprovada.');
                $suppliers = array_values(array_unique(array_map('intval', (array) ($i['suppliers'] ?? []))));
                self::check(count($suppliers) >= 1 && count($suppliers) <= 100 && min($suppliers) > 0, 'Selecione fornecedores homologados.');
                $due = self::date($i, 'due'); self::check($due >= $today, 'Prazo de resposta já vencido.');
                $criterion = self::text($i, 'criterion'); self::check(in_array($criterion, ['Custo total', 'Menor preço', 'Prazo e preço'], true), 'Critério inválido.');
                $s['rfq'] = ['suppliers' => $suppliers, 'due' => $due, 'criterion' => $criterion, 'bids' => []]; $s['status'] = 'rfq';
                break;
            case 'bid':
                self::check('rfq' === $status && $s['rfq']['due'] >= $today, 'Cotação encerrada ou prazo vencido.');
                $supplier = (int) ($i['supplier'] ?? 0); self::check(in_array($supplier, $s['rfq']['suppliers'], true), 'Fornecedor não convidado.');
                $bidItems = self::bidItems($s, $i);
                $s['rfq']['bids'][(string) $supplier] = ['supplier' => $supplier, 'items' => $bidItems, 'unit' => $bidItems[0]['unit'], 'freight' => array_sum(array_column($bidItems, 'freight')), 'lead' => max(array_column($bidItems, 'lead')), 'payment' => self::text($i, 'payment'), 'valid_until' => self::date($i, 'valid_until'), 'notes' => self::text($i, 'notes', false)];
                $bid = $s['rfq']['bids'][(string) $supplier];
                $bid['total'] = self::bidTotal($s, $bid);
                $s['rfq']['bids'][(string) $supplier]['total'] = $bid['total'];
                self::check($bid['total'] <= 100000000000, 'Total da proposta excede o limite operacional.');
                self::check($bid['lead'] <= 3650 && floor($bid['lead']) === $bid['lead'], 'Prazo deve ser um número inteiro de dias, até 3650.');
                self::check($s['rfq']['bids'][(string) $supplier]['valid_until'] >= $today, 'Proposta já vencida.');
                break;
            case 'close':
                self::check('rfq' === $status && self::allBidsReceived($s), 'Aguarde a resposta de todos os fornecedores convidados antes de comparar.'); $s['status'] = 'comparison';
                break;
            case 'award':
                self::check('comparison' === $status && !isset($s['order']), 'Cotação não disponível para adjudicação.');
                $bid = $s['rfq']['bids'][(string) (int) ($i['supplier'] ?? 0)] ?? null;
                self::check($bid !== null && $bid['valid_until'] >= $today, 'Proposta ausente ou vencida.');
                $s['award_note'] = self::text($i, 'note');
                $s['order'] = $bid + ['date' => $today, 'expected' => (new \DateTimeImmutable($today))->modify('+'.(int) $bid['lead'].' days')->format('Y-m-d'), 'total' => (int) $bid['total']];
                $s['status'] = 'ordered';
                break;
            case 'draft': case 'receive':
                self::check('ordered' === $status && empty($s['payment']), 'Pedido indisponível para recebimento.');
                $item = filter_var($i['item'] ?? 0, FILTER_VALIDATE_INT);
                $selectedItem = $item !== false ? self::itemByIndex($s, $item) : null;
                self::check(null !== $selectedItem, 'Selecione um item válido para o recebimento.');
                $r = ['item' => $item, 'ok' => self::number($i, 'ok'), 'defect' => self::number($i, 'defect'), 'missing' => self::number($i, 'missing'), 'problem' => self::text($i, 'problem', false), 'packaging' => self::text($i, 'packaging'), 'defect_type' => self::text($i, 'defect_type'), 'severity' => self::text($i, 'severity'), 'responsible' => $actor, 'date' => self::date($i, 'date'), 'document' => self::text($i, 'document'), 'action' => self::text($i, 'action'), 'notes' => self::text($i, 'notes', false)];
                self::check(isset(self::ACTIONS[$r['action']]), 'Ação de recebimento inválida.');
                self::check($r['date'] <= $today, 'Recebimento não pode ter data futura.');
                $remaining = (float) (($selectedItem['quantity'] ?? $s['quantity']) - self::acceptedFor($s, $item));
                self::check($r['ok'] + $r['defect'] + $r['missing'] <= $remaining + 0.00001, 'Quantidades excedem o saldo aceito pendente.');
                if ($r['defect'] > 0 || $r['missing'] > 0) self::check('' !== $r['problem'], 'Descreva a divergência encontrada.');
                if (in_array($r['action'], ['return-order', 'return-item', 'quarantine'], true)) self::check($r['ok'] == 0, 'Itens devolvidos ou em quarentena não podem ser aceitos como OK.');
                if ('draft' === $action) $s['draft'] = $r;
                else { self::check($r['ok'] + $r['defect'] + $r['missing'] > 0, 'Informe as quantidades conferidas.'); $s['receipts'][] = $r; unset($s['draft']); }
                break;
            case 'resolve':
                self::check('ordered' === $status && empty($s['payment']), 'Pedido indisponível.');
                $index = filter_var($i['receipt'] ?? null, FILTER_VALIDATE_INT);
                self::check($index !== false && isset($s['receipts'][$index]) && empty($s['receipts'][$index]['resolution']), 'Ocorrência inexistente ou já resolvida.');
                $s['receipts'][$index]['resolution'] = self::text($i, 'note'); $s['receipts'][$index]['resolved_by'] = $actor;
                break;
            case 'invoice':
                self::check('ordered' === $status && empty($s['payment']), 'Pedido indisponível para fatura.');
                $number = self::text($i, 'number'); self::check(!in_array($number, array_column($s['invoices'], 'number'), true), 'Fatura já cadastrada neste pedido.');
                $s['invoices'][] = ['number' => $number, 'amount' => self::money($i, 'amount', true), 'due' => self::date($i, 'due')];
                break;
            case 'release':
                self::check('ordered' === $status && empty($s['payment']) && self::match($s)['ok'], 'Match bloqueado: confira saldo aceito, ocorrências e diferença máxima de 2%.');
                $s['payment'] = ['status' => 'scheduled', 'amount' => self::match($s)['total'], 'due' => self::date($i, 'due'), 'released_by' => $actor];
                break;
            case 'pay':
                self::check('scheduled' === ($s['payment']['status'] ?? '') && self::match($s)['ok'], 'Pagamento indisponível ou bloqueado.');
                $s['payment']['reference'] = self::text($i, 'reference'); $s['payment']['date'] = self::date($i, 'date');
                self::check($s['payment']['date'] <= $today, 'A data de pagamento não pode estar no futuro.');
                $s['payment']['status'] = 'paid'; $s['status'] = 'paid';
                break;
            case 'note': $s['notes'][] = ['text' => self::text($i, 'note'), 'actor' => $actor, 'date' => $today]; break;
            default: throw new \InvalidArgumentException('Ação desconhecida.');
        }
        $s['history'][] = ['action' => $action, 'actor' => $actor, 'date' => $today, 'note' => self::text($i, 'note', false)];
        return $s;
    }
}
