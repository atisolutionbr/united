<?php
namespace App\Service;

final class RegistrationFlow
{
    public const STAGES = ['Suprimentos', 'Validação Técnica', 'Fiscal', 'Cadastro Técnico', 'Logística', 'Compliance', 'Resultado Final', 'Integração ERP'];
    public static function initial(): array { return ['stage' => 0, 'history' => []]; }
    public static function advance(array $flow, string $actor, string $note): array
    {
        $stage = $flow['stage'] ?? 0;
        if (!is_int($stage) || $stage < 0 || $stage >= count(self::STAGES) - 1) throw new \InvalidArgumentException('Etapa não disponível para aprovação.');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 4000) throw new \InvalidArgumentException('Informe um parecer de 3 a 4000 caracteres.');
        $flow['history'][] = ['stage' => $stage, 'actor' => $actor, 'note' => $note, 'at' => date(DATE_ATOM)];
        $flow['stage'] = $stage + 1;
        return $flow;
    }
    public static function ready(array $flow): bool { return ($flow['stage'] ?? 0) === count(self::STAGES) - 1; }
}
