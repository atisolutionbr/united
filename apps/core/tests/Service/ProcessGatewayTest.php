<?php

namespace App\Tests\Service;

use App\Entity\{Company, ErpConnection};
use App\Service\{ProcessGateway, DatabaseSchemaInspector, ConnectionSecretCipher};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProcessGatewayTest extends TestCase
{
    private function connection(): ErpConnection
    {
        $c = new ErpConnection(new Company('Fixture'), 'Fixture');
        $c->setSettingsForMethod('api', ['endpoint' => 'https://fixture.invalid', 'authentication' => 'bearer']);
        return $c;
    }
    private function gateway(MockHttpClient $http): ProcessGateway
    {
        $cipher = new ConnectionSecretCipher('test-only');
        return new ProcessGateway(new DatabaseSchemaInspector($cipher), $cipher, new \App\Service\WebServiceTransport(), $http);
    }
    private function config(): array
    {
        return ['method' => 'api', 'purpose' => 'approval', 'mapping' => ['id' => 'id', 'description' => 'name'], 'key_columns' => 'company,id', 'status_column' => 'status', 'pending_value' => 'P', 'approved_value' => 'A', 'rejected_value' => 'R', 'list_operation' => '/orders', 'decision_operation' => '/decision', 'items_path' => 'data.items', 'total_path' => 'data.total', 'success_path' => 'success', 'success_value' => 'true'];
    }
    public function testApiUsesFifteenRowsAndMappedCompositeKey(): void
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            self::assertSame('GET', $method);
            self::assertStringContainsString('page_size=15', $url);
            return new MockResponse('{"data":{"items":[{"company":1,"id":3,"name":"Cotação"}],"total":31}}');
        });
        $result = $this->gateway($http)->list($this->connection(), $this->config(), 2);
        self::assertSame(31, $result['total']);
        self::assertSame(['company' => 1, 'id' => 3], $result['rows'][0]['keys']);
    }
    public function testDecisionSendsExpectedStatusAndChecksBusinessSuccess(): void
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            self::assertSame('POST', $method);
            $body = json_decode($options['body'], true);
            self::assertSame('A', $body['status']);
            self::assertSame('P', $body['expected_status']);
            return new MockResponse('{"success":false}');
        });
        $this->expectException(\RuntimeException::class);
        $this->gateway($http)->decide($this->connection(), $this->config(), ['company' => 1, 'id' => 3], 'approve', 'test-id');
    }
    public function testIncompleteCompositeKeyNeverSends(): void
    {
        $http = new MockHttpClient(static function () { self::fail('Incomplete keys must never reach the ERP.'); });
        $this->expectException(\InvalidArgumentException::class);
        $this->gateway($http)->decide($this->connection(), $this->config(), ['id' => 3], 'approve', 'test-id');
    }
    public function testCreateMapsOnlySelectedFieldsAndChecksConfirmation(): void
    {
        $config = ['method' => 'api', 'purpose' => 'create', 'mapping' => ['product' => 'request.product'], 'create_operation' => '/requests', 'success_path' => 'ok', 'success_value' => 'true'];
        $http = new MockHttpClient(function ($method, $url, $options) {
            self::assertSame(['request' => ['product' => 'P1']], json_decode($options['body'], true));
            return new MockResponse('{"ok":true}');
        });
        self::assertSame('ERP confirmou o resultado configurado.', $this->gateway($http)->create($this->connection(), $config, ['product' => 'P1', 'ignored' => 'secret'], 'test-id'));
    }

    public function testCreateKeepsProductAndServiceLinesInTheirConfiguredCollections(): void
    {
        $config = [
            'method' => 'api', 'purpose' => 'create', 'create_operation' => '/purchase-orders',
            'payload_path' => 'parameters', 'header_path' => 'dadosGerais', 'header_collection' => true, 'items_in_header' => true,
            'product_items_path' => 'produtos', 'service_items_path' => 'servicos', 'date_format' => 'd/m/Y',
            'mapping' => ['company_code' => 'codEmp', 'branch_code' => 'codFil', 'supplier_code' => 'codFor'],
            'root_mapping' => ['system_identifier' => 'identificadorSistema'],
            'item_mapping' => ['quantity' => 'qtdPed', 'estimated_unit_price' => 'preUni', 'delivery_date' => 'datEnt'],
            'product_item_mapping' => ['sequence' => 'seqIpo', 'product_code' => 'codPro'],
            'service_item_mapping' => ['sequence' => 'seqIso', 'service_code' => 'codSer'],
            'success_path' => 'ok', 'success_value' => 'true',
        ];
        $http = new MockHttpClient(function ($method, $url, $options) {
            self::assertSame('POST', $method);
            self::assertSame([
                'parameters' => [
                    'identificadorSistema' => 'KFLOW360',
                    'dadosGerais' => [[
                        'codEmp' => '1', 'codFil' => '1', 'codFor' => 'F-10',
                        'produtos' => [['qtdPed' => 2, 'preUni' => 12.5, 'datEnt' => '20/11/2026', 'seqIpo' => 1, 'codPro' => 'P-10']],
                        'servicos' => [['qtdPed' => 1, 'preUni' => 30, 'datEnt' => '21/11/2026', 'seqIso' => 2, 'codSer' => 'S-20']],
                    ]],
                ],
            ], json_decode($options['body'], true));
            return new MockResponse('{"ok":true}');
        });
        $data = [
            'company_code' => '1', 'branch_code' => '1', 'supplier_code' => 'F-10', 'system_identifier' => 'KFLOW360',
            'items' => [
                ['type' => 'product', 'sequence' => 1, 'product_code' => 'P-10', 'quantity' => 2, 'estimated_unit_price' => 12.5, 'delivery_date' => '2026-11-20'],
                ['type' => 'service', 'sequence' => 2, 'service_code' => 'S-20', 'quantity' => 1, 'estimated_unit_price' => 30, 'delivery_date' => '2026-11-21'],
            ],
        ];
        self::assertSame('ERP confirmou o resultado configurado.', $this->gateway($http)->create($this->connection(), $config, $data, 'test-order'));
    }

    public function testSavedWebServiceCanProvideTheEndpointWithoutAGlobalEndpoint(): void
    {
        $connection = new ErpConnection(new Company('Fixture'), 'Fixture');
        $connection->setSettingsForMethod('webservice', [
            'endpoint' => '',
            'webservices' => [['id' => 'ws-a1b2c3d4', 'endpoint' => 'https://erp.example/contract.wsdl', 'active' => true]],
        ]);
        $config = [
            'method' => 'webservice', 'purpose' => 'create', 'service_id' => 'ws-a1b2c3d4',
            'mapping' => ['product' => 'produto'], 'create_operation' => 'CadastrarProduto',
            'success_path' => 'result.erroExecucao', 'success_operator' => 'empty', 'success_value' => '',
        ];
        self::assertSame('ws-a1b2c3d4', $this->gateway(new MockHttpClient())->validate($connection, $config)['service_id']);
    }
}
