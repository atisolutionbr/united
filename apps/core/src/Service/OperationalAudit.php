<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

final class OperationalAudit
{
    public function __construct(private readonly Connection $db, private readonly Security $security, private readonly RequestStack $requests) {}

    public static function redact(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (preg_match('/pass|senha|secret|token|cookie|authorization|credential|private.key|api.key|headers|request.body|connection.string/i', (string) $key)) { $out[$key] = '[protegido]'; continue; }
            $out[$key] = is_array($value) ? self::redact($value) : (is_string($value) ? mb_substr($value, 0, 4000) : $value);
        }
        return $out;
    }

    public function record(string $action, string $type, ?string $id, ?int $company, array $before = [], array $after = [], ?string $actor = null): void
    {
        $request = $this->requests->getCurrentRequest();
        $this->db->insert('audit_logs', [
            'action' => mb_substr($action, 0, 50), 'entity_type' => $type, 'entity_id' => $id,
            'tenant_id' => $company, 'user_identifier' => $actor ?? $this->security->getUser()?->getUserIdentifier(),
            'description' => $action.' · '.$type.($id ? ' #'.$id : ''),
            'before_value' => json_encode(self::redact($before), JSON_THROW_ON_ERROR),
            'after_value' => json_encode(self::redact($after), JSON_THROW_ON_ERROR),
            'ip_address' => $request?->getClientIp(), 'user_agent' => mb_substr($request?->headers->get('User-Agent', '') ?? '', 0, 1000),
            'metadata' => json_encode(['route' => $request?->attributes->get('_route'), 'method' => $request?->getMethod()], JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }
}
