<?php

namespace App\Tests\Service;

use App\Service\SeniorPurchasingContract;
use PHPUnit\Framework\TestCase;

final class SeniorPurchasingContractTest extends TestCase
{
    public function testPresetsHaveNoEndpointOrCredentialAndKeepTheSeniorOperations(): void
    {
        $requisition = SeniorPurchasingContract::preset('requisitions', 'senior-requisicao-agrupada');
        $request = SeniorPurchasingContract::preset('requests', 'senior-gerar-solicitacao');
        $order = SeniorPurchasingContract::preset('purchase-orders', 'senior-gravar-ordem');

        self::assertSame('requisicaoAgrupada', $requisition['config']['create_operation']);
        self::assertSame('GerarSolicitacaoCompra', $request['config']['create_operation']);
        self::assertSame('GravarOrdensCompra', $order['config']['create_operation']);
        self::assertSame('itensProduto', $request['config']['product_items_path']);
        self::assertSame('itensServico', $request['config']['service_items_path']);
        self::assertSame('codTns', $request['config']['item_mapping']['transaction_code']);
        self::assertSame('usuSol', $request['config']['item_mapping']['erp_requester_code']);
        self::assertSame('indAps', $request['config']['item_mapping']['requester_approval']);
        self::assertSame('produtos', $order['config']['product_items_path']);
        self::assertSame('servicos', $order['config']['service_items_path']);
        foreach ([$requisition, $request, $order] as $preset) {
            self::assertArrayNotHasKey('endpoint', $preset['config']);
            self::assertArrayNotHasKey('password', $preset['config']);
            self::assertSame('empty', $preset['config']['success_operator']);
        }
    }
}
