<?php
namespace App\Tests\Service;
use App\Service\RegistrationFlow;
use PHPUnit\Framework\TestCase;
final class RegistrationFlowTest extends TestCase
{
    public function testAllStagesRequiredBeforeIntegration(): void
    {
        $flow = RegistrationFlow::initial();
        for ($stage = 0; $stage < 7; ++$stage) {
            self::assertFalse(RegistrationFlow::ready($flow));
            $flow = RegistrationFlow::advance($flow, 'avaliador', 'Documentos conferidos');
            self::assertSame($stage + 1, $flow['stage']);
        }
        self::assertTrue(RegistrationFlow::ready($flow));
        self::assertCount(7, $flow['history']);
        $this->expectException(\InvalidArgumentException::class);
        RegistrationFlow::advance($flow, 'avaliador', 'Aprovar novamente');
    }
    public function testEmptyApprovalRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RegistrationFlow::advance(RegistrationFlow::initial(), 'avaliador', '');
    }
}
