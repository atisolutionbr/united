<?php

namespace App\Service;

use App\Entity\ErpConnection;

final class LookupCatalog
{
    public const FIELDS = ['product', 'service', 'requester', 'project', 'phase', 'warehouse', 'cost_center', 'accounting_account', 'financial_account', 'application_user_code'];
    public function __construct(private readonly DatabaseSchemaInspector $schema, private readonly ProcessGateway $gateway) {}

    public function source(ErpConnection $connection, string $form, string $field): array
    {
        $source=$this->configuredSource($connection,$form,$field);
        if(!in_array($field,['product','service'],true))return $source;
        if($source['method']==='database'){
            if(empty($source['company_column']))throw new \InvalidArgumentException('Vincule a coluna de empresa para pesquisar itens somente da empresa selecionada.');
            return $source;
        }
        $selected=clone $connection;$selected->setConnectionMethod($source['method']);
        $type=$field==='product'?'products':'services';
        return CatalogSelection::query($selected,CatalogCompanyScope::remote($selected,$source,$type),$type);
    }

    private function configuredSource(ErpConnection $connection, string $form, string $field): array
    {
        $contextForm = $form;
        if ($field==='application_user_code') {
            $method=$connection->getConnectionMethod();
            $access=$connection->getSettingsForMethod($method)['user_access']??[];
            if ($method!=='database' && !empty($access['endpoint'])) return ['method'=>$method,'directory'=>$access];
            if ($method==='database' && !empty($access['table'])) return ['method'=>$method,'table'=>$access['table'],'value'=>$access['mapping']['identifier']??'','label'=>$access['mapping']['name']??''];
        }
        if ('product' === $field) $form = 'products';
        if ('service' === $field) $form = 'services';
        foreach (['database', 'api', 'webservice'] as $method) {
            $source = $connection->getSettingsForMethod($method)['lookup_sources'][$form][$field] ?? [];
            if (!empty($source['enabled'])) {
                if (in_array($field, ['product', 'service'], true) && !empty($source['mapping_form'])) {
                    $template = 'service' === $field ? 'services' : 'products';
                    $codeField = 'service' === $field ? 'service_code' : 'product_code';
                    $nameField = 'service' === $field ? 'service_name' : 'product_name';
                    $mapping = self::catalogMapping($connection->getSettingsForMethod($method), $method, $source['mapping_form'], $template);
                    if (empty($mapping[$codeField]) || empty($mapping[$nameField])) throw new \InvalidArgumentException('Vincule código e nome no formulário de '.('service' === $field ? 'Serviços' : 'Produtos').' selecionado para esta lista.');
                    $source = array_replace($source, ['value' => $mapping[$codeField], 'label' => $mapping[$nameField], 'barcode' => $mapping['barcode'] ?? '', 'unit_column'=>$mapping['unit']??'', 'price_column'=>$mapping['average_price']??'', 'company_column' => $mapping['company'] ?? '', 'origin_column' => $mapping['origin_code'] ?? '', 'family_column' => $mapping['family'] ?? '']);
                    if ('database' === $method) $source['table'] = $connection->getSettingsForMethod($method)['bindings'][$source['mapping_form']]['table'] ?? '';
                }
                return $this->withProductFilters(array_replace($source, ['method' => $method]), $connection->getSettingsForMethod($method), $contextForm, $field);
            }
        }
        if ('product' === $field && $connection->getConnectionMethod() === 'database') {
            $binding = FormBindingRegistry::resolve($connection->getSettingsForMethod('database'), 'products', $connection->getProductMapping());
            if (!empty($binding['table'])) return $this->withProductFilters(['method' => 'database', 'table' => $binding['table'], 'value' => $binding['mapping']['product_code'] ?? '', 'label' => $binding['mapping']['product_name'] ?? '', 'barcode' => $binding['mapping']['barcode'] ?? '', 'unit_column'=>$binding['mapping']['unit']??'', 'price_column'=>$binding['mapping']['average_price']??'', 'company_column' => $binding['mapping']['company'] ?? '', 'origin_column' => $binding['mapping']['origin_code'] ?? '', 'family_column' => $binding['mapping']['family'] ?? ''], $connection->getSettingsForMethod('database'), $contextForm, $field);
        }
        if ('service' === $field && $connection->getConnectionMethod() === 'database') {
            $binding = FormBindingRegistry::resolve($connection->getSettingsForMethod('database'), 'services');
            if (!empty($binding['table']) && !empty($binding['mapping']['service_code']) && !empty($binding['mapping']['service_name'])) return ['method' => 'database', 'table' => $binding['table'], 'value' => $binding['mapping']['service_code'], 'label' => $binding['mapping']['service_name'], 'unit_column'=>$binding['mapping']['unit']??'', 'price_column'=>$binding['mapping']['average_price']??'', 'company_column' => $binding['mapping']['company'] ?? ''];
        }
        if ($field === 'product' && in_array($connection->getConnectionMethod(), ['api','webservice'], true)) {
            $method=$connection->getConnectionMethod();$binding=RemoteFormCatalog::binding($connection,'products');$query=$binding['query']??[];$mapping=$binding['mapping']??[];
            if (!empty($query['operation']) && !empty($query['items_path']) && !empty($mapping['product_code']) && !empty($mapping['product_name'])) {
                return $this->withProductFilters($query + ['method'=>$method,'value'=>$mapping['product_code'],'label'=>$mapping['product_name'],'barcode'=>$mapping['barcode']??'','unit_column'=>$mapping['unit']??'','price_column'=>$mapping['average_price']??'','company_column'=>$mapping['company']??'','origin_column'=>$mapping['origin_code']??'','family_column'=>$mapping['family']??'','service_id'=>$connection->getSettingsForMethod($method)['form_services'][$binding['form']]??''], $connection->getSettingsForMethod($method), $contextForm, $field);
            }
        }
        if ($field === 'service' && in_array($connection->getConnectionMethod(), ['api','webservice'], true)) {
            $method=$connection->getConnectionMethod();
            $binding=RemoteFormCatalog::binding($connection,'services');
            $query=$binding['query']??[];$mapping=$binding['mapping']??[];
            if (!empty($query['operation']) && !empty($query['items_path']) && !empty($mapping['service_code']) && !empty($mapping['service_name'])) {
                return $query + ['method'=>$method,'value'=>$mapping['service_code'],'label'=>$mapping['service_name'],'unit_column'=>$mapping['unit']??'','price_column'=>$mapping['average_price']??'','company_column'=>$mapping['company']??'','service_id'=>$connection->getSettingsForMethod($method)['form_services'][$binding['form']]??''];
            }
        }
        throw new \InvalidArgumentException('Configure a origem da lista deste campo em Vínculos de listas.');
    }

    /** @return array<string, mixed> */
    private function withProductFilters(array $source, array $settings, string $process, string $field): array
    {
        if ('product' !== $field || !in_array($process, ['requests', 'requisitions', 'purchase-orders', 'product-needs'], true)) return $source;
        $filters = (array) ($settings['product_catalog_filters'][$process] ?? []);
        $normalise = static fn (mixed $values): array => array_values(array_unique(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), is_array($values) ? $values : []), static fn (string $value): bool => '' !== $value)));
        $source['allowed_origins'] = $normalise($filters['origins'] ?? []);
        $source['allowed_families'] = $normalise($filters['families'] ?? []);
        return $source;
    }

    /** @return array<string, string> */
    public static function catalogMapping(array $settings, string $method, string $form, string $template): array
    {
        $valid = $form === $template;
        foreach ($settings['form_catalog'] ?? [] as $entry) if (($entry['id'] ?? '') === $form && ($entry['template'] ?? '') === $template) $valid = true;
        if (!$valid || in_array($form, $settings['deleted_forms'] ?? [], true)) return [];
        return 'database' === $method ? ($settings['bindings'][$form]['mapping'] ?? []) : ($settings['form_mappings'][$form] ?? []);
    }

    public static function productMapping(array $settings, string $method, string $form): array
    {
        return self::catalogMapping($settings, $method, $form, 'products');
    }

    public function search(ErpConnection $connection, string $form, string $field, string $term, int $page, ?string $company = null): array
    {
        $source = $this->source($connection, $form, $field);
        if (isset($source['directory'])) {
            $access=$source['directory'];$items=[];
            foreach ($this->gateway->readUsers($connection,$source['method'],$access) as $row) {
                $id=(string) ProcessGateway::readPath($row,$access['mapping']['identifier']??'codUsu');
                $name=(string) ProcessGateway::readPath($row,$access['mapping']['name']??'usuPlt');
                if ($id==='' || ($term!=='' && mb_stripos($id.' '.$name,$term)===false)) continue;
                $items[]=['value'=>$id,'label'=>$name?:'Usuário ERP '.$id,'company'=>''];
            }
            return ['items'=>array_slice($items,(max(1,$page)-1)*20,20),'more'=>count($items)>max(1,$page)*20,'total'=>count($items)];
        }
        if ('database' !== $source['method']) return $this->gateway->lookup($connection, $source, $term, $page);
        $settings = $connection->getSettingsForMethod('database');
        $company ??= (string)($settings['company_code']??'');
        $driver = strtolower($settings['driver'] ?? 'sqlserver');
        $quote = static function (string $name) use ($driver): string {
            ProcessGateway::identifier($name);
            return implode('.', array_map(static fn ($p) => match ($driver) { 'sqlserver', 'sql server', 'mssql' => '['.$p.']', 'mysql', 'mariadb' => '`'.$p.'`', default => '"'.$p.'"' }, explode('.', $name)));
        };
        $table = $quote($source['table']);
        $metadata = $this->schema->columns($settings, $source['table']);
        if ($metadata['error']) throw new \RuntimeException('Não foi possível consultar a origem vinculada. Confira a conexão do ERP e tente novamente.');
        $columns = $metadata['columns'];
        $names = array_combine(array_map('strtolower', $columns), $columns);
        foreach (['value', 'label', 'barcode', 'unit_column', 'price_column', 'company_column', 'origin_column', 'family_column'] as $key) if (!empty($source[$key])) $source[$key] = $names[strtolower($source[$key])] ?? $source[$key];
        foreach (['value', 'label'] as $key) if (empty($source[$key]) || !in_array($source[$key], $columns, true)) throw new \InvalidArgumentException('Vincule código e nome para habilitar a lista pesquisável.');
        $selected = array_values(array_unique(array_filter([$source['value'], $source['label'], $source['barcode'] ?? '', $source['unit_column'] ?? '', $source['price_column'] ?? '', $source['company_column'] ?? '', $source['origin_column'] ?? '', $source['family_column'] ?? ''])));
        foreach ($selected as $column) if (!in_array($column, $columns, true)) throw new \InvalidArgumentException('Revise as colunas da lista: '.$column);
        $where = []; $params = [];
        if ('' !== $term) {
            $searchColumns = array_values(array_filter([$source['value'], $source['label'], $source['barcode'] ?? '']));
            foreach ($searchColumns as $column) {
                $cast = match ($driver) { 'sqlserver', 'sql server', 'mssql' => 'NVARCHAR(4000)', 'mysql', 'mariadb' => 'CHAR', 'oracle' => 'VARCHAR2(4000)', default => 'VARCHAR(4000)' };
                $where[] = 'LOWER(CAST('.$quote($column).' AS '.$cast.")) LIKE ? ESCAPE '!'";
                $params[] = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
            }
        }
        $filter = $where ? '('.implode(' OR ', $where).')' : '1 = 1';
        if ('' !== (string) $company && !empty($source['company_column'])) { $filter .= ' AND '.$quote($source['company_column']).' = ?'; $params[] = $company; }
        foreach ([['allowed_origins', 'origin_column'], ['allowed_families', 'family_column']] as [$filterKey, $columnKey]) {
            $values = array_values(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), (array) ($source[$filterKey] ?? [])), static fn (string $value): bool => '' !== $value));
            if ([] === $values) continue;
            if (empty($source[$columnKey])) throw new \InvalidArgumentException('Vincule a coluna utilizada no filtro de origem ou família.');
            $filter .= ' AND '.$quote($source[$columnKey]).' IN ('.implode(', ', array_fill(0, count($values), '?')).')';
            foreach ($values as $value) $params[] = $value;
        }
        $sql = 'SELECT DISTINCT '.implode(', ', array_map($quote, $selected)).' FROM '.$table.' WHERE '.$filter.' ORDER BY '.implode(', ', array_map($quote, $selected));
        $offset = (max(1, $page) - 1) * 20;
        $sql .= in_array($driver, ['postgres', 'postgresql', 'mysql', 'mariadb'], true) ? ' LIMIT 21 OFFSET '.$offset : ' OFFSET '.$offset.' ROWS FETCH NEXT 21 ROWS ONLY';
        $pdo = $this->schema->open($settings); $statement = $pdo->prepare($sql); $statement->execute($params); $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $counter=$pdo->prepare('SELECT COUNT(*) FROM (SELECT DISTINCT '.implode(', ',array_map($quote,$selected)).' FROM '.$table.' WHERE '.$filter.') kflow_count');
        $counter->execute($params);$total=(int)$counter->fetchColumn();
        $items = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            $code = (string) ($row[$source['value']] ?? '');
            if ('' === $code) continue;
            $items[] = ['value' => $code, 'label' => (string) ($row[$source['label']] ?? ''), 'barcode' => (string) ($row[$source['barcode'] ?? ''] ?? ''), 'company' => (string) ($row[$source['company_column'] ?? ''] ?? ''), 'origin' => (string) ($row[$source['origin_column'] ?? ''] ?? ''), 'family' => (string) ($row[$source['family_column'] ?? ''] ?? '')];
            $last=array_key_last($items);
            $items[$last]['unit']=(string)($row[$source['unit_column']??'']??'');
            $price=$row[$source['price_column']??'']??null;
            $items[$last]['average_price']=is_numeric($price)&&is_finite((float)$price)&&(float)$price>=0?(float)$price:null;
        }
        return ['items' => $items, 'more' => count($rows) > 20, 'total'=>$total];
    }

    /** @return array{origins:list<string>,families:list<string>} */
    public function productFilterOptions(ErpConnection $connection): array
    {
        try {
            $source = $this->source($connection, 'products', 'product');
            if ('database' !== ($source['method'] ?? '') || empty($source['table'])) return ['origins' => [], 'families' => []];
            $settings = $connection->getSettingsForMethod('database');
            $metadata = $this->schema->columns($settings, (string) $source['table']);
            if (!empty($metadata['error'])) return ['origins' => [], 'families' => []];
            $columns = (array) ($metadata['columns'] ?? []);
            $names = array_combine(array_map('strtolower', $columns), $columns);
            $driver = strtolower((string) ($settings['driver'] ?? 'sqlserver'));
            $quote = static function (string $name) use ($driver): string {
                ProcessGateway::identifier($name);
                return implode('.', array_map(static fn (string $part): string => match ($driver) { 'sqlserver', 'sql server', 'mssql' => '['.$part.']', 'mysql', 'mariadb' => '`'.$part.'`', default => '"'.$part.'"' }, explode('.', $name)));
            };
            $pdo = $this->schema->open($settings);
            $options = ['origins' => [], 'families' => []];
            foreach (['origins' => 'origin_column', 'families' => 'family_column'] as $key => $columnKey) {
                $configured = (string) ($source[$columnKey] ?? '');
                $column = $names[strtolower($configured)] ?? null;
                if (!$column) continue;
                $rows = $pdo->query('SELECT DISTINCT '.$quote($column).' AS value FROM '.$quote((string) $source['table']).' WHERE '.$quote($column).' IS NOT NULL ORDER BY '.$quote($column))->fetchAll(\PDO::FETCH_COLUMN);
                $options[$key] = array_values(array_slice(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $rows), static fn (string $value): bool => '' !== $value), 0, 500));
            }
            return $options;
        } catch (\Throwable) {
            return ['origins' => [], 'families' => []];
        }
    }
}
