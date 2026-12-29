<?php
namespace App\Tests\Service;
use App\Service\{ProductNamePolicy,ProductQualityReview};
use PHPUnit\Framework\TestCase;
final class ProductNamePolicyTest extends TestCase
{
    public function testCaseAndPunctuation(): void
    {
        self::assertSame('Parafuso aço inox', ProductQualityReview::normalizeDescription(' PARAFUSO  AÇO INOX ', 'sentence'));
        self::assertSame('@ #', ProductNamePolicy::forbidden('AÇO @ M10 # 10/20%'));
        self::assertSame('', ProductNamePolicy::forbidden('AÇO@', '@'));
    }
    public function testSimilarNamesDoNotMeanAutomaticMerge(): void
    {
        self::assertSame(100, ProductNamePolicy::similarity('PARAFUSO AÇO INOX', 'inox parafuso aco'));
        self::assertLessThan(88, ProductNamePolicy::similarity('parafuso aço', 'serviço de limpeza'));
        self::assertSame(0, ProductNamePolicy::similarity('', ''));
    }
}
