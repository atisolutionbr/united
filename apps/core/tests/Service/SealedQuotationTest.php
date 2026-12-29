<?php
namespace App\Tests\Service;
use App\Service\ProcurementFlow;
use PHPUnit\Framework\TestCase;
final class SealedQuotationTest extends TestCase
{
    public function testIncompleteQuotesExposeStatusButNoPrices(): void
    {
        $s = ['status'=>'rfq','rfq'=>['suppliers'=>[1,2,3],'bids'=>[1=>['supplier'=>1,'unit'=>4321,'notes'=>'Confidencial'],2=>['supplier'=>2,'unit'=>9876]]]];
        $visible = ProcurementFlow::visibleState($s);
        self::assertCount(2, $visible['rfq']['bids']);
        self::assertArrayNotHasKey('unit', $visible['rfq']['bids'][1]);
        self::assertArrayNotHasKey('notes', $visible['rfq']['bids'][1]);
        self::assertFalse(ProcurementFlow::allBidsReceived($s));
        $this->expectException(\InvalidArgumentException::class);
        ProcurementFlow::transition($s, 'close', [], 'comprador', '2026-09-29');
    }
    public function testAllInvitedSuppliersMustRespond(): void
    {
        $s = ['rfq'=>['suppliers'=>[1,2],'bids'=>[1=>['supplier'=>1,'unit'=>100],2=>['supplier'=>2,'unit'=>200]]]];
        self::assertTrue(ProcurementFlow::allBidsReceived($s));
        self::assertSame($s, ProcurementFlow::visibleState($s));
        $s['rfq']['bids'] = [1=>['supplier'=>1,'unit'=>100],99=>['supplier'=>99,'unit'=>200]];
        self::assertFalse(ProcurementFlow::allBidsReceived($s));
    }
}
