<?php

namespace App\Service;

use App\Entity\ErpConnection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Executes only the operation and columns selected in a saved, company-scoped binding. */
final class ProcessGateway
{
    public function __construct(private readonly DatabaseSchemaInspector $schema, private readonly ConnectionSecretCipher $cipher, private readonly WebServiceTransport $webServiceTransport, private readonly HttpClientInterface $http, private readonly ?CacheItemPoolInterface $cache = null) {}

    public static function identifier(string $value): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $value)) throw new \InvalidArgumentException('Tabela ou coluna inválida.');
        return $value;
    }

    public function validate(ErpConnection $connection, array $config): array
    {
        if (!in_array($config['method'] ?? '', ['database', 'api', 'webservice'], true)) throw new \InvalidArgumentException('Selecione BD, API ou WebService.');
        if (!in_array($config['purpose'] ?? '', ['create', 'approval'], true)) throw new \InvalidArgumentException('Selecione a finalidade do vínculo.');
        foreach (['mapping', 'root_mapping', 'item_mapping', 'product_item_mapping', 'service_item_mapping'] as $mapping) {
            $config[$mapping] = array_filter($config[$mapping] ?? [], static fn ($v) => is_string($v) && '' !== trim($v));
        }
        $config['approval_only'] = filter_var($config['approval_only'] ?? false, FILTER_VALIDATE_BOOL);
        $config['require_item_cost_center'] = filter_var($config['require_item_cost_center'] ?? false, FILTER_VALIDATE_BOOL);
        if ('create' === ($config['purpose'] ?? '') && !$config['mapping'] && !$config['root_mapping'] && !$config['item_mapping'] && !$config['product_item_mapping'] && !$config['service_item_mapping']) throw new \InvalidArgumentException('Vincule pelo menos um campo de cabeçalho ou item.');
        if ('approval' === ($config['purpose'] ?? '') && !$config['mapping']) throw new \InvalidArgumentException('Vincule os campos exibidos na aprovação.');
        if ('create' === ($config['purpose'] ?? '') && count(array_unique($config['mapping'])) !== count($config['mapping'])) throw new \InvalidArgumentException('Cada campo de destino do cabeçalho deve receber apenas uma informação.');
        $settings = $connection->getSettingsForMethod($config['method']);
        if ('database' === $config['method']) {
            self::identifier($config['table'] ?? '');
            if ($config['root_mapping'] || $config['item_mapping'] || $config['product_item_mapping'] || $config['service_item_mapping'] || !empty($config['header_path'])) throw new \InvalidArgumentException('Itens e envelopes compostos devem ser enviados por API ou WebService. Para banco de dados, use uma origem transacional específica do ERP.');
            $check = array_values($config['mapping']);
            if ('approval' === $config['purpose']) $check = [...$check, ...self::keys($config), $config['status_column'] ?? ''];
            foreach ($check as $column) self::identifier($column);
        } else {
            $endpoint = trim((string) ($settings['endpoint'] ?? ''));
            $activeServices = [];
            foreach ($settings['webservices'] ?? [] as $service) if (is_array($service) && !empty($service['id']) && ($service['active'] ?? true)) $activeServices[(string) $service['id']] = $service;
            $configuredServiceIds = array_values(array_unique(array_filter([(string) ($config['service_id'] ?? ''), (string) ($config['list_service_id'] ?? ''), (string) ($config['decision_service_id'] ?? '')])));
            $endpoints = [];
            foreach ($configuredServiceIds as $serviceId) {
                if (!isset($activeServices[$serviceId])) throw new \InvalidArgumentException('WebService vinculado não está ativo.');
                $endpoints[] = trim((string) ($activeServices[$serviceId]['endpoint'] ?? $endpoint));
            }
            if ([] === $endpoints) $endpoints[] = $endpoint;
            foreach ($endpoints as $candidate) {
                if (!preg_match('#^https?://#i', $candidate)) $candidate = 'http://'.$candidate;
                if (!filter_var($candidate, FILTER_VALIDATE_URL) || !in_array(parse_url($candidate, PHP_URL_SCHEME), ['http', 'https'], true)) throw new \InvalidArgumentException('Salve primeiro o endereço HTTP(S) da conexão ou selecione um WebService ativo.');
            }
            foreach (['mapping', 'root_mapping', 'item_mapping', 'product_item_mapping', 'service_item_mapping'] as $mapping) foreach ($config[$mapping] as $path) self::pathParts($path);
            foreach (['payload_path', 'header_path', 'product_items_path', 'service_items_path', 'decision_collection_path', 'request_id_path'] as $path) if ('' !== trim((string) ($config[$path] ?? ''))) self::pathParts((string) $config[$path]);
            $config['header_collection'] = filter_var($config['header_collection'] ?? false, FILTER_VALIDATE_BOOL);
            $config['items_in_header'] = filter_var($config['items_in_header'] ?? false, FILTER_VALIDATE_BOOL);
            $dateFormat = (string) ($config['date_format'] ?? '');
            $config['date_format'] = in_array($dateFormat, ['', 'd/m/Y'], true) ? $dateFormat : '';
            foreach (('approval' === $config['purpose'] ? ['list_operation', 'decision_operation', 'items_path', 'total_path', 'key_columns', 'status_column'] : ['create_operation']) as $key) {
                if ('' === trim($config[$key] ?? '')) throw new \InvalidArgumentException('Preencha '.$key.' no vínculo.');
            }
            $config['success_operator'] = $config['success_operator'] ?? 'equals';
            if (!in_array($config['success_operator'], ['equals', 'empty', 'truthy'], true)) throw new \InvalidArgumentException('Operador de confirmação inválido.');
            if ('' === trim($config['success_path'] ?? '') || ('equals' === $config['success_operator'] && '' === trim($config['success_value'] ?? ''))) throw new \InvalidArgumentException('Configure o campo e a regra de confirmação do ERP.');
        }
        if ('approval' === $config['purpose']) {
            self::keys($config);
            $statuses = [$config['pending_value'] ?? '', $config['approved_value'] ?? '', $config['rejected_value'] ?? ''];
            if (!$config['approval_only'] && (in_array('', $statuses, true) || 3 !== count(array_unique($statuses)))) throw new \InvalidArgumentException('Informe códigos diferentes para pendente, aprovado e reprovado.');
            if ($config['approval_only'] && 'database' === $config['method']) throw new \InvalidArgumentException('Aprovação exclusiva por operação é suportada somente por API ou WebService.');
        }
        if ('create' === $config['purpose']) $config['verification'] = DocumentVerificationContract::normalize((array) ($config['verification'] ?? []), $config['method']);
        return $config;
    }

    public static function keys(array $config): array
    {
        $keys = array_values(array_filter(array_map('trim', explode(',', $config['key_columns'] ?? ''))));
        if (!$keys || count($keys) > 8) throw new \InvalidArgumentException('Informe a chave completa do objeto (até oito campos).');
        return $keys;
    }

    public function list(ErpConnection $connection, array $config, int $page): array
    {
        $offset = (max(1, $page) - 1) * 15;
        if ('database' !== $config['method']) {
            $payload = ['page' => max(1, $page), 'page_size' => 15];
            if (empty($config['approval_only'])) $payload['status'] = $config['pending_value'];
            $response = $this->remote($connection, $config, 'list_operation', $payload);
            $items = self::readPath($response, $config['items_path']);
            $total = self::readPath($response, $config['total_path']);
            if (!is_array($items) || !is_numeric($total) || count($items) > 15) throw new \RuntimeException('O ERP deve retornar a coleção paginada (máximo 15) e o total configurados.');
            $rows = [];
            foreach ($items as $item) {
                $keys = [];
                foreach (self::keys($config) as $key) $keys[$key] = self::readPath($item, $key);
                $data = [];
                foreach ($config['mapping'] as $key => $path) $data[$key] = self::readPath($item, $path);
                $rows[] = ['keys' => $keys, 'data' => $data];
            }
            return ['rows' => $rows, 'total' => (int) $total];
        }
        [$pdo, $quote, $table] = $this->database($connection, $config);
        $where = $quote($config['status_column']).' = ?';
        $count = $pdo->prepare('SELECT COUNT(*) FROM '.$table.' WHERE '.$where);
        $count->execute([$config['pending_value']]);
        $columns = array_values(array_unique([...self::keys($config), ...array_values($config['mapping'])]));
        $sql = 'SELECT '.implode(', ', array_map($quote, $columns)).' FROM '.$table.' WHERE '.$where.' ORDER BY '.implode(', ', array_map($quote, self::keys($config)));
        $driver = $connection->getSettingsForMethod('database')['driver'] ?? 'sqlserver';
        $sql .= in_array($driver, ['mysql', 'mariadb', 'postgresql'], true) ? ' LIMIT 15 OFFSET '.$offset : ' OFFSET '.$offset.' ROWS FETCH NEXT 15 ROWS ONLY';
        $statement = $pdo->prepare($sql);
        $statement->execute([$config['pending_value']]);
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $keys = array_intersect_key($row, array_flip(self::keys($config)));
            $data = [];
            foreach ($config['mapping'] as $key => $column) $data[$key] = $row[$column] ?? null;
            $rows[] = ['keys' => $keys, 'data' => $data];
        }
        return ['rows' => $rows, 'total' => (int) $count->fetchColumn()];
    }

    public function decide(ErpConnection $connection, array $config, array $keys, string $decision, string $requestKey): string
    {
        if (!in_array($decision, ['approve', 'reject'], true)) throw new \InvalidArgumentException('Decisão inválida.');
        if (!empty($config['approval_only']) && 'approve' !== $decision) throw new \InvalidArgumentException('Este WebService aceita somente aprovação. A reprovação deve seguir a rotina configurada no ERP.');
        if (array_diff(self::keys($config), array_keys($keys)) || count($keys) !== count(self::keys($config))) throw new \InvalidArgumentException('A chave completa do registro é obrigatória.');
        foreach ($keys as $value) if (!is_scalar($value) || '' === (string) $value) throw new \InvalidArgumentException('Chave inválida.');
        $status = $config['approve' === $decision ? 'approved_value' : 'rejected_value'] ?? '';
        if ('database' !== $config['method']) {
            $payload = [];
            if (!empty($config['decision_collection_path'])) {
                $record = [];
                foreach ($keys as $path => $value) self::putPath($record, $path, $value);
                self::appendPath($payload, (string) $config['decision_collection_path'], $record);
            } else {
                foreach ($keys as $path => $value) self::putPath($payload, $path, $value);
                self::putPath($payload, $config['status_column'], $status);
                $payload['expected_status'] = $config['pending_value'];
            }
            return $this->confirmed($this->remote($connection, $config, 'decision_operation', $payload, $requestKey), $config);
        }
        [$pdo, $quote, $table] = $this->database($connection, $config);
        $where = [];
        foreach ($keys as $column => $value) $where[] = $quote($column).' = ?';
        $where[] = $quote($config['status_column']).' = ?';
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('UPDATE '.$table.' SET '.$quote($config['status_column']).' = ? WHERE '.implode(' AND ', $where));
            $statement->execute([$status, ...array_values($keys), $config['pending_value']]);
            if (1 !== $statement->rowCount()) throw new \RuntimeException('O registro foi alterado por outro usuário ou a chave não é única. Nenhuma alteração confirmada.');
            $pdo->commit();
            return 'ERP confirmou a alteração de um registro.';
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public function create(ErpConnection $connection, array $config, array $data, string $requestKey, ?callable $onResponse = null): string
    {
        if ('create' !== $config['purpose']) throw new \InvalidArgumentException('Selecione um vínculo de envio.');
        if (($config['preset']??'')==='senior-gravar-ordem' && ($config['mapping']['notes']??'')==='obsOcp') {
            $data['notes']=PurchaseOrderFeed::marker($requestKey).' '.($data['notes']??'');
        }
        $payload = 'database' === $config['method'] ? $this->databasePayload($config, $data) : $this->documentPayload($config, $data);
        if (!$payload) throw new \InvalidArgumentException('Não há campos vinculados para envio.');
        if ('database' !== $config['method']) {
            $response = $this->remote($connection, $config, 'create_operation', $payload, $requestKey);
            if ($onResponse) $onResponse($response);
            if (($config['preset']??'')==='senior-gravar-ordem') return 'OC '.SeniorSupply::orderNumber($response,$data);
            return $this->confirmed($response, $config);
        }
        [$pdo, $quote, $table] = $this->database($connection, $config);
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('INSERT INTO '.$table.' ('.implode(', ', array_map($quote, array_keys($payload))).') VALUES ('.implode(', ', array_fill(0, count($payload), '?')).')');
            $statement->execute(array_values($payload));
            if (1 !== $statement->rowCount()) throw new \RuntimeException('O ERP não confirmou a inclusão de um registro.');
            $insertedId = null;
            try { $insertedId = $pdo->lastInsertId(); } catch (\Throwable) { /* Some ERP drivers do not expose generated identifiers. */ }
            $pdo->commit();
            if ($onResponse) $onResponse(['id'=>$insertedId]);
            return 'ERP confirmou a inclusão do registro.';
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    /** @param array<string, mixed> $config @param array<string, mixed> $data @return array<string, mixed> */
    private function databasePayload(array $config, array $data): array
    {
        $payload = [];
        foreach ($config['mapping'] as $key => $target) if (array_key_exists($key, $data) && is_scalar($data[$key])) $payload[$target] = $data[$key];

        return $payload;
    }

    /**
     * Builds nested SOAP/API payloads from KFlow360's standard document and item fields.
     * Header and item routes are chosen in the saved company-scoped binding.
     *
     * @param array<string, mixed> $config @param array<string, mixed> $data @return array<string, mixed>
     */
    private function documentPayload(array $config, array $data): array
    {
        $payload = [];
        $header = [];
        $headerPath = trim((string) ($config['header_path'] ?? ''));
        if ('' !== $headerPath) $headerTarget = &$header;
        else $headerTarget = &$payload;
        foreach ($config['mapping'] as $key => $target) {
            if (!array_key_exists($key, $data) || !is_scalar($data[$key])) continue;
            if(($config['preset']??'')==='senior-gerar-solicitacao'&&$target==='numSol'&&trim((string)$data[$key])==='')continue;
            self::putPath($headerTarget, '' !== $headerPath ? $target : $this->payloadPath($config, $target), $this->mappedValue($data[$key], $config));
        }
        foreach ($config['root_mapping'] ?? [] as $key => $target) {
            if (!array_key_exists($key, $data) || !is_scalar($data[$key])) continue;
            self::putPath($payload, $this->payloadPath($config, $target), $this->mappedValue($data[$key], $config));
        }

        foreach ((array) ($data['items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $type = 'service' === ($item['type'] ?? '') ? 'service' : 'product';
            $itemsPath = trim((string) ($config['service' === $type ? 'service_items_path' : 'product_items_path'] ?? ''));
            if ('' === $itemsPath) continue;
            $line = [];
            $itemMapping = array_replace((array) ($config['item_mapping'] ?? []), (array) ($config[$type.'_item_mapping'] ?? []));
            foreach ($itemMapping as $key => $target) {
                if (!array_key_exists($key, $item) || !is_scalar($item[$key]) || ('' === (string) $item[$key] && $key !== 'derivation')) continue;
                self::putPath($line, $target, $this->mappedValue($item[$key], $config));
            }
            if (!$line) continue;
            if (!empty($config['items_in_header'])) self::appendPath($headerTarget, $itemsPath, $line);
            else self::appendPath($payload, $this->payloadPath($config, $itemsPath), $line);
        }

        if ('' !== $headerPath) {
            $headerValue = !empty($config['header_collection']) ? [$headerTarget] : $headerTarget;
            self::putPath($payload, $this->payloadPath($config, $headerPath), $headerValue);
        }
        unset($headerTarget);

        return $payload;
    }

    /** @param array<string, mixed> $config */
    private function payloadPath(array $config, string $path): string
    {
        $prefix = trim((string) ($config['payload_path'] ?? ''));

        return '' === $prefix ? $path : $prefix.'.'.$path;
    }

    /** @param array<string, mixed> $config */
    private function mappedValue(mixed $value, array $config): mixed
    {
        if ('d/m/Y' === ($config['date_format'] ?? '') && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return substr($value, 8, 2).'/'.substr($value, 5, 2).'/'.substr($value, 0, 4);
        }

        return $value;
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $value */
    private static function appendPath(array &$data, string $path, array $value): void
    {
        $target = &$data;
        $parts = self::pathParts($path);
        $last = array_pop($parts);
        foreach ($parts as $part) {
            if (!isset($target[$part])) $target[$part] = [];
            if (!is_array($target[$part])) throw new \InvalidArgumentException('Mapeamentos de propriedades em conflito.');
            $target = &$target[$part];
        }
        if (!isset($target[$last])) $target[$last] = [];
        if (!is_array($target[$last]) || !array_is_list($target[$last])) throw new \InvalidArgumentException('O destino dos itens deve ser uma coleção.');
        $target[$last][] = $value;
    }

    private function database(ErpConnection $connection, array $config): array
    {
        $settings = $connection->getSettingsForMethod('database');
        $driver = $settings['driver'] ?? 'sqlserver';
        $quote = static function (string $column) use ($driver): string {
            self::identifier($column);
            return implode('.', array_map(static fn ($part) => match ($driver) { 'sqlserver' => '['.$part.']', 'mysql', 'mariadb' => '`'.$part.'`', default => '"'.$part.'"' }, explode('.', $column)));
        };
        return [$this->schema->open($settings), $quote, $quote($config['table'])];
    }

    public function lookup(ErpConnection $connection, array $source, string $term, int $page): array
    {
        if(($source['adapter']??'')==='senior_service_directory')return (new SeniorServiceDirectory($this,$this->cache??new \Symfony\Component\Cache\Adapter\ArrayAdapter()))->page($connection,array_replace($source,['_term'=>$term]),$page);
        $config = $source + ['list_operation' => $source['operation'] ?? ''];
        $payload = json_decode(($source['parameters'] ?? '') ?: '{}', true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) throw new \InvalidArgumentException('Parâmetros da lista inválidos.');
        $offset = ($source['pagination'] ?? '') === 'senior_offset';
        if ($offset) {
            foreach (['allowed_origins'=>'codOri','allowed_families'=>'codFam'] as $filter=>$field) {
                if (!empty($source[$filter])) $payload['parameters'][$field] = array_map(static fn ($code) => [$field=>$code], $source[$filter]);
            }
        } else self::putPath($payload,($source['search_param']??'')?:'q',$term);
        if ($offset && $page <= 1 && !empty($source['omit_first_page_index'])) {
            unset($payload['parameters']['indicePagina']);
        } else {
            self::putPath($payload,($source['page_param']??'')?:'page',$offset ? self::seniorPageBounds($page,20)[0] : max(1,$page));
        }
        self::putPath($payload,($source['size_param']??'')?:'page_size',$offset ? self::seniorPageBounds($page,20)[1] : 20);
        // Cache source pages, not text matches: successive keystrokes can reuse Senior pages.
        $cacheKey = 'KFlow360.lookup.page.'.hash('sha256', json_encode([$connection->getId(), $connection->getSettingsForMethod($config['method']), $config, $payload], JSON_THROW_ON_ERROR));
        $cached = $this->cache?->getItem($cacheKey);
        $response = $cached?->isHit() ? $cached->get() : $this->remote($connection, $config, 'list_operation', $payload);
        $rows = self::readPath($response, $source['items_path'] ?? 'data.items');
        if ($offset) {
            $body = $response['result'] ?? $response;
            if (!self::seniorEmptyPage($body) && ((string) ($body['tipoRetorno'] ?? '') !== '0' || !empty($body['erroExecucao']))) throw new \InvalidArgumentException(SeniorReadError::message($body));
            $rows = self::readPath($response, $source['items_path']) ?? self::readPath($body, $source['items_path']) ?? [];
            if (is_array($rows) && !array_is_list($rows)) $rows = [$rows];
        }
        if (!is_array($rows) || count($rows) > 20) throw new \RuntimeException('A origem deve devolver uma coleção paginada de até 20 itens.');
        if ($cached && !$cached->isHit()) { $cached->set($response)->expiresAfter(300); $this->cache->save($cached); }
        $items = [];
        foreach ($rows as $row) {
            if(!empty($source['company_column']))CatalogCompanyScope::assertRow($row,$source['company_column'],(string)($connection->getSettingsForMethod($source['method'])['company_code']??''));
            foreach (['allowed_origins' => 'origin_column', 'allowed_families' => 'family_column'] as $allowed => $column) {
                if (empty($source[$allowed])) continue;
                if (empty($source[$column])) throw new \InvalidArgumentException('Vincule a origem e a família utilizadas no filtro de produtos.');
                $code = self::readPath($row, $source[$column]);
                if (!is_scalar($code) || !in_array(trim((string) $code), $source[$allowed], true)) continue 2;
            }
            $value = self::readPath($row, $source['value']); $label = self::readPath($row, $source['label']);
            if (!is_scalar($value) || !is_scalar($label)) continue;
            if ($offset && $term !== '' && mb_stripos("$value $label", $term) === false) continue;
            $items[] = ['value' => (string) $value, 'label' => (string) $label, 'barcode' => !empty($source['barcode']) ? (string) self::readPath($row, $source['barcode']) : '', 'company' => !empty($source['company_column'])?(string)self::readPath($row,$source['company_column']):'', 'family'=>!empty($source['family_column'])?(string)self::readPath($row,$source['family_column']):'', 'origin'=>!empty($source['origin_column'])?(string)self::readPath($row,$source['origin_column']):'', 'unit'=>!empty($source['unit_column'])?(string)self::readPath($row,$source['unit_column']):''];
            $price=!empty($source['price_column'])?self::readPath($row,$source['price_column']):null;
            $items[array_key_last($items)]['average_price']=is_numeric($price)&&is_finite((float)$price)&&(float)$price>=0?(float)$price:null;
        }
        return ['items' => $items, 'more' => count($rows) === 20];
    }

    public function validateWrite(array $config): array
    {
        if (!in_array($config['method'] ?? '', ['database','api','webservice'], true) || !in_array($config['action'] ?? '', ['insert','update','delete'], true)) throw new \InvalidArgumentException('Método ou ação inválidos.');
        $config['mapping'] = array_filter($config['mapping'] ?? [], static fn ($v) => is_string($v) && trim($v) !== '');
        if ($config['action'] !== 'delete' && !$config['mapping']) throw new \InvalidArgumentException('Vincule os campos que poderão ser gravados.');
        if (count(array_unique($config['mapping'])) !== count($config['mapping'])) throw new \InvalidArgumentException('Cada destino deve receber apenas um campo.');
        $keys = $config['action'] === 'insert' ? [] : self::keys($config);
        foreach ([...array_values($config['mapping']), ...$keys] as $path) $config['method'] === 'database' ? self::identifier($path) : self::pathParts($path);
        if ($config['method'] === 'database') self::identifier($config['table'] ?? '');
        else {
            if (empty($config['write_operation']) || empty($config['success_path']) || trim($config['success_value'] ?? '') === '') throw new \InvalidArgumentException('Configure a operação e a confirmação de sucesso do ERP.');
            self::pathParts($config['success_path']);
            if (($config['success_operator'] ?? '') === 'all_equals') self::pathParts($config['success_field'] ?? '');
            if (!in_array($config['http_method'] ?? 'POST', ['POST','PUT','PATCH','DELETE'], true)) throw new \InvalidArgumentException('Método HTTP de gravação inválido.');
        }
        return $config;
    }

    public function write(ErpConnection $connection, array $config, array $data, array $keys, string $requestKey): string
    {
        $config = $this->validateWrite($config);
        if(($config['preset']??'')==='senior-service-write')return SeniorServiceWrite::execute($this,$connection,$config,$data,$keys,fn(array $body)=>$this->remote($connection,$config,'write_operation',$body,$requestKey));
        $expectedKeys = $config['action'] === 'insert' ? [] : self::keys($config);
        if (array_diff($expectedKeys, array_keys($keys)) || array_diff(array_keys($keys), $expectedKeys)) throw new \InvalidArgumentException('Informe a chave completa do registro.');
        foreach ($keys as $value) if (!is_scalar($value) || trim((string) $value) === '') throw new \InvalidArgumentException('Chave vazia ou inválida.');
        $data=self::protectRecordKeys($config,$data,$keys);
        $payload = [];
        foreach ($data as $field => $value) {
            if (!isset($config['mapping'][$field]) || !is_scalar($value)) throw new \InvalidArgumentException('Campo não autorizado no vínculo.');
            $payload[$config['mapping'][$field]] = $value;
        }
        if ($config['action'] !== 'delete' && !$payload) throw new \InvalidArgumentException('Selecione ao menos um campo para gravar.');
        if ($config['action'] === 'delete' && $payload) throw new \InvalidArgumentException('Exclusão recebe somente a chave.');
        if ($config['method'] !== 'database') {
            $body = [];
            foreach ($keys + $payload as $path => $value) self::putPath($body, $path, $value);
            return $this->confirmed($this->remote($connection, $config, 'write_operation', $body, $requestKey), $config);
        }
        [$pdo, $quote, $table] = $this->database($connection, $config);
        $where = implode(' AND ', array_map(static fn ($key) => $quote($key).' = ?', array_keys($keys)));
        $pdo->beginTransaction();
        try {
            if ($config['action'] === 'insert') {
                $sql = 'INSERT INTO '.$table.' ('.implode(', ',array_map($quote,array_keys($payload))).') VALUES ('.implode(', ',array_fill(0,count($payload),'?')).')'; $params=array_values($payload);
            } else {
                $sql = $config['action'] === 'delete' ? 'DELETE FROM '.$table.' WHERE '.$where : 'UPDATE '.$table.' SET '.implode(', ',array_map(static fn ($field) => $quote($field).' = ?',array_keys($payload))).' WHERE '.$where;
                $params = $config['action'] === 'delete' ? array_values($keys) : [...array_values($payload), ...array_values($keys)];
            }
            $statement=$pdo->prepare($sql);$statement->execute($params);
            if ($statement->rowCount() !== 1) throw new \RuntimeException('A chave não identificou exatamente um registro; operação desfeita.');
            $pdo->commit();return 'ERP confirmou a operação em um registro.';
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public static function protectRecordKeys(array $config,array $data,array $keys):array
    {
        if(($config['action']??'')!=='update')return $data;
        foreach($data as $field=>$value){
            $destination=$config['mapping'][$field]??null;
            if($destination===null||!array_key_exists($destination,$keys))continue;
            if(!is_scalar($value)||(string)$value!==(string)$keys[$destination])throw new \InvalidArgumentException('O código que identifica o registro não pode ser alterado. Ajuste somente os demais campos.');
            unset($data[$field]);
        }
        return $data;
    }

    public function readUsers(ErpConnection $connection, string $method, array $access): array
    {
        $cacheKey='KFlow360.directory.'.hash('sha256',json_encode([$connection->getId(),$connection->getSettingsForMethod($method),$access],JSON_THROW_ON_ERROR));
        $cached=$this->cache?->getItem($cacheKey);
        if ($cached?->isHit()) return $cached->get();
        if (empty($access['endpoint']) || empty($access['items_path'])) throw new \InvalidArgumentException('Configure a operação e o caminho da coleção de usuários.');
        $payload = $access['parameters'] ?? [];
        if (is_string($payload)) {
            $payload = json_decode($payload ?: '{}', true, 16, JSON_THROW_ON_ERROR);
        }
        if (!is_array($payload) || array_is_list($payload)) throw new \InvalidArgumentException('Os parâmetros fixos da consulta de usuários devem ser um objeto JSON.');
        if ($method !== 'webservice') $payload += ['page' => 1, 'page_size' => 100];
        $response = $this->remote($connection, [
            'method' => $method,
            'list_operation' => $access['endpoint'],
            'soap_style' => $access['soap_style'] ?? ($method === 'webservice' ? 'named' : ''),
            'list_service_id' => $access['webservice_id'] ?? '',
            'soap_user_path' => $access['soap_user_path'] ?? '',
            'soap_password_path' => $access['soap_password_path'] ?? '',
            'soap_encryption_path' => $access['soap_encryption_path'] ?? '',
        ], 'list_operation', $payload);
        if (!empty($response['result']['erroExecucao'] ?? $response['erroExecucao'] ?? null)) throw new \InvalidArgumentException('O ERP recusou a consulta do diretório de usuários.');
        $rows = self::readPath($response,$access['items_path']);
        if (!is_array($rows)) throw new \InvalidArgumentException('A origem deve retornar uma coleção de usuários.');
        if (!array_is_list($rows)) $rows = [$rows];
        if ($cached) {$cached->set($rows)->expiresAfter(300);$this->cache->save($cached);}
        return $rows;
    }

    public function readForm(ErpConnection $connection, array $query, int $page, int $perPage = 10): array
    {
        $perPage = max(1, min(100, $perPage));
        $payload = json_decode($query['parameters'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) throw new \InvalidArgumentException('Parâmetros de consulta devem ser um objeto JSON.');
        $index = max(1, $page);
        if (($query['pagination'] ?? '') === 'senior_offset') $index = self::seniorPageBounds($page,$perPage)[0];
        if (($query['pagination'] ?? '') === 'senior_offset' && $page <= 1 && !empty($query['omit_first_page_index'])) {
            unset($payload['parameters']['indicePagina']);
        } else {
            self::putPath($payload, ($query['page_param'] ?? '') ?: 'page', $index);
        }
        self::putPath($payload, ($query['size_param'] ?? '') ?: 'page_size', ($query['pagination'] ?? '') === 'senior_offset' ? self::seniorPageBounds($page,$perPage)[1] : $perPage);
        return $this->remote($connection, $query + ['list_operation' => $query['operation']], 'list_operation', $payload);
    }

    public function queryRead(ErpConnection $connection, array $query, array $parameters): array
    {
        return $this->remote($connection, $query + ['list_operation'=>$query['operation']], 'list_operation', $parameters);
    }

    /** SELECT/GET/SOAP consultation only. Never calls the document creation operation. */
    public function verificationPage(ErpConnection $connection, array $binding, array $config, array $expected, int $page): array
    {
        if(($config['query_adapter']??'')==='senior_dbinfo')return ['rows'=>$this->seniorVerificationRead($connection,$binding,$config,$expected),'more'=>false];
        if ($binding['method'] === 'database') {
            [$pdo, $quote, $table] = $this->database($connection, ['table'=>$config['table']]);
            $columns = array_values(array_unique(array_column($expected, 'response')));
            $where = array_map(static fn($key) => $quote($key['response']).' = ?', $expected);
            $statement = $pdo->prepare('SELECT '.implode(', ', array_map($quote, $columns)).' FROM '.$table.' WHERE '.implode(' AND ', $where));
            $statement->execute(array_column($expected, 'value'));
            $row = $statement->fetch(\PDO::FETCH_ASSOC); $statement->closeCursor();
            return ['rows'=>$row ? [$row] : [], 'more'=>false];
        }
        $parameters = $config['parameters'];
        foreach ($expected as $key) if (!empty($key['request'])) self::putPath($parameters, $key['request'], ($key['type'] ?? '') === 'number' ? (int)$key['value'] : $key['value']);
        if (!empty($config['page_param'])) self::putPath($parameters, $config['page_param'], in_array($config['page_mode'] ?? '', ['offset','senior_range'], true) ? ($page-1)*$config['page_size']+1 : $page);
        if (!empty($config['size_param'])) self::putPath($parameters, $config['size_param'], ($config['page_mode'] ?? '') === 'senior_range' ? $page*$config['page_size'] : $config['page_size']);
        $query = array_replace($binding, ['operation'=>$config['operation'], 'list_operation'=>$config['operation'], 'list_service_id'=>($config['service_id'] ?? '') ?: ($binding['service_id'] ?? '')]);
        $response = $this->queryRead($connection, $query, $parameters);
        if (!empty($config['success_path']) && (string)DocumentVerificationContract::read($response,$config['success_path']) !== (string)($config['success_value']??'')) throw new \RuntimeException('O ERP não confirmou a execução da consulta.');
        if (!empty($config['error_path'])) {
            $error = DocumentVerificationContract::read($response, $config['error_path']);
            if ($error !== null && $error !== '' && $error !== []) throw new \RuntimeException('O ERP retornou erro durante a conferência.');
        }
        $rows = DocumentVerificationContract::rows(DocumentVerificationContract::read($response, $config['rows_path'] ?? ''));
        $more = !empty($config['page_param']) && (empty($config['more_path']) ? count($rows) >= $config['page_size'] : filter_var(DocumentVerificationContract::read($response, $config['more_path']), FILTER_VALIDATE_BOOL));
        return ['rows'=>$rows, 'more'=>$more];
    }

    public function seniorVerificationRead(ErpConnection $connection,array $binding,array $config,array $expected,bool $count=false):array
    {
        if($binding['method']!=='webservice'||($config['operation']??'')!=='GetDBInfo')throw new \InvalidArgumentException('Vínculo de leitura Senior inválido.');
        $query=array_replace($binding,['operation'=>'GetDBInfo','list_operation'=>'GetDBInfo','list_service_id'=>$config['service_id']??'','soap_style'=>'named','soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption']);
        return SeniorDatabaseRead::rows($this->queryRead($connection,$query,SeniorDatabaseRead::parameters($config['table'],$expected,$config['select_columns']??[],$count)));
    }

    /** Exact source count. Never return a page size or a partial count as a total. */
    public function total(ErpConnection $connection, array $query): int
    {
        $key='KFlow360.total.'.hash('sha256',json_encode([$connection->getId(),$connection->getSettingsForMethod($query['method']),$query],JSON_THROW_ON_ERROR));
        $cached=$this->cache?->getItem($key);
        if ($cached?->isHit()) return $cached->get();
        $parameters=json_decode(($query['parameters']??'')?:'{}',true,32,JSON_THROW_ON_ERROR);
        foreach (['allowed_origins'=>'codOri','allowed_families'=>'codFam'] as $filter=>$field) if (!empty($query[$filter])) $parameters['parameters'][$field]=array_map(static fn($code)=>[$field=>$code],$query[$filter]);
        if (($query['pagination']??'')==='senior_offset') {
            $count=CatalogCardinality::count(function(int $index) use($connection,$query,$parameters):bool {
                self::putPath($parameters,($query['page_param']??'')?:'parameters.indicePagina',$index);
                self::putPath($parameters,($query['size_param']??'')?:'parameters.limitePagina',$index);
                $r=$this->queryRead($connection,$query,$parameters);$body=$r['result']??$r;
                if (self::seniorEmptyPage($body)) return false;
                if (!empty($body['erroExecucao']) || (string)($body['tipoRetorno']??'')!=='0') throw new \RuntimeException('O ERP recusou a contagem.');
                $rows=self::readPath($r,$query['items_path'])??self::readPath($body,$query['items_path']);
                return is_array($rows)&&count($rows)>0;
            });
        } else {
            if (empty($query['total_path'])) throw new \InvalidArgumentException('Vincule o campo de total retornado pela API/WebService.');
            $r=$this->readForm($connection,$query,1);$value=self::readPath($r,$query['total_path']);
            if (!is_numeric($value)||(float)$value<0||(float)$value!==(float)(int)$value) throw new \RuntimeException('A origem não retornou um total válido.');
            $count=(int)$value;
        }
        if ($cached) {$cached->set($count)->expiresAfter(300);$this->cache->save($cached);}
        return $count;
    }

    public function existsAt(ErpConnection $c,array $query,int $index):bool
    {
        $p=json_decode(($query['parameters']??'')?:'{}',true,32,JSON_THROW_ON_ERROR);
        foreach(['allowed_origins'=>'codOri','allowed_families'=>'codFam'] as $filter=>$field)if(!empty($query[$filter]))$p['parameters'][$field]=array_map(static fn($value)=>[$field=>$value],$query[$filter]);
        self::putPath($p,($query['page_param']??'')?:'parameters.indicePagina',$index);
        self::putPath($p,($query['size_param']??'')?:'parameters.limitePagina',$index);
        $r=$this->queryRead($c,$query,$p);$body=$r['result']??$r;
        if(self::seniorEmptyPage($body))return false;
        if(!empty($body['erroExecucao'])||(string)($body['tipoRetorno']??'')!=='0')throw new \RuntimeException('O ERP recusou a contagem.');
        $rows=self::readPath($r,$query['items_path'])??self::readPath($body,$query['items_path']);
        if($rows===null)return false;
        if(!is_array($rows))throw new \RuntimeException('Coleção inválida na contagem.');
        if(array_is_list($rows)&&count($rows)>1)throw new \RuntimeException('A origem não respeitou o índice individual de contagem.');
        return count($rows)>0;
    }

    private function remote(ErpConnection $connection, array $config, string $operation, array $payload, string $requestKey = ''): array
    {
        $this->schema->releaseSession();
        $settings = $connection->getSettingsForMethod($config['method']);
        $endpoint = $settings['endpoint'] ?? '';
        $port = ($config['port'] ?? '') ?: ($settings['port'] ?? '');
        if ($port !== '') {
            if (!ctype_digit((string) $port) || (int) $port < 1 || (int) $port > 65535) throw new \InvalidArgumentException('Porta inválida. Use um número entre 1 e 65535.');
            $endpoint = preg_replace('#^(https?://(?:\[[^\]]+\]|[^/:]+))(?::[0-9]+)?#', '${1}:'.$port, $endpoint);
        }
        $serviceId = match ($operation) {
            'list_operation' => (string) ($config['list_service_id'] ?? $config['service_id'] ?? ''),
            'decision_operation' => (string) ($config['decision_service_id'] ?? $config['service_id'] ?? ''),
            default => (string) ($config['service_id'] ?? ''),
        };
        if ('' !== $serviceId) {
            $selected = null;
            foreach ($settings['webservices'] ?? [] as $service) if (($service['id'] ?? '') === $serviceId && ($service['active'] ?? true)) $selected=$service;
            if (!$selected) throw new \InvalidArgumentException('WebService vinculado não está ativo.');
            $endpoint = trim($selected['endpoint'] ?? '');
            if (!preg_match('#^https?://#i',$endpoint)) $endpoint='http://'.$endpoint;
            if (!empty($selected['port']) && !parse_url($endpoint,PHP_URL_PORT)) $endpoint=preg_replace('#^(https?://[^/]+)#','$1:'.$selected['port'],$endpoint);
        }
        if (!empty($config['_branch_order']) && $operation==='create_operation' && ($config['preset']??'')==='senior-gravar-ordem') $endpoint=SeniorSupply::wsdl($connection);
        if (!in_array(parse_url($endpoint, PHP_URL_SCHEME), ['http', 'https'], true)) throw new \InvalidArgumentException('Endpoint HTTP(S) obrigatório.');
        $failureKey = 'KFlow360.remote.failure.'.hash('sha256', implode('|', [(string) ($connection->getId() ?? spl_object_id($connection)), (string) $config['method'], $endpoint, (string) ($config[$operation] ?? '')]));
        $failure = $this->cache?->getItem($failureKey);
        if ($failure?->isHit()) throw new \RuntimeException('A origem remota está temporariamente indisponível. A próxima tentativa será liberada em alguns segundos.');
        if ('webservice' === $config['method']) {
            if (!class_exists(\SoapClient::class)) throw new \RuntimeException('Extensão SOAP indisponível.');
            try {
                $timeout = max(1, min(120, (int) ($settings['timeout_seconds'] ?? 45)));
                // Only contract loading is retry-safe. Never catch the SOAP write here.
                try {
                    $client = $this->webServiceTransport->soapClient($endpoint, ['exceptions' => true, 'connection_timeout' => min(15, $timeout), 'cache_wsdl' => WSDL_CACHE_BOTH, 'login' => $settings['username'] ?? '', 'password' => $this->cipher->decrypt($settings['password_encrypted'] ?? ''), 'stream_context' => stream_context_create(['http' => ['timeout' => $timeout]])], $settings);
                } catch (\Throwable $error) {
                    if ($operation!=='create_operation' || ($config['preset']??'')!=='senior-gravar-ordem') throw $error;
                    throw new OrderContractUnavailable(OrderContractUnavailable::reason($error),0,$error);
                }
                if (!empty($config['_branch_order'])) $client->__setLocation(explode('?',$endpoint)[0]);
                if ($requestKey && '' !== trim((string) ($config['request_id_path'] ?? ''))) self::putPath($payload, (string) $config['request_id_path'], $requestKey);
                foreach (['soap_user_path' => ($settings['username'] ?? ''), 'soap_password_path' => $this->cipher->decrypt($settings['password_encrypted'] ?? ''), 'soap_encryption_path' => (string) ($settings['encryption'] ?? '0')] as $key => $value) {
                    if (!empty($config[$key])) self::putPath($payload, $config[$key], $value);
                }
                if (($config['pagination'] ?? '') === 'senior_offset' || (($config['soap_user_path'] ?? '') === 'user' && ($config['soap_password_path'] ?? '') === 'password' && ($config['soap_encryption_path'] ?? '') === 'encryption')) $payload = array_replace(array_fill_keys(['user','password','encryption','parameters'], null), $payload);
                $arguments = 'named' === ($config['soap_style'] ?? '') ? array_map(static fn ($value, $key) => new \SoapParam($value, $key), array_values($payload), array_keys($payload)) : [$payload];
                $response = $client->__soapCall($config[$operation], $arguments);
                if ($failure) $this->cache->deleteItem($failureKey);
                return self::normalizeSoapResponse(json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR) ?? []);
            } catch (\SoapFault $exception) {
                if ($failure) { $failure->set(true)->expiresAfter(15); $this->cache->save($failure); }
                throw $exception;
            }
        }
        $path = $config[$operation] ?? '';
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '://')) throw new \InvalidArgumentException('Use uma rota relativa iniciada por / no servidor configurado.');
        $headers = ['Accept' => 'application/json'];
        $token = $this->cipher->decrypt($settings['token_encrypted'] ?? '');
        if ($token) $headers['api_key' === ($settings['authentication'] ?? '') ? ($settings['api_key_name'] ?: 'Authorization') : 'Authorization'] = 'api_key' === ($settings['authentication'] ?? '') ? $token : 'Bearer '.$token;
        if ('oauth_client' === ($settings['authentication'] ?? '') && !$token) throw new \RuntimeException('Configure um token OAuth válido na conexão antes do envio.');
        if ($requestKey) $headers['Idempotency-Key'] = $requestKey;
        $options = ['headers' => $headers, 'timeout' => 8, 'max_duration' => 10, 'max_redirects' => 0];
        $options['list_operation' === $operation ? 'query' : 'json'] = $payload;
        try {
            $response = $this->http->request('list_operation' === $operation ? 'GET' : ($config['http_method'] ?? 'POST'), rtrim($endpoint, '/').$path, $options);
            $status = $response->getStatusCode();
            if ($status >= 500 && $failure) { $failure->set(true)->expiresAfter(15); $this->cache->save($failure); }
            if ($status < 200 || $status >= 300) throw new \RuntimeException('O ERP respondeu HTTP '.$status.'.');
            $result = $response->toArray(false);
            if ($failure) $this->cache->deleteItem($failureKey);
            return $result;
        } catch (TransportExceptionInterface $exception) {
            if ($failure) { $failure->set(true)->expiresAfter(15); $this->cache->save($failure); }
            throw $exception;
        }
    }

    private function confirmed(array $response, array $config): string
    {
        if (($config['preset'] ?? '') === 'senior-gerar-solicitacao') return SeniorDocumentReceipt::solicitation($response);
        if (($config['preset'] ?? '') === 'senior-requisicao-agrupada') return ($config['create_operation'] ?? '') === 'requisicaoAgrupada' ? SeniorDocumentReceipt::reservedRequisition($response) : SeniorDocumentReceipt::requisition($response);
        if (($config['preset'] ?? '') === 'senior-gravar-ordem') return SeniorDocumentReceipt::order($response);
        $cursor = $response;
        foreach (self::pathParts($config['success_path']) as $part) {
            if (!is_array($cursor) || !array_key_exists($part, $cursor)) throw new \RuntimeException('O ERP não retornou o campo de confirmação configurado. Confira no ERP antes de reenviar.');
            $cursor = $cursor[$part];
        }
        $actual = self::readPath($response, $config['success_path']);
        if ('all_equals' === ($config['success_operator'] ?? 'equals')) {
            if (!empty($response['result']['erroExecucao']) || !is_array($actual) || !$actual) throw new \RuntimeException('O ERP não confirmou a gravação dos registros. Confira no ERP antes de reenviar.');
            $rows = array_is_list($actual) ? $actual : [$actual];
            foreach ($rows as $row) {
                $value = self::readPath($row, $config['success_field']);
                if (!is_scalar($value) || (string) $value !== $config['success_value']) throw new \RuntimeException('O ERP recusou pelo menos um registro. Confira o retorno no ERP antes de reenviar.');
            }
            return 'ERP confirmou todos os registros enviados.';
        }
        if ('empty' === ($config['success_operator'] ?? 'equals')) {
            if (null !== $actual && '' !== trim((string) $actual)) throw new \RuntimeException('O ERP retornou uma mensagem de erro. Confira no ERP antes de reenviar.');

            return 'ERP confirmou o resultado configurado.';
        }
        if ('truthy' === ($config['success_operator'] ?? 'equals')) {
            if (!filter_var($actual, FILTER_VALIDATE_BOOL)) throw new \RuntimeException('O retorno do ERP não confirmou o resultado esperado. Confira no ERP antes de reenviar.');

            return 'ERP confirmou o resultado configurado.';
        }
        $actual = is_bool($actual) ? ($actual ? 'true' : 'false') : (string) $actual;
        if ($actual !== $config['success_value']) throw new \RuntimeException('O retorno do ERP não confirmou o resultado esperado. Confira no ERP antes de reenviar.');
        return 'ERP confirmou o resultado configurado.';
    }

    private static function pathParts(string $path): array
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z0-9_]+)*$/D', $path)) throw new \InvalidArgumentException('Caminho de propriedade inválido.');
        return explode('.', $path);
    }

    public static function readPath(mixed $data, string $path): mixed
    {
        foreach (self::pathParts($path) as $part) { if (!is_array($data) || !array_key_exists($part, $data)) return null; $data = $data[$part]; }
        return $data;
    }

    public static function putPath(array &$data, string $path, mixed $value): void
    {
        $target = &$data;
        $parts = self::pathParts($path);
        $leaf = array_pop($parts);
        foreach ($parts as $part) { if (isset($target[$part]) && !is_array($target[$part])) throw new \InvalidArgumentException('Mapeamentos de propriedades em conflito.'); $target = &$target[$part]; }
        $target[$leaf] = $value;
    }

    public static function seniorEmptyPage(array $body): bool
    {
        if (!empty($body['erroExecucao']) || (string) ($body['tipoRetorno'] ?? '') !== '-1') return false;
        $errors=$body['erros']??[];
        if (!$errors || !is_array($errors)) return false;
        foreach (array_is_list($errors)?$errors:[$errors] as $error) {
            if (trim((string) ($error['mensagemErro']??'')) !== 'Registro não encontrado.') return false;
        }
        return true;
    }

    /** PHP unwraps a single RPC result; retain both the decoded fields and their
     * configured result.* paths. Never overwrite an explicit SOAP result. */
    public static function normalizeSoapResponse(array $response): array
    {
        return array_key_exists('result', $response) ? $response : $response + ['result' => $response];
    }

    /** Senior expects inclusive start/end positions, not offset plus count. */
    public static function seniorPageBounds(int $page, int $size): array
    {
        $page=max(1,$page);
        if ($size < 1 || $page > intdiv(PHP_INT_MAX,$size)) throw new \InvalidArgumentException('Página inválida.');
        return [($page-1)*$size+1,$page*$size];
    }
}
