<?php

namespace App\Service;

/**
 * Contract-aware starting points for Senior Gestão Empresarial ERP XT.
 *
 * These are deliberately only mapping presets. The endpoint, selected
 * WebService, credentials and ERP-specific codes remain stored per company
 * connection and are never embedded in application code.
 */
final class SeniorPurchasingContract
{
    /** @return array<string, array<string, mixed>> */
    public static function presets(string $process): array
    {
        return match ($process) {
            'requisitions' => [
                'senior-requisicao-agrupada' => self::requisition(),
            ],
            'requests' => [
                'senior-gerar-solicitacao' => self::request(),
            ],
            'purchase-orders' => [
                'senior-gravar-ordem' => self::order(),
            ],
            default => [],
        };
    }

    /** Prepare only this Senior contract; posted item values cannot change its scope. */
    public static function prepareRequisition(array $config, array $data): array
    {
        if (($config['preset'] ?? '') !== 'senior-requisicao-agrupada'
            || ($config['create_operation'] ?? '') !== 'requisicaoAgrupada'
            || ($config['method'] ?? '') !== 'webservice') return $data;
        foreach (['company_code', 'branch_code', 'external_identifier'] as $key) {
            if (!ctype_digit((string) ($data[$key] ?? '')) || (int) $data[$key] <= 0) {
                throw new \InvalidArgumentException('Confira empresa, filial e identificador da requisição antes de enviar.');
            }
        }
        $data['processing_type'] = '1';
        foreach ($data['items'] as &$item) {
            $product = ($item['type'] ?? 'product') === 'product';
            foreach (['company_code', 'branch_code', 'external_identifier', 'erp_requester_code'] as $key) $item[$key] = $data[$key];
            $item['application_user_code'] = $data['application_user_code'] ?? $data['erp_requester_code'];
            $item['product_type'] = $product ? 'P' : 'S';
            $item['reserve_stock'] = $product ? 'S' : 'N';
            $item['warehouse'] = $product ? $data['branch_code'].'-UC' : '';
            $item['transaction_code'] = '90250';
        }
        unset($item);
        return $data;
    }

    /** @return array<string, mixed>|null */
    public static function preset(string $process, string $key): ?array
    {
        return self::presets($process)[$key] ?? null;
    }

    /** @return array<string, mixed> */
    private static function requisition(): array
    {
        return [
            'label' => 'Senior XT · Requisição agrupada',
            'documentation' => 'https://documentacao.senior.com.br/gestaoempresarialerp/5.10.3/webservices/com_senior_g5_co_mcm_est_requisicoes.htm',
            'config' => [
                'preset' => 'senior-requisicao-agrupada',
                'method' => 'webservice',
                'purpose' => 'create',
                'create_operation' => 'requisicaoAgrupada',
                'verification' => ['enabled' => false, 'receipt_path' => 'result', 'receipt_mapping' => ['number' => 'numEme']],
                'item_notes_max_length' => 250,
                'soap_style' => 'named',
                'soap_user_path' => 'user',
                'soap_password_path' => 'password',
                'soap_encryption_path' => 'encryption',
                'payload_path' => 'parameters',
                'date_format' => 'd/m/Y',
                'header_path' => '',
                'header_collection' => false,
                'items_in_header' => false,
                'product_items_path' => 'requisicao',
                'service_items_path' => 'requisicao',
                'mapping' => [
                    'company_code' => 'codEmp',
                    'branch_code' => 'codFil',
                    'system_identifier' => 'identificadorSistema',
                    'processing_type' => 'tipoProcessamento',
                ],
                'root_mapping' => [],
                'item_mapping' => [
                    'company_code' => 'codEmp',
                    'branch_code' => 'codFil',
                    'external_identifier' => 'numDoc',
                    'product_code' => 'codPro',
                    'service_code' => 'codSer',
                    'product_type' => 'proSer',
                    'derivation' => 'codDer',
                    'warehouse' => 'codDep',
                    'reserve_stock' => 'resEst',
                    'quantity' => 'qtdEme',
                    'unit' => 'uniMed',
                    'estimated_unit_price' => 'preEme',
                    'transaction_code' => 'codTns',
                    'cost_center' => 'ccuRes',
                    'erp_requester_code' => 'usuSol',
                    'application_user_code' => 'usuRes',
                    'requested_date' => 'datEme',
                    'delivery_date' => 'datPrv',
                    'notes' => 'obsEme',
                ],
                'success_path' => 'result.erroExecucao',
                'success_operator' => 'empty',
                'success_value' => '',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function request(): array
    {
        return [
            'label' => 'Senior XT · Gerar solicitação de compra',
            'documentation' => 'https://documentacao.senior.com.br/gestaoempresarialerp/5.10.3/webservices/com_senior_g5_co_mcm_est_geracaosolicitacaocompra.htm',
            'config' => [
                'preset' => 'senior-gerar-solicitacao',
                'method' => 'webservice',
                'purpose' => 'create',
                'create_operation' => 'GerarSolicitacaoCompra',
                'soap_style' => 'named',
                'soap_user_path' => 'user',
                'soap_password_path' => 'password',
                'soap_encryption_path' => 'encryption',
                'payload_path' => 'parameters',
                'date_format' => 'd/m/Y',
                'mapping' => [
                    'company_code' => 'codEmp',
                    'branch_code' => 'codFil',
                    'request_number' => 'numSol',
                ],
                'item_mapping' => [
                    'sequence' => 'seqSol',
                    'product_code' => 'codPro',
                    'service_code' => 'codSer',
                    'derivation' => 'codDer',
                    'warehouse' => 'codDep',
                    'description' => 'cplPro',
                    'unit' => 'uniMed',
                    'quantity' => 'qtdSol',
                    'estimated_unit_price' => 'preSol',
                    'transaction_code' => 'codTns',
                    'cost_center' => 'ccuRes',
                    'erp_requester_code' => 'usuSol',
                    'application_user_code' => 'usuRes',
                    'requester_approval' => 'indAps',
                    'purchase_group' => 'codAgc',
                    'stock_group' => 'codAge',
                    'buyer_code' => 'usuCpr',
                    'customer_code' => 'codCli',
                    'asset_code' => 'codBem',
                    'main_asset_code' => 'bemPri',
                    'sales_branch' => 'filPed',
                    'sales_order_number' => 'numPed',
                    'sales_order_item' => 'seqIpd',
                    'delivery_date' => 'datPrv',
                    'notes' => 'obsSol',
                ],
                'product_items_path' => 'itensProduto',
                'service_items_path' => 'itensServico',
                'success_path' => 'result.erroExecucao',
                'success_operator' => 'empty',
                'success_value' => '',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function order(): array
    {
        return [
            'label' => 'Senior XT · Gravar ordem de compra',
            'documentation' => 'https://documentacao.senior.com.br/gestaoempresarialerp/5.10.3/webservices/com_senior_g5_co_mcm_cpr_ordemcompra.htm',
            'config' => [
                'preset' => 'senior-gravar-ordem',
                'method' => 'webservice',
                'purpose' => 'create',
                'create_operation' => 'GravarOrdensCompra',
                'soap_style' => 'named',
                'soap_user_path' => 'user',
                'soap_password_path' => 'password',
                'soap_encryption_path' => 'encryption',
                'payload_path' => 'parameters',
                'header_path' => 'dadosGerais',
                'header_collection' => true,
                'items_in_header' => true,
                'product_items_path' => 'produtos',
                'service_items_path' => 'servicos',
                'date_format' => 'd/m/Y',
                'mapping' => [
                    'company_code' => 'codEmp',
                    'branch_code' => 'codFil',
                    'supplier_code' => 'codFor',
                    'order_number' => 'numOcp',
                    'purchase_transaction_product' => 'tnsPro',
                    'purchase_transaction_service' => 'tnsSer',
                    'order_date' => 'datEmi',
                    'freight_total' => 'vlrFre',
                    'notes' => 'obsOcp',
                    'external_identifier' => 'ideExt',
                ],
                'root_mapping' => [
                    'processing_type' => 'tipoProcessamento',
                    'close_order' => 'fechaOC',
                    'system_identifier' => 'identificadorSistema',
                ],
                'item_mapping' => [
                    'quantity' => 'qtdPed',
                    'estimated_unit_price' => 'preUni',
                    'delivery_date' => 'datEnt',
                ],
                'product_item_mapping' => [
                    'sequence' => 'seqIpo',
                    'product_code' => 'codPro',
                    'derivation' => 'codDer',
                    'description' => 'cplIpo',
                    'warehouse' => 'codDep',
                    'unit' => 'uniMed',
                    'transaction_code' => 'tnsPro',
                ],
                'service_item_mapping' => [
                    'sequence' => 'seqIso',
                    'service_code' => 'codSer',
                    'description' => 'cplIso',
                    'unit' => 'uniMed',
                    'transaction_code' => 'tnsSer',
                ],
                'success_path' => 'result.erroExecucao',
                'success_operator' => 'empty',
                'success_value' => '',
            ],
        ];
    }

}
