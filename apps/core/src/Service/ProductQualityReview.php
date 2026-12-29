<?php

namespace App\Service;

final class ProductQualityReview
{
    public const CHECKS = [
        'duplicates' => 'Duplicidades e nomes semelhantes',
        'casing' => 'Maiúsculas, minúsculas e espaços',
        'characters' => 'Caracteres não permitidos',
        'required' => 'Campos escolhidos vazios ou inválidos',
        'ncm' => 'NCM e estrutura fiscal básica',
        'reform' => 'IBS, CBS, CST, cClassTrib e Imposto Seletivo',
    ];

    public function __construct(private readonly DatabaseSchemaInspector $schema) {}

    public static function normalizeDescription(string $text, string $case = 'upper'): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        return match ($case) {
            'lower' => mb_strtolower($text, 'UTF-8'),
            'sentence' => mb_strtoupper(mb_substr($text, 0, 1), 'UTF-8').mb_strtolower(mb_substr($text, 1), 'UTF-8'),
            default => mb_strtoupper($text, 'UTF-8'),
        };
    }

    public static function fiscalIssues(array $row, array $mapping, ?array $checks = null): array
    {
        $checks ??= ['ncm', 'reform'];
        $issues = [];
        if (in_array('ncm', $checks, true)) {
            $ncm = trim((string) ($row['ncm'] ?? ''));
            if (empty($mapping['ncm'])) $issues[] = 'NCM não vinculado';
            elseif (!preg_match('/^\d{8}$/D', $ncm)) $issues[] = 'NCM ausente ou fora do formato de oito dígitos';
        }
        if (in_array('reform', $checks, true)) {
            foreach (['cst_ibs_cbs' => ['CST IBS/CBS', 3], 'cclass_trib' => ['cClassTrib', 6]] as $key => [$label, $length]) {
                if (empty($mapping[$key])) $issues[] = $label.' não vinculado';
                elseif (!preg_match('/^\d{'.$length.'}$/D', trim((string) ($row[$key] ?? '')))) $issues[] = $label.' ausente ou com formato inválido';
            }
            if (preg_match('/^\d{3}$/D', (string) ($row['cst_ibs_cbs'] ?? '')) && preg_match('/^\d{6}$/D', (string) ($row['cclass_trib'] ?? '')) && !str_starts_with((string) $row['cclass_trib'], (string) $row['cst_ibs_cbs'])) $issues[] = 'CST e prefixo de cClassTrib divergentes: revisar tabela oficial';
            foreach (['ibs_rate' => 'IBS', 'cbs_rate' => 'CBS'] as $key => $label) {
                if (empty($mapping[$key])) $issues[] = 'Alíquota '.$label.' não vinculada';
                elseif (!is_numeric($row[$key] ?? null) || (float) $row[$key] < 0 || (float) $row[$key] > 100) $issues[] = 'Alíquota '.$label.' ausente ou fora da faixa de 0 a 100';
            }
            if (empty($mapping['tax_selective'])) $issues[] = 'Imposto Seletivo: enquadramento não vinculado';
        }
        return $issues;
    }

    /** @param array<string, array<string, mixed>> $fieldDefinitions */
    public static function requiredIssues(array $row, array $mapping, array $requiredFields, array $fieldDefinitions): array
    {
        $issues = [];
        foreach ($requiredFields as $key) {
            if (!is_string($key) || !isset($fieldDefinitions[$key])) continue;
            $label = (string) ($fieldDefinitions[$key]['label'] ?? $key);
            if (empty($mapping[$key])) {
                $issues[] = $label.' não vinculado à origem';
                continue;
            }
            $value = $row[$key] ?? null;
            if (null === $value || '' === trim((string) $value)) {
                $issues[] = $label.' está vazio';
                continue;
            }
            $type = (string) ($fieldDefinitions[$key]['type'] ?? 'text');
            if ('number' === $type && !is_numeric($value)) $issues[] = $label.' não contém um número válido';
            if ('date' === $type) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                if (!$date || $date->format('Y-m-d') !== (string) $value) $issues[] = $label.' não contém uma data válida';
            }
        }
        return $issues;
    }

    /** @param array<string, array<string, mixed>> $fieldDefinitions */
    public function analyze(array $settings, array $binding, string $case = 'upper', string $allowedSymbols = '-/.,()%+', array $checks = [], array $requiredFields = [], array $fieldDefinitions = []): array
    {
        $checks = self::normalizeChecks($checks);
        [$pdo, $quote, $table, $mapping] = $this->source($settings, $binding);
        $selects = [];
        foreach ($mapping as $key => $column) $selects[] = $quote($column).' AS '.$quote($key);
        $driver = $settings['driver'] ?? 'sqlserver';
        $prefix = match ($driver) { 'sqlserver' => 'TOP 501 ', 'firebird' => 'FIRST 501 ', default => '' };
        $sql = 'SELECT '.$prefix.implode(', ', $selects).' FROM '.$table.' ORDER BY '.$quote($mapping['product_code']);
        $sql .= match ($driver) { 'sqlserver', 'firebird' => '', 'oracle' => ' FETCH FIRST 501 ROWS ONLY', default => ' LIMIT 501' };
        $statement = $pdo->query($sql);
        $seen = []; $issues = []; $count = 0; $duplicates = 0; $caseCount = 0; $fiscalCount = 0; $requiredCount = 0; $candidates = [];
        // Stream the source; keep at most 2,000 detailed findings in a single review.
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            if ($count >= 500) break;
            ++$count;
            $description = (string) ($row['product_name'] ?? '');
            $suggestion = self::normalizeDescription($description, $case);
            $duplicateKey = self::normalizeDescription($description).'|'.self::normalizeDescription((string) ($row['unit'] ?? ''));
            $messages = self::fiscalIssues($row, $mapping, $checks);
            if ($messages && (in_array('ncm', $checks, true) || in_array('reform', $checks, true))) ++$fiscalCount;
            $requiredIssues = in_array('required', $checks, true) ? self::requiredIssues($row, $mapping, $requiredFields, $fieldDefinitions) : [];
            if ($requiredIssues) { ++$requiredCount; $messages = [...$messages, ...$requiredIssues]; }
            if (in_array('characters', $checks, true)) {
                $forbidden = ProductNamePolicy::forbidden($description, $allowedSymbols);
                if ($forbidden !== '') $messages[] = 'Caracteres fora do padrão permitido: '.$forbidden;
            }
            if (in_array('casing', $checks, true) && $description !== $suggestion) { ++$caseCount; $messages[] = 'Padronizar espaços e capitalização conforme a opção selecionada'; }
            if (in_array('duplicates', $checks, true) && '' !== trim($description) && isset($seen[$duplicateKey])) { ++$duplicates; $messages[] = 'Possível duplicidade de descrição/unidade com '.$seen[$duplicateKey].'; conferir antes de unificar'; }
            elseif (in_array('duplicates', $checks, true)) {
                $code = ($row['company'] ?? '').'/'.$row['product_code'];
                $seen[$duplicateKey] = $code;
                $tokens = array_unique(explode(' ', ProductNamePolicy::fingerprint($description)));
                $similar = [];
                foreach ($tokens as $token) if (mb_strlen($token) >= 3) foreach ($candidates[$token] ?? [] as $candidateCode => $name) $similar[$candidateCode] = $name;
                foreach (array_slice($similar, 0, 50, true) as $candidateCode => $name) {
                    $score = ProductNamePolicy::similarity($description, $name);
                    if ($score >= 88) { ++$duplicates; $messages[] = 'Nome semelhante a '.$candidateCode.' ('.$score.'%). Conferir especificações antes de unificar.'; break; }
                }
                foreach ($tokens as $token) if (mb_strlen($token) >= 3 && count($candidates[$token] ?? []) < 50) $candidates[$token][$code] = $description;
            }
            if ($messages && count($issues) < 2000) $issues[] = ['row' => $row, 'suggestion' => $suggestion, 'messages' => array_values(array_unique($messages)), 'canNormalize' => in_array('casing', $checks, true) && $description !== $suggestion && isset($mapping['company'])];
        }
        return ['count' => $count, 'duplicates' => $duplicates, 'caseCount' => $caseCount, 'fiscalCount' => $fiscalCount, 'requiredCount' => $requiredCount, 'issues' => $issues, 'truncated' => $count >= 500, 'mapping' => $mapping, 'table' => $binding['table'], 'checks' => $checks, 'requiredFields' => $requiredFields];
    }

    /** @return array{checked: bool, candidates: list<array<string, mixed>>, scanned: int, partial: bool, message: string} */
    public function findSimilar(array $settings, array $binding, string $description, int $limit = 8): array
    {
        [$pdo, $quote, $table, $mapping] = $this->source($settings, $binding);
        $fields = array_intersect_key($mapping, array_flip(['company', 'product_code', 'product_name', 'unit', 'ncm']));
        $selects = [];
        foreach ($fields as $key => $column) $selects[] = $quote($column).' AS '.$quote($key);
        $driver = $settings['driver'] ?? 'sqlserver';
        $prefix = match ($driver) { 'sqlserver' => 'TOP 501 ', 'firebird' => 'FIRST 501 ', default => '' };
        $tokens = array_values(array_filter(explode(' ', ProductNamePolicy::fingerprint($description)), static fn (string $token): bool => mb_strlen($token) >= 3));
        usort($tokens, static fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));
        $where = '';
        $parameters = [];
        if ($tokens) {
            $where = ' WHERE UPPER('.$quote($mapping['product_name']).') LIKE UPPER(?)';
            $parameters[] = '%'.$tokens[0].'%';
        }
        $sql = 'SELECT '.$prefix.implode(', ', $selects).' FROM '.$table.$where.' ORDER BY '.$quote($mapping['product_code']);
        $sql .= match ($driver) { 'sqlserver', 'firebird' => '', 'oracle' => ' FETCH FIRST 501 ROWS ONLY', default => ' LIMIT 501' };
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);
        $candidates = [];
        $scanned = 0;
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            if ($scanned >= 500) break;
            ++$scanned;
            $score = ProductNamePolicy::similarity($description, (string) ($row['product_name'] ?? ''));
            if ($score < 62) continue;
            $candidates[] = [
                'company' => (string) ($row['company'] ?? ''),
                'code' => (string) ($row['product_code'] ?? ''),
                'name' => (string) ($row['product_name'] ?? ''),
                'unit' => (string) ($row['unit'] ?? ''),
                'ncm' => (string) ($row['ncm'] ?? ''),
                'score' => $score,
            ];
        }
        usort($candidates, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        $candidates = array_slice($candidates, 0, max(1, min(20, $limit)));
        return ['checked' => true, 'candidates' => $candidates, 'scanned' => $scanned, 'partial' => $scanned >= 500, 'message' => $candidates ? 'Foram encontrados cadastros semelhantes.' : 'Nenhum cadastro semelhante foi encontrado na amostra consultada.'];
    }

    public function normalize(array $settings, array $binding, array $row, string $case): void
    {
        [$pdo, $quote, $table, $mapping] = $this->source($settings, $binding);
        if (!isset($mapping['company'], $row['company'], $row['product_code'], $row['product_name'])) throw new \InvalidArgumentException('Vincule empresa e código para identificar o produto com segurança.');
        $new = self::normalizeDescription($row['product_name'], $case);
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('UPDATE '.$table.' SET '.$quote($mapping['product_name']).' = ? WHERE '.$quote($mapping['company']).' = ? AND '.$quote($mapping['product_code']).' = ? AND '.$quote($mapping['product_name']).' = ?');
            $statement->execute([$new, $row['company'], $row['product_code'], $row['product_name']]);
            if (1 !== $statement->rowCount()) throw new \RuntimeException('Produto alterado ou chave não única. Atualize a análise.');
            $pdo->commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    private function source(array $settings, array $binding): array
    {
        $driver = $settings['driver'] ?? 'sqlserver';
        $quote = static function (string $name) use ($driver): string {
            ProcessGateway::identifier($name);
            return implode('.', array_map(static fn ($p) => match ($driver) { 'sqlserver' => '['.$p.']', 'mysql', 'mariadb' => '`'.$p.'`', default => '"'.$p.'"' }, explode('.', $name)));
        };
        $table = $quote($binding['table'] ?? '');
        $columns = $this->schema->columns($settings, $binding['table'])['columns'];
        $mapping = [];
        foreach ($binding['mapping'] ?? [] as $key => $column) if ($column && in_array($column, $columns, true)) $mapping[$key] = $column;
        if (!isset($mapping['product_name'], $mapping['product_code'])) throw new \InvalidArgumentException('Vincule nome e código do produto antes da análise.');
        return [$this->schema->open($settings), $quote, $table, $mapping];
    }

    /** @return list<string> */
    private static function normalizeChecks(array $checks): array
    {
        $checks = array_values(array_unique(array_filter($checks, static fn (mixed $check): bool => is_string($check) && isset(self::CHECKS[$check]))));
        return $checks ?: array_keys(self::CHECKS);
    }
}
