<?php

namespace App\Tests\Service;

use App\Service\{PurchasingCatalog, ProcessGateway, ProductQualityReview, IntegrationFields};
use PHPUnit\Framework\TestCase;

final class PurchasingCatalogTest extends TestCase
{
    public function testRequestedFieldsAndCardsExist(): void
    {
        self::assertCount(12, PurchasingCatalog::CARDS);
        self::assertArrayHasKey('cost_center', PurchasingCatalog::fields('requests'));
        self::assertArrayHasKey('accounting_account', PurchasingCatalog::fields('requests'));
        self::assertArrayHasKey('financial_account', PurchasingCatalog::fields('requests'));
        self::assertArrayHasKey('reserve_stock', PurchasingCatalog::fields('requisitions'));
        self::assertArrayHasKey('new_product', PurchasingCatalog::fields('requests'));
        self::assertSame(['Suprimentos', 'Validação Técnica', 'Fiscal', 'Cadastro Técnico', 'Logística', 'Compliance', 'Resultado Final', 'Integração ERP'], array_values(PurchasingCatalog::STAGES));
    }

    public function testDocumentKeepsSeparateProductAndServiceItems(): void
    {
        $items = PurchasingCatalog::validateItems([
            ['type' => 'product', 'code' => 'P-10', 'description' => 'Parafuso', 'unit' => 'un', 'quantity' => '2', 'estimated_unit_price' => '4.25'],
            ['type' => 'service', 'code' => 'S-20', 'description' => 'Instalação', 'unit' => 'hr', 'quantity' => '1', 'estimated_unit_price' => '18'],
        ], 'requisitions');
        self::assertSame('P-10', $items[0]['product_code']);
        self::assertSame('', $items[0]['service_code']);
        self::assertSame('S-20', $items[1]['service_code']);
        self::assertSame('HR', $items[1]['unit']);
    }

    public function testRequestDefaultsAreAppliedWithoutOverwritingItemChoices(): void
    {
        $items = PurchasingCatalog::validateItems([
            ['type' => 'product', 'code' => 'P-10', 'unit' => 'UN', 'quantity' => '2', 'estimated_unit_price' => '4.25'],
            ['type' => 'service', 'code' => 'S-20', 'unit' => 'HR', 'quantity' => '1', 'estimated_unit_price' => '18', 'transaction_code' => 'SER-9'],
        ], 'requests');
        $items = PurchasingCatalog::applyItemDefaults('requests', [
            'product_transaction' => 'PRO-1', 'service_transaction' => 'SER-1', 'cost_center' => 'CC-10',
            'erp_requester_code' => '42', 'application_user_code' => '12', 'requester_approval' => 'S',
            'desired_date' => '2026-12-10', 'notes' => 'Compra planejada',
        ], $items);
        self::assertSame('PRO-1', $items[0]['transaction_code']);
        self::assertSame('SER-9', $items[1]['transaction_code']);
        self::assertSame('CC-10', $items[0]['cost_center']);
        self::assertSame('42', $items[0]['erp_requester_code']);
        self::assertSame('', $items[0]['accounting_account']);
        self::assertSame('2026-12-10', $items[1]['delivery_date']);
    }

    public function testNegativeQuantityIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PurchasingCatalog::validate(['quantity' => '-2'], ['quantity' => ['label' => 'Quantidade', 'type' => 'number', 'required' => true]]);
    }

    public function testInvalidCalendarDateIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PurchasingCatalog::validate(['date' => '2026-02-30'], ['date' => ['label' => 'Data', 'type' => 'date']]);
    }

    public function testNestedPayloadAndScalarCollision(): void
    {
        $data = [];
        ProcessGateway::putPath($data, 'document.product', 'P1');
        self::assertSame('P1', ProcessGateway::readPath($data, 'document.product'));
        $this->expectException(\InvalidArgumentException::class);
        ProcessGateway::putPath($data, 'document.product.name', 'Invalid');
    }

    public function testSqlIdentifierCannotCarryAnExpression(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProcessGateway::identifier('orders; DROP TABLE orders');
    }

    public function testZeroFiscalRatesAreNotTreatedAsMissing(): void
    {
        $row = ['ncm' => '12345678', 'cst_ibs_cbs' => '000', 'cclass_trib' => '000001', 'ibs_rate' => '0', 'cbs_rate' => 0, 'tax_selective' => '0'];
        self::assertSame([], ProductQualityReview::fiscalIssues($row, array_fill_keys(array_keys($row), 'column')));
        self::assertSame('AÇO INOX', ProductQualityReview::normalizeDescription("  aço   Inox\n"));
    }

    public function testUnknownFiscalClassificationRemainsAReviewIssue(): void
    {
        $issues = ProductQualityReview::fiscalIssues(['ncm' => '123', 'ibs_rate' => -1], ['ncm' => 'ncm', 'ibs_rate' => 'ibs']);
        self::assertContains('NCM ausente ou fora do formato de oito dígitos', $issues);
        self::assertContains('cClassTrib não vinculado', $issues);
    }

    public function testAdditionalFieldsStayScopedToTheirForm(): void
    {
        $settings = ['custom_fields' => ['products' => ['extra_color' => ['label' => 'Cor', 'type' => 'text']]]];
        self::assertArrayHasKey('extra_color', IntegrationFields::forForm($settings, 'products', []));
        self::assertSame([], IntegrationFields::forForm($settings, 'customers', []));
    }

    public function testNewProductRequiresRegistrationData(): void
    {
        $fields = PurchasingCatalog::fields('requisitions');
        $input = array_fill_keys(array_keys($fields), '');
        $input += [];
        $input['new_product'] = '1';
        $input['new_product_name'] = 'Parafuso inox M8';
        $input['new_product_unit'] = 'UN';
        $input['new_product_ncm'] = '73181500';
        $input['new_product_specification'] = 'Parafuso sextavado em aço inoxidável';
        $input['quantity'] = '10';
        $input['company_code'] = '1';
        $input['branch_code'] = '1';
        $input['requester'] = 'Compras';
        $input['delivery_address'] = 'Almoxarifado';
        $input['processing_type'] = '1';
        $input['operation_type'] = 'C';
        $input['system_identifier'] = 'KFLOW360';
        $data = PurchasingCatalog::validate($input, $fields);
        self::assertSame('Parafuso inox M8', $data['product']);
        self::assertSame('73181500', $data['new_product_ncm']);
    }

    public function testRequiredAndSelectiveFiscalChecks(): void
    {
        $fields = ['product_name' => ['label' => 'Nome do produto', 'type' => 'text']];
        self::assertSame(['Nome do produto está vazio'], ProductQualityReview::requiredIssues(['product_name' => ''], ['product_name' => 'description'], ['product_name'], $fields));
        $issues = ProductQualityReview::fiscalIssues(['ncm' => '123'], ['ncm' => 'ncm'], ['ncm']);
        self::assertSame(['NCM ausente ou fora do formato de oito dígitos'], $issues);
    }
}
