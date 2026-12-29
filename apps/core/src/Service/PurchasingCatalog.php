<?php

namespace App\Service;

/** Describes KFlow360 purchasing documents independently from any ERP contract. */
final class PurchasingCatalog
{
    public const CARDS = [
        'requisitions' => 'Requisições', 'requests' => 'Solicitações', 'purchase-orders' => 'Ordens de Compra',
        'quotations' => 'Cotações', 'purchase-contracts' => 'Contrato de Compra', 'projects' => 'Projetos',
        'budgets' => 'Orçamentos/Propostas', 'invoices' => 'NF Entrada', 'payables' => 'C.Pagar',
        'receivables' => 'C.Receber', 'credit' => 'Análise de Crédito', 'sales-orders' => 'Pedido de Venda',
    ];

    public const DOCUMENT_KINDS = ['requests', 'requisitions', 'purchase-orders'];

    public const STAGES = [
        'need' => 'Suprimentos',
        'technical-validation' => 'Validação Técnica',
        'fiscal' => 'Fiscal',
        'technical-registration' => 'Cadastro Técnico',
        'logistics' => 'Logística',
        'compliance' => 'Compliance',
        'final-result' => 'Resultado Final',
        'erp-integration' => 'Integração ERP',
    ];

    public static function supportsDocument(string $kind): bool
    {
        return in_array($kind, self::DOCUMENT_KINDS, true);
    }

    /** Server-owned operational values. Never accept these from posted item fields. */
    public static function operationalDefaults(string $kind, string $branch): array
    {
        if (!in_array($kind, ['requests', 'requisitions'], true)) return [];
        $values = ['warehouse' => trim($branch) !== '' ? trim($branch).'-UC' : '', 'cost_center' => '', 'accounting_account' => '', 'financial_account' => ''];
        return $values + ($kind === 'requests' ? ['product_transaction' => '91400', 'service_transaction' => '91400'] : ['default_transaction' => '90250']);
    }

    /** Resolve the author's allocation before copying it to each routed item. */
    public static function needDefaults(string $kind, array $data): array
    {
        $defaults=self::operationalDefaults($kind,(string)$data['branch_code']);
        if (!empty($data['_platform_only']) || !empty($data['_department']) || !empty($data['_fixed_center'])) unset($defaults['cost_center']);
        return array_replace($data,$defaults);
    }

    public static function justification(array $items): string
    {
        $summary=implode(' · ',array_column($items,'notes'));
        if (mb_strlen($summary)>4000) throw new \InvalidArgumentException('As justificativas somadas ultrapassam 4.000 caracteres. Divida o pedido.');
        return MeaningfulObservation::validate($summary);
    }

    public static function requiresLocalReview(string $kind, array $data): bool
    {
        return !in_array($kind, ['requests', 'requisitions'], true) || !empty($data['new_product']) || !empty($data['approval_required']);
    }

    /** @return array<string, string> */
    public static function itemFields(): array
    {
        return [
            'company_code' => 'Empresa do documento',
            'branch_code' => 'Filial do documento',
            'external_identifier' => 'Número do documento no portal',
            'product_type' => 'Tipo do item (P/S)',
            'reserve_stock' => 'Reserva de estoque (S/N)',
            'sequence' => 'Sequência do item',
            'product_code' => 'Código do produto no ERP',
            'service_code' => 'Código do serviço no ERP',
            'description' => 'Descrição complementar',
            'derivation' => 'Derivação do produto',
            'warehouse' => 'Depósito / local',
            'unit' => 'Unidade de medida',
            'quantity' => 'Quantidade',
            'estimated_unit_price' => 'Preço unitário estimado',
            'transaction_code' => 'Transação do item',
            'cost_center' => 'Centro de custo do item',
            'accounting_account' => 'Conta contábil do item',
            'financial_account' => 'Conta financeira do item',
            'erp_requester_code' => 'Código do solicitante no ERP',
            'application_user_code' => 'Usuário de aplicação no ERP',
            'requester_approval' => 'Aprovação do solicitante',
            'purchase_group' => 'Agrupamento de compras',
            'stock_group' => 'Agrupamento de estoque',
            'buyer_code' => 'Usuário comprador',
            'customer_code' => 'Código do cliente',
            'asset_code' => 'Código do bem',
            'main_asset_code' => 'Bem principal',
            'sales_branch' => 'Filial do pedido de venda',
            'sales_order_number' => 'Número do pedido de venda',
            'sales_order_item' => 'Sequência do pedido de venda',
            'requested_date' => 'Data de emissão / necessidade',
            'delivery_date' => 'Previsão de entrega',
            'notes' => 'Observação do item',
        ];
    }

    /** @return array<string, array{label: string, type: string, required?: bool, options?: array<string, string>, default?: string}> */
    public static function fields(string $kind): array
    {
        $fields = [
            'new_product' => ['label' => 'Produto ou serviço ainda não existe no ERP?', 'type' => 'checkbox'],
            'product' => ['label' => 'Produto / descrição do item existente', 'type' => 'text'],
            'new_product_name' => ['label' => 'Nome proposto para o novo produto ou serviço', 'type' => 'text'],
            'new_product_unit' => ['label' => 'Unidade de medida proposta', 'type' => 'text'],
            'new_product_ncm' => ['label' => 'NCM proposto', 'type' => 'text'],
            'new_product_specification' => ['label' => 'Especificação técnica para o cadastro', 'type' => 'textarea'],
            'company_code' => ['label' => 'Código da empresa no ERP', 'type' => 'text', 'required' => true],
            'branch_code' => ['label' => 'Código da filial no ERP', 'type' => 'text', 'required' => true],
            'erp_requester_code' => ['label' => 'Código do solicitante no ERP', 'type' => 'text'],
            'requester' => ['label' => 'Solicitante', 'type' => 'text', 'required' => true],
            'document' => ['label' => 'Documento / referência interna', 'type' => 'text'],
            'cost_center' => ['label' => 'Centro de custo (CCU)', 'type' => 'text'],
            'accounting_account' => ['label' => 'Conta contábil', 'type' => 'text'],
            'financial_account' => ['label' => 'Conta financeira', 'type' => 'text'],
            'delivery_address' => ['label' => 'Endereço de entrega (se necessário)', 'type' => 'textarea'],
            'project' => ['label' => 'Projeto', 'type' => 'text'],
            'phase' => ['label' => 'Fase', 'type' => 'text'],
            'warehouse' => ['label' => 'Local (depósito)', 'type' => 'text'],
            'reserve_stock' => ['label' => 'Reserva de estoque?', 'type' => 'checkbox'],
            'notes' => ['label' => 'Justificativa / observações gerais', 'type' => 'textarea'],
            // Kept for legacy documents; the document editor derives them from its first item.
            'quantity' => ['label' => 'Qtd requisitada', 'type' => 'number', 'required' => true],
        ];

        if ('requisitions' === $kind) {
            $fields += [
                'application_user_code' => ['label' => 'Usuário de aplicação no ERP', 'type' => 'text'],
                'external_identifier' => ['label' => 'Identificador externo', 'type' => 'text'],
                'processing_type' => ['label' => 'Tipo de processamento', 'type' => 'select', 'required' => true, 'default' => '1', 'options' => ['1' => 'Inclusão', '2' => 'Alteração', '3' => 'Exclusão']],
                'operation_type' => ['label' => 'Tipo de operação', 'type' => 'select', 'required' => true, 'default' => 'R', 'options' => ['C' => 'Comprar', 'R' => 'Requisitar', 'D' => 'Devolver']],
                'default_transaction' => ['label' => 'Transação padrão dos itens', 'type' => 'text'],
                'system_identifier' => ['label' => 'Identificador do sistema integrador', 'type' => 'text', 'required' => true, 'default' => 'KFLOW360'],
                'request_date' => ['label' => 'Data da requisição', 'type' => 'date'],
            ];
        }

        if ('requests' === $kind) {
            $fields += [
                'request_date' => ['label' => 'Data da solicitação', 'type' => 'date'],
                'request_number' => ['label' => 'Número da solicitação', 'type' => 'text'],
                'need' => ['label' => 'Necessidade da compra', 'type' => 'textarea', 'required' => true],
                'specification' => ['label' => 'Especificação da área / profissional solicitante', 'type' => 'textarea', 'required' => true],
                'product_transaction' => ['label' => 'Transação padrão — produtos', 'type' => 'text'],
                'service_transaction' => ['label' => 'Transação padrão — serviços', 'type' => 'text'],
                'application_user_code' => ['label' => 'Usuário de aplicação no ERP', 'type' => 'text'],
                'requester_approval' => ['label' => 'Exige aprovação do solicitante?', 'type' => 'select', 'default' => 'N', 'options' => ['N' => 'Não', 'S' => 'Sim']],
                'central_stock' => ['label' => 'Estoque central / outros estoques consultados', 'type' => 'textarea'],
                'approval_required' => ['label' => 'Controle de aprovação no KFlow360?', 'type' => 'checkbox'],
            ];
        }

        if ('purchase-orders' === $kind) {
            $fields += [
                'order_number' => ['label' => 'Número da ordem de compra', 'type' => 'text'],
                'supplier_code' => ['label' => 'Código do fornecedor no ERP', 'type' => 'text', 'required' => true],
                'supplier_name' => ['label' => 'Fornecedor', 'type' => 'text', 'required' => true],
                'purchase_transaction_product' => ['label' => 'Transação de compra — produtos', 'type' => 'text'],
                'purchase_transaction_service' => ['label' => 'Transação de compra — serviços', 'type' => 'text'],
                'order_date' => ['label' => 'Data de emissão', 'type' => 'date'],
                'freight_total' => ['label' => 'Frete total estimado', 'type' => 'number'],
                'payment_term' => ['label' => 'Condição de pagamento', 'type' => 'text'],
                'close_order' => ['label' => 'Fechar ordem automaticamente?', 'type' => 'select', 'default' => '2', 'options' => ['1' => 'Sim', '2' => 'Não']],
                'processing_type' => ['label' => 'Tipo de processamento', 'type' => 'select', 'required' => true, 'default' => '1', 'options' => ['1' => 'Inclusão', '2' => 'Alteração', '3' => 'Cancelamento', '4' => 'Reabilitação / alteração']],
                'system_identifier' => ['label' => 'Identificador do sistema integrador', 'type' => 'text', 'required' => true, 'default' => 'KFLOW360'],
                'external_identifier' => ['label' => 'Identificador externo', 'type' => 'text'],
            ];
        }

        if (in_array($kind, ['requests', 'requisitions'], true)) {
            $fields['notes']['required'] = true;
            $fields['notes']['observation'] = true;
        }
        return $fields;
    }

    /** @return list<array<string, scalar>> */
    public static function validateItems(mixed $input, string $kind): array
    {
        if (!self::supportsDocument($kind) || !is_array($input) || !array_is_list($input) || [] === $input || count($input) > 100) {
            throw new \InvalidArgumentException('Adicione entre um e cem itens ao documento.');
        }

        $items = [];
        foreach ($input as $index => $raw) {
            if (!is_array($raw)) throw new \InvalidArgumentException('Item '.($index + 1).' inválido.');
            $type = strtolower(trim((string) ($raw['type'] ?? 'product')));
            if (!in_array($type, ['product', 'service'], true)) throw new \InvalidArgumentException('Tipo inválido no item '.($index + 1).'.');
            $newProduct = in_array((string) ($raw['new_product'] ?? ''), ['1', 'true', 'on'], true);
            $code = self::itemText($raw, 'code', 40, !$newProduct);
            $description = self::itemText($raw, 'description', 250, $newProduct);
            $unit = mb_strtoupper(self::itemText($raw, 'unit', 12, true));
            $quantity = self::itemNumber($raw, 'quantity', true, 5);
            $estimatedPrice = self::itemNumber($raw+['estimated_unit_price'=>1], 'estimated_unit_price', false, 6);
            $priority = self::itemText($raw, 'priority', 1, false);
            if ($priority === '') $priority = '1';
            if (!in_array($priority, ['1', '2', '3', '4', '5'], true)) {
                throw new \InvalidArgumentException('Selecione uma prioridade válida para o item '.($index + 1).'.');
            }
            $items[] = [
                'sequence' => $index + 1,
                'type' => $type,
                'new_product' => $newProduct ? '1' : '0',
                'code' => $code,
                'product_code' => 'product' === $type ? $code : '',
                'service_code' => 'service' === $type ? $code : '',
                'description' => $description,
                'derivation' => self::itemText($raw, 'derivation', 20, false),
                'derivation_selected' => filter_var($raw['derivation_selected']??false,FILTER_VALIDATE_BOOLEAN),
                'derivation_details' => array_map(static fn($value) => mb_substr((string) $value, 0, 250), array_intersect_key(array_filter(is_array($raw['derivation_details']??null)?$raw['derivation_details']:[], 'is_scalar'), array_flip(['value','label','codDer','desDer','codBar','codBa2','codRef']))),
                'derivation_keys' => array_intersect_key(is_array($raw['derivation_keys']??null)?array_filter($raw['derivation_keys'],'is_scalar'):[],array_flip(['family','origin_code','unit'])),
                'warehouse' => self::itemText($raw, 'warehouse', 30, false),
                'unit' => $unit,
                'quantity' => $quantity,
                'estimated_unit_price' => $estimatedPrice,
                'priority' => $priority,
                'department_choice'=>self::itemText($raw,'department_choice',2048,false),
                'transaction_code' => self::itemText($raw, 'transaction_code', 20, false),
                'cost_center' => self::itemText($raw, 'cost_center', 30, false),
                'accounting_account' => self::itemText($raw, 'accounting_account', 30, false),
                'financial_account' => self::itemText($raw, 'financial_account', 30, false),
                'application_user_code' => self::itemText($raw, 'application_user_code', 30, false),
                'requester_approval' => self::itemText($raw, 'requester_approval', 1, false),
                'purchase_group' => self::itemText($raw, 'purchase_group', 20, false),
                'stock_group' => self::itemText($raw, 'stock_group', 20, false),
                'buyer_code' => self::itemText($raw, 'buyer_code', 30, false),
                'customer_code' => self::itemText($raw, 'customer_code', 30, false),
                'asset_code' => self::itemText($raw, 'asset_code', 30, false),
                'main_asset_code' => self::itemText($raw, 'main_asset_code', 30, false),
                'sales_branch' => self::itemText($raw, 'sales_branch', 30, false),
                'sales_order_number' => self::itemText($raw, 'sales_order_number', 30, false),
                'sales_order_item' => self::itemText($raw, 'sales_order_item', 30, false),
                'requested_date' => self::itemDate($raw, 'requested_date', false),
                'delivery_date' => self::itemDate($raw, 'delivery_date', false),
                'notes' => MeaningfulObservation::validate(self::itemText($raw, 'notes', 1000, false)),
            ];
        }

        return $items;
    }

    /**
     * Applies the document defaults to item lines without overwriting a value
     * chosen specifically for that line. This mirrors ERP XT's header/item
     * behaviour while retaining a generic model for other ERPs.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, scalar>> $items
     * @return list<array<string, scalar>>
     */
    public static function applyItemDefaults(string $kind, array $data, array $items): array
    {
        $managed = self::operationalDefaults($kind, (string) ($data['branch_code'] ?? ''));
        $authorCenter = (string) ($data['cost_center'] ?? '');
        $data = array_replace($data, $managed);
        foreach ($items as &$item) {
            $isProduct = 'product' === ($item['type'] ?? 'product');
            $transaction = match ($kind) {
                'requests' => (string) ($data[$isProduct ? 'product_transaction' : 'service_transaction'] ?? ''),
                'requisitions' => (string) ($data['default_transaction'] ?? ''),
                'purchase-orders' => (string) ($data[$isProduct ? 'purchase_transaction_product' : 'purchase_transaction_service'] ?? ''),
                default => '',
            };
            $defaults = [
                'transaction_code' => $transaction,
                'cost_center' => (string) ($data['cost_center'] ?? ''),
                'accounting_account' => (string) ($data['accounting_account'] ?? ''),
                'financial_account' => (string) ($data['financial_account'] ?? ''),
                'erp_requester_code' => (string) ($data['erp_requester_code'] ?? ''),
                'application_user_code' => (string) ($data['application_user_code'] ?? ''),
                'requester_approval' => (string) ($data['requester_approval'] ?? ''),
                'notes' => (string) ($data['notes'] ?? ''),
                'requested_date' => (string) ($data['request_date'] ?? ''),
            ];
            foreach ($defaults as $field => $value) {
                if ('' === (string) ($item[$field] ?? '') && '' !== $value) $item[$field] = $value;
            }
            if ($managed) {
                $item['warehouse'] = $isProduct ? $managed['warehouse'] : '';
                $item['transaction_code'] = $transaction;
                foreach (['cost_center', 'accounting_account', 'financial_account'] as $field) $item[$field] = '';
                if (!empty($data['_platform_only']) || !empty($data['_department']) || !empty($data['_fixed_center'])) {
                    $item['cost_center']=$authorCenter;
                    $item['erp_requester_code']=$data['erp_requester_code'];
                }
                if (isset($item['_line_department'])) $item['cost_center']=$item['_line_department']['cost_center'];
                $item['requester_approval'] = 'N';
                $item['application_user_code'] = (string) ($data['application_user_code'] ?? '');
            }
        }
        unset($item);

        return $items;
    }

    /** @param array<string, mixed> $input @param array<string, array{label: string, type: string, required?: bool, options?: array<string, string>, default?: string}> $fields
     * @return array<string, string|int|float> */
    public static function validate(array $input, array $fields): array
    {
        $data = [];
        foreach ($fields as $key => $field) {
            // New-registration fields do not apply to an existing catalog item.
            if (str_starts_with($key, 'new_product_') && '1' !== (string) ($input['new_product'] ?? '0')) {
                continue;
            }
            $value = $input[$key] ?? ($field['default'] ?? '');
            if (!is_scalar($value)) throw new \InvalidArgumentException('Valor inválido em '.$field['label']);
            $value = trim((string) $value);
            if (($field['required'] ?? false) && '' === $value) throw new \InvalidArgumentException('Preencha '.$field['label']);
            if (mb_strlen($value) > 4000) throw new \InvalidArgumentException('Texto muito longo em '.$field['label']);
            if ('number' === $field['type'] && '' !== $value && (!is_numeric(str_replace(',', '.', $value)) || !is_finite((float) str_replace(',', '.', $value)) || (float) str_replace(',', '.', $value) < 0)) throw new \InvalidArgumentException('Informe um número válido em '.$field['label']);
            if (!empty($field['observation'])) $value = MeaningfulObservation::validate($value);
            if ('date' === $field['type'] && '' !== $value) self::validatedDate($value, $field['label']);
            if ('select' === $field['type'] && '' !== $value && !array_key_exists($value, $field['options'] ?? [])) throw new \InvalidArgumentException('Selecione uma opção válida em '.$field['label']);
            $data[$key] = match ($field['type']) {
                'checkbox' => '1' === $value ? 1 : 0,
                'number' => '' === $value ? 0.0 : (float) str_replace(',', '.', $value),
                default => $value,
            };
        }
        if (!empty($data['new_product'])) {
            if (mb_strlen(trim((string) ($data['new_product_name'] ?? ''))) < 3) throw new \InvalidArgumentException('Informe o nome proposto para o novo produto ou serviço.');
            if ('' === trim((string) ($data['new_product_unit'] ?? ''))) throw new \InvalidArgumentException('Informe a unidade de medida proposta.');
            $ncm = preg_replace('/\D+/', '', (string) ($data['new_product_ncm'] ?? ''));
            if ('' !== $ncm && !preg_match('/^\d{8}$/D', $ncm)) throw new \InvalidArgumentException('O NCM proposto deve conter oito dígitos ou ficar vazio para análise fiscal.');
            $data['new_product_ncm'] = $ncm;
            $data['product'] = trim((string) $data['new_product_name']);
        } elseif ('' === trim((string) ($data['product'] ?? ''))) {
            throw new \InvalidArgumentException('Selecione um produto existente ou marque que será necessário criar um novo cadastro.');
        }

        return $data;
    }

    /** @param array<string, mixed> $raw */
    private static function itemText(array $raw, string $field, int $max, bool $required): string
    {
        $value = $raw[$field] ?? '';
        if (!is_scalar($value)) throw new \InvalidArgumentException('Campo inválido no item: '.$field.'.');
        $value = trim((string) $value);
        if (($required && '' === $value) || mb_strlen($value) > $max) throw new \InvalidArgumentException('Preencha corretamente '.$field.' no item.');

        return $value;
    }

    /** @param array<string, mixed> $raw */
    private static function itemNumber(array $raw, string $field, bool $positive, int $precision): float
    {
        $value = $raw[$field] ?? '';
        if (!is_scalar($value)) throw new \InvalidArgumentException('Número inválido no item: '.$field.'.');
        $value = str_replace(',', '.', trim((string) $value));
        if ('' === $value) return 0.0;
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || ($positive && (float) $value <= 0)) throw new \InvalidArgumentException('Informe um número válido em '.$field.' do item.');

        return round((float) $value, $precision);
    }

    /** @param array<string, mixed> $raw */
    private static function itemDate(array $raw, string $field, bool $required): string
    {
        $value = $raw[$field] ?? '';
        if (!is_scalar($value)) throw new \InvalidArgumentException('Data inválida no item: '.$field.'.');
        $value = trim((string) $value);
        if ('' === $value && !$required) return '';
        self::validatedDate($value, $field);

        return $value;
    }

    private static function validatedDate(string $value, string $label): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new \InvalidArgumentException('Data inválida em '.$label.'.');
    }
}
