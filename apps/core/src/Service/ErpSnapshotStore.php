<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

final class ErpSnapshotStore
{
    public function __construct(private readonly Connection $db) {}

    // Avoid transferring the potentially large per-record scan state to the dashboard.
    public function qualitySummary(int $connectionId, string $dataset): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT payload #>> '{state,complete}' AS done, payload #> '{state,metrics}' AS metrics, fetched_at
             FROM kflow_erp_snapshot WHERE connection_id=? AND dataset=? AND page=1",
            [$connectionId,$dataset]
        );
        if (!$row || $row['done'] !== 'true') return [];
        return ['metrics'=>json_decode($row['metrics'] ?? '{}',true), 'at'=>$row['fetched_at']];
    }

    /** @return array<string, mixed>|null */
    public function read(int $connectionId, string $dataset, int $page): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT payload, fetched_at, last_attempt_at, last_error FROM kflow_erp_snapshot WHERE connection_id = ? AND dataset = ? AND page = ?',
            [$connectionId, $dataset, $page],
        );
        if (!$row) return null;

        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload)) return null;

        $fetchedAt = strtotime((string) $row['fetched_at']) ?: 0;
        $lastAttempt = strtotime((string) ($row['last_attempt_at'] ?? '')) ?: 0;
        $recentFailure = !empty($row['last_error']) && $lastAttempt > time() - 60;

        return array_replace($payload, [
            'snapshot' => true,
            'syncedAt' => $row['fetched_at'],
            'warning' => $row['last_error'] ?: null,
            'needsRefresh' => !$recentFailure && $fetchedAt < time() - 300,
        ]);
    }

    /** @param array<string, mixed> $payload */
    public function success(int $connectionId, string $dataset, int $page, array $payload, int $latencyMs): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO kflow_erp_snapshot(connection_id, dataset, page, payload, fetched_at, last_attempt_at, last_error, latency_ms)
                VALUES (?, ?, ?, CAST(? AS JSONB), CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, NULL, ?)
                ON CONFLICT(connection_id, dataset, page) DO UPDATE SET
                    payload = EXCLUDED.payload,
                    fetched_at = EXCLUDED.fetched_at,
                    last_attempt_at = EXCLUDED.last_attempt_at,
                    last_error = NULL,
                    latency_ms = EXCLUDED.latency_ms
                SQL,
            [$connectionId, $dataset, $page, json_encode($payload, JSON_THROW_ON_ERROR), $latencyMs],
        );
    }

    /** @param array<string, mixed> $fallback */
    public function failure(int $connectionId, string $dataset, int $page, string $error, int $latencyMs, array $fallback): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO kflow_erp_snapshot(connection_id, dataset, page, payload, fetched_at, last_attempt_at, last_error, latency_ms)
                VALUES (?, ?, ?, CAST(? AS JSONB), TIMESTAMP '1970-01-01', CURRENT_TIMESTAMP, ?, ?)
                ON CONFLICT(connection_id, dataset, page) DO UPDATE SET
                    payload = CASE WHEN kflow_erp_snapshot.fetched_at = TIMESTAMP '1970-01-01' THEN EXCLUDED.payload ELSE kflow_erp_snapshot.payload END,
                    last_attempt_at = EXCLUDED.last_attempt_at,
                    last_error = EXCLUDED.last_error,
                    latency_ms = EXCLUDED.latency_ms
                SQL,
            [$connectionId, $dataset, $page, json_encode($fallback, JSON_THROW_ON_ERROR), mb_substr($error, 0, 500), $latencyMs],
        );
    }
}
