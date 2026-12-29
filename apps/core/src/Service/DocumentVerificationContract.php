<?php
namespace App\Service;

/** Company-scoped, read-only evidence required before displaying "No ERP". */
final class DocumentVerificationContract
{
    public static function normalize(array $config, string $method): array
    {
        $config['enabled'] = filter_var($config['enabled'] ?? false, FILTER_VALIDATE_BOOL);
        $config['search_without_number'] = filter_var($config['search_without_number'] ?? false, FILTER_VALIDATE_BOOL);
        if (!in_array($config['query_adapter'] ?? '', ['', 'senior_dbinfo'], true)) throw new \InvalidArgumentException('Adaptador de consulta inválido.');
        if (!$config['enabled']) return $config;
        foreach (['keys', 'parameters', 'receipt_mapping','select_columns'] as $field) {
            if (is_string($config[$field] ?? null)) {
                try { $config[$field] = json_decode($config[$field] ?: '{}', true, 32, JSON_THROW_ON_ERROR); }
                catch (\JsonException) { throw new \InvalidArgumentException('JSON inválido na conferência: '.$field.'.'); }
            }
            if (!is_array($config[$field] ?? [])) throw new \InvalidArgumentException('Use um objeto JSON em '.$field.'.');
            $config[$field] ??= [];
        }
        if (!$config['keys'] || count($config['keys']) > 12) throw new \InvalidArgumentException('Informe as chaves completas para consultar o documento no ERP.');
        $identity = false;
        foreach ($config['keys'] as $key) {
            if (!is_array($key)) throw new \InvalidArgumentException('Cada chave deve informar origem, parâmetro e campo de retorno.');
            $source = (string) ($key['source'] ?? '');
            if (!preg_match('/^(data\.[a-z_]+|receipt\.[a-z_]+|request_key)$/D', $source)) throw new \InvalidArgumentException('Origem da chave de conferência inválida.');
            self::path((string) ($key['response'] ?? ''));
            if (!empty($key['request'])) self::path($key['request']);
            if ($method === 'database') {
                ProcessGateway::identifier($key['response']);
                if(str_contains($key['response'],'.'))throw new \InvalidArgumentException('Use o nome da coluna sem prefixo na chave de conferência.');
            }
            if (str_starts_with($source, 'receipt.') || in_array($source, ['request_key', 'data.external_identifier', 'data.request_number', 'data.order_number'], true)) $identity = true;
        }
        if (!$identity) throw new \InvalidArgumentException('Empresa e filial não identificam um documento. Vincule também seu número ou identificador externo único.');
        if (array_diff(['data.company_code','data.branch_code'],array_column($config['keys'],'source'))) throw new \InvalidArgumentException('Vincule empresa e filial na consulta para impedir confirmação em outra unidade.');
        foreach ($config['receipt_mapping'] as $name => $path) { self::path($name); self::path($path); }
        foreach (['receipt_path','rows_path','page_param','size_param','more_path','error_path','success_path'] as $field) if (!empty($config[$field])) self::path($config[$field]);
        if ($method === 'database') ProcessGateway::identifier($config['table'] ?? '');
        else {
            $operation = trim((string) ($config['operation'] ?? ''));
            if ($operation === '' || ($method === 'api' && (!str_starts_with($operation, '/') || str_starts_with($operation, '//') || str_contains($operation, '://')))) throw new \InvalidArgumentException('Informe a operação de consulta ou a rota relativa GET da API.');
            if ($method === 'webservice' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $operation)) throw new \InvalidArgumentException('Operação SOAP de consulta inválida.');
        }
        $config['page_size'] = max(1, min(100, (int) ($config['page_size'] ?? 100)));
        if(($config['query_adapter']??'')==='senior_dbinfo'){
            if($method!=='webservice'||($config['operation']??'')!=='GetDBInfo')throw new \InvalidArgumentException('A consulta SQL Senior exige o WebService GetDBInfo.');
            SeniorDatabaseRead::identifier($config['table']??'');
            foreach($config['keys'] as $key)SeniorDatabaseRead::identifier($key['response']);
            foreach($config['select_columns'] as $column)SeniorDatabaseRead::identifier($column);
            if(!empty($config['requester_column']))SeniorDatabaseRead::identifier($config['requester_column']);
        }
        return $config;
    }

    private static function path(string $path): void
    {
        if (!preg_match('/^[\pL_][\pL\pN_]*(\.[\pL\pN_]+)*$/uD', $path)) throw new \InvalidArgumentException('Caminho inválido na conferência do ERP.');
    }

    public static function read(mixed $value, string $path): mixed
    {
        if ($path === '') return $value;
        self::path($path);
        foreach (explode('.', $path) as $part) { if (!is_array($value) || !array_key_exists($part, $value)) return null; $value = $value[$part]; }
        return $value;
    }

    public static function rows(mixed $value): array
    {
        if (!is_array($value) || !$value) return [];
        return array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [$value];
    }

    public static function references(array $response, array $config): array
    {
        if (empty($config['receipt_mapping'])) return [];
        $refs = [];
        foreach (self::rows(self::read($response, $config['receipt_path'] ?? '')) as $row) {
            $ref = [];
            foreach ($config['receipt_mapping'] as $key => $path) {
                $value = self::read($row, $path);
                if (is_scalar($value) && trim((string) $value) !== '' && (string) $value !== '0') $ref[$key] = mb_substr((string) $value, 0, 160);
            }
            if ($ref) $refs[json_encode($ref, JSON_THROW_ON_ERROR)] = $ref;
        }
        return array_values($refs);
    }

    public static function expected(array $config, array $data, array $reference, string $requestKey): array
    {
        $values = [];
        foreach ($config['keys'] as $key) {
            $source = $key['source'];
            $value = $source === 'request_key' ? $requestKey : self::read(['data'=>$data,'receipt'=>$reference], $source);
            if (!is_scalar($value) || trim((string) $value) === '' || (($key['type'] ?? '') === 'number' && (!preg_match('/^[0-9]+$/D',(string)$value) || ltrim((string)$value,'0') === ''))) throw new \UnexpectedValueException('Falta a chave '.$source.' para localizar o documento com segurança.');
            $values[] = array_replace($key, ['value'=>(string)$value]);
        }
        return $values;
    }

    public static function matches(array $row, array $expected): bool
    {
        foreach ($expected as $key) {
            $actual = self::read($row, $key['response']);
            if (!is_scalar($actual)) return false;
            if (($key['type'] ?? '') === 'number') {
                if (!preg_match('/^[0-9]+$/D',(string)$actual) || ltrim((string)$actual,'0') !== ltrim($key['value'],'0')) return false;
            } elseif (trim((string)$actual) !== trim($key['value'])) return false;
        }
        return true;
    }
}
