<?php

namespace App\Tests\Service;

use App\Service\{ProcurementFlow as Flow, OperationalAudit};
use PHPUnit\Framework\TestCase;

final class ProcurementFlowTest extends TestCase
{
    private function initial(): array
    {
        return Flow::initial(['product' => 'Item de teste', 'quantity' => 10, 'requester' => 'Solicitante'], ['unit' => '100', 'budget' => '1200', 'cost_center' => 'TI', 'category' => 'Hardware', 'justification' => 'Reposição']);
    }
    private function runAction(array $s, string $action, array $i = []): array { return Flow::transition($s, $action, $i, 'operador', '2026-09-29'); }
    private function ordered(): array
    {
        $s = $this->runAction($this->initial(), 'approve', ['note' => 'Conferido']);
        $s = $this->runAction($s, 'rfq', ['suppliers' => [1,2], 'due' => '2026-10-01', 'criterion' => 'Custo total']);
        foreach ([1,2] as $supplier) $s = $this->runAction($s, 'bid', ['supplier' => $supplier, 'unit' => '90', 'freight' => '100', 'lead' => '10', 'payment' => '30 dias', 'valid_until' => '2026-10-15']);
        $s = $this->runAction($s, 'close');
        return $this->runAction($s, 'award', ['supplier' => 1, 'note' => 'Melhor prazo']);
    }
    private function receipt(array $overrides = []): array { return $overrides + ['ok' => '10','defect'=>'0','missing'=>'0','packaging'=>'Íntegra','defect_type'=>'Sem defeito','severity'=>'Sem ocorrência','date'=>'2026-09-29','document'=>'REC-1','action'=>'missing']; }
    public function testCompleteFlowAndMoney(): void
    {
        $s = $this->ordered(); self::assertSame(100000, $s['order']['total']);
        $s = $this->runAction($s, 'receive', $this->receipt());
        $s = $this->runAction($s, 'invoice', ['number'=>'NF-1','amount'=>'1000','due'=>'2026-10-29']);
        self::assertTrue(Flow::match($s)['ok']);
        $s = $this->runAction($s, 'release', ['due'=>'2026-10-29']);
        $s = $this->runAction($s, 'pay', ['reference'=>'COMPROVANTE-1','date'=>'2026-09-29']);
        self::assertSame('paid', $s['status']);
    }
    public function testMultiItemQuoteRequiresEveryLineAndReceivesEachBalance(): void
    {
        $document = ['requester' => 'Solicitante', 'delivery_address' => 'CD', 'items' => [
            ['sequence' => 1, 'type' => 'product', 'code' => 'P-1', 'description' => 'Produto', 'quantity' => 2, 'unit' => 'UN', 'estimated_unit_price' => 10],
            ['sequence' => 2, 'type' => 'service', 'code' => 'S-2', 'description' => 'Serviço', 'quantity' => 1, 'unit' => 'HR', 'estimated_unit_price' => 20],
        ]];
        $s = Flow::initial($document, ['budget' => '100', 'cost_center' => 'TI', 'category' => 'Teste', 'justification' => 'Necessidade válida']);
        $s = $this->runAction($s, 'approve', ['note' => 'Conferido']);
        $s = $this->runAction($s, 'rfq', ['suppliers' => [1], 'due' => '2026-10-01', 'criterion' => 'Custo total']);
        $s = $this->runAction($s, 'bid', ['supplier' => 1, 'bid_items' => [
            ['unit' => '9', 'freight' => '2', 'lead' => '3'],
            ['unit' => '18', 'freight' => '1', 'lead' => '2'],
        ], 'payment' => '30 dias', 'valid_until' => '2026-10-15', 'notes' => '']);
        $s = $this->runAction($s, 'close');
        $s = $this->runAction($s, 'award', ['supplier' => 1, 'note' => 'Melhor custo']);
        self::assertSame(3900, $s['order']['total']);
        $s = $this->runAction($s, 'receive', $this->receipt(['item' => 0, 'ok' => '2']));
        self::assertFalse(Flow::match($s)['ok']);
        $s = $this->runAction($s, 'receive', $this->receipt(['item' => 1, 'ok' => '1']));
        $s = $this->runAction($s, 'invoice', ['number' => 'NF-MULTI', 'amount' => '39', 'due' => '2026-10-29']);
        self::assertTrue(Flow::match($s)['ok']);
    }
    public function testBudgetCannotBeBypassed(): void
    {
        $s = $this->initial(); $s['budget'] = 1;
        $this->expectException(\InvalidArgumentException::class); $this->runAction($s, 'approve', ['note'=>'aprovar']);
    }
    public function testDuplicateAwardRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class); $this->runAction($this->ordered(), 'award', ['supplier'=>1,'note'=>'repetir']);
    }
    public function testUninvitedSupplierRejected(): void
    {
        $s = $this->ordered(); $s['status']='rfq';
        $this->expectException(\InvalidArgumentException::class); $this->runAction($s, 'bid', ['supplier'=>99]);
    }
    public function testOverReceiptRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class); $this->runAction($this->ordered(), 'receive', $this->receipt(['ok'=>'11']));
    }
    public function testPartialAndDefectiveReceiptsBlockUntilReplacedAndResolved(): void
    {
        $s = $this->runAction($this->ordered(), 'receive', $this->receipt(['ok'=>'8','defect'=>'1','missing'=>'1','problem'=>'Avaria e falta','action'=>'replace']));
        self::assertSame(8.0, Flow::accepted($s)); self::assertTrue(Flow::blocked($s));
        $s = $this->runAction($s, 'receive', $this->receipt(['ok'=>'2']));
        $s = $this->runAction($s, 'invoice', ['number'=>'NF-2','amount'=>'1000','due'=>'2026-10-29']);
        self::assertFalse(Flow::match($s)['ok']);
        $s = $this->runAction($s, 'resolve', ['receipt'=>0,'note'=>'Substituição conferida']);
        self::assertTrue(Flow::match($s)['ok']);
    }
    public function testDraftDoesNotReceiveStock(): void
    {
        $s = $this->runAction($this->ordered(), 'draft', $this->receipt()); self::assertSame(0.0, Flow::accepted($s)); self::assertCount(0,$s['receipts']);
    }
    public function testInvoiceCumulativeToleranceAndDuplicate(): void
    {
        $s = $this->runAction($this->ordered(), 'receive', $this->receipt());
        $s = $this->runAction($s,'invoice',['number'=>'NF-A','amount'=>'500','due'=>'2026-10-29']);
        self::assertFalse(Flow::match($s)['ok']);
        $s = $this->runAction($s,'invoice',['number'=>'NF-B','amount'=>'520','due'=>'2026-10-29']); self::assertTrue(Flow::match($s)['ok']);
        $this->expectException(\InvalidArgumentException::class); $this->runAction($s,'invoice',['number'=>'NF-B','amount'=>'1','due'=>'2026-10-29']);
    }
    public function testAboveToleranceBlocked(): void
    {
        $s=$this->runAction($this->ordered(),'receive',$this->receipt());
        $s=$this->runAction($s,'invoice',['number'=>'NF-A','amount'=>'1020.01','due'=>'2026-10-29']);
        $this->expectException(\InvalidArgumentException::class); $this->runAction($s,'release',['due'=>'2026-10-29']);
    }
    public function testQuarantineCannotAcceptQuantity(): void
    {
        $this->expectException(\InvalidArgumentException::class); $this->runAction($this->ordered(),'receive',$this->receipt(['action'=>'quarantine']));
    }
    public function testRecursiveAuditRedaction(): void
    {
        $clean=OperationalAudit::redact(['password'=>'secret','config'=>['api_token'=>'secret','label'=>'Nome']]);
        self::assertSame('[protegido]',$clean['password']); self::assertSame('[protegido]',$clean['config']['api_token']); self::assertSame('Nome',$clean['config']['label']);
    }
    public function testInvalidNumbersRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class); Flow::number(['quantity'=>'NaN'],'quantity');
    }
}
