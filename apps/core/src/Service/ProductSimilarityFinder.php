<?php

namespace App\Service;

use App\Entity\ErpConnection;

/** Performs a bounded, read-only duplicate check before a product is staged. */
final class ProductSimilarityFinder
{
    public function __construct(
        private readonly ProductQualityReview $quality,
        private readonly RemoteFormCatalog $remote,
        private readonly ErpSnapshotStore $snapshots,
    ) {
    }

    /** @return array{checked: bool, candidates: list<array<string, mixed>>, scanned: int, partial: bool, message: string} */
    public function inspect(ErpConnection $connection, string $description, int $limit = 8): array
    {
        $description = trim($description);
        if (mb_strlen($description) < 3) {
            return ['checked' => false, 'candidates' => [], 'scanned' => 0, 'partial' => true, 'message' => 'Informe uma descrição com pelo menos três caracteres para verificar semelhantes.'];
        }

        try {
            $method = $connection->getConnectionMethod() ?? ErpConnection::METHOD_DATABASE;
            if (ErpConnection::METHOD_DATABASE === $method) {
                $settings = $connection->getSettingsForMethod($method);
                $binding = FormBindingRegistry::resolve($settings, 'products', $connection->getProductMapping());

                return $this->quality->findSimilar($settings, $binding, $description, $limit);
            }

            $snapshot = $this->snapshots->read($connection->getId(), 'products', 1);
            $records = is_array($snapshot['products'] ?? null) ? $snapshot['products'] : [];
            if ([] === $records) {
                $page = $this->remote->list($connection, 'products', 1);
                if (!empty($page['error'])) throw new \InvalidArgumentException((string) $page['error']);
                $records = $page['products'] ?? [];
            }

            return $this->fromRecords($records, $description, $limit);
        } catch (\Throwable) {
            return [
                'checked' => false,
                'candidates' => [],
                'scanned' => 0,
                'partial' => true,
                'message' => 'A origem não respondeu à verificação de semelhantes. A conexão e os vínculos foram preservados.',
            ];
        }
    }

    /** @param list<array<string, mixed>> $records
     *  @return array{checked: bool, candidates: list<array<string, mixed>>, scanned: int, partial: bool, message: string}
     */
    private function fromRecords(array $records, string $description, int $limit): array
    {
        $candidates = [];
        foreach (array_slice($records, 0, 100) as $record) {
            $name = (string) ($record['DesPro'] ?? $record['product_name'] ?? '');
            $score = ProductNamePolicy::similarity($description, $name);
            if ($score < 62) continue;
            $candidates[] = [
                'company' => (string) ($record['CodEmp'] ?? $record['company'] ?? ''),
                'code' => (string) ($record['CodPro'] ?? $record['product_code'] ?? ''),
                'name' => $name,
                'unit' => (string) ($record['UniMed'] ?? $record['unit'] ?? ''),
                'ncm' => (string) ($record['Ncm'] ?? $record['ncm'] ?? ''),
                'score' => $score,
            ];
        }
        usort($candidates, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        $candidates = array_slice($candidates, 0, max(1, min(20, $limit)));

        return [
            'checked' => true,
            'candidates' => $candidates,
            'scanned' => min(100, count($records)),
            'partial' => true,
            'message' => $candidates ? 'Foram encontrados cadastros semelhantes.' : 'Nenhum cadastro semelhante foi encontrado na amostra disponível.',
        ];
    }
}
