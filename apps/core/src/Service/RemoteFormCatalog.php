<?php
namespace App\Service;

use App\Entity\ErpConnection;

/** Reads the selected remote profile only; never falls back to SQL. */
final class RemoteFormCatalog
{
    public function __construct(private readonly ProcessGateway $gateway, private readonly SeniorPartyDirectory $seniorDirectory, private readonly ?ConcurrentCatalogRead $concurrentRead = null, private readonly ?SeniorServiceDirectory $services = null) {}

    public static function binding(ErpConnection $connection, string $type): array
    {
        $settings = $connection->getSettingsForMethod($connection->getConnectionMethod() ?? '');
        $form = $settings['primary_forms'][$type] ?? $type;
        if (in_array($form, $settings['deleted_forms'] ?? [], true)) return [];
        if (empty(array_filter($settings['form_mappings'][$form] ?? []))) {
            $matches = [];
            foreach ($settings['form_catalog'] ?? [] as $entry) {
                if (($entry['template'] ?? '') === $type && !in_array($entry['id'], $settings['deleted_forms'] ?? [], true) && array_filter($settings['form_mappings'][$entry['id']] ?? [])) $matches[] = $entry['id'];
            }
            if (count($matches) === 1) $form = $matches[0];
        }
        return ['form' => $form, 'mapping' => $settings['form_mappings'][$form] ?? [], 'query' => $settings['form_queries'][$form] ?? []];
    }

    public function list(ErpConnection $connection, string $type, int $page, int $perPage = 10, string $term = ''): array
    {
        $perPage = max(1, min(100, $perPage));
        $method = $connection->getConnectionMethod();
        $label = $method === 'api' ? 'API' : 'WebService';
        $key = match ($type) { 'products' => 'products', 'services'=>'services', 'customers' => 'customers', default => 'parties' };
        $result = ['configured' => false, $key => [], 'error' => null, 'sourceTable' => $label, 'recordCount' => 0, 'page' => max(1, $page), 'perPage' => $perPage, 'pageCount' => 1, 'missingAddressCount' => 0, 'staleCount' => 0, 'ncmUpdateAvailable' => false];
        try {
            if (!in_array($method, ['api', 'webservice'], true)) throw new \InvalidArgumentException('Selecione o método de conexão do ERP.');
            $binding = self::binding($connection, $type);
            $query = $binding['query'] ?? [];
            $mapping=$binding['mapping']??[];
            $result['qualityFields']=['duplicates'=>!empty($mapping['product_name']),'fiscalPending'=>!empty($mapping['ncm']),'missingAddress'=>!empty($mapping['address']),'stale'=>!empty($mapping['updated_at'])];
            if (empty(array_filter($binding['mapping'] ?? []))) throw new \InvalidArgumentException('Vincule os campos deste formulário no perfil '.$label.'.');
            $offsetMode = ($query['pagination'] ?? '') === 'senior_offset';
            $result['totalKnown'] = !$offsetMode;
            if (empty($query['operation']) || empty($query['items_path']) || (!$offsetMode && empty($query['total_path']))) throw new \InvalidArgumentException('Configure a operação, coleção e paginação do formulário.');
            $result['configured'] = true;
            $settings = $connection->getSettingsForMethod($method);
            $query = CatalogSelection::query($connection,CatalogCompanyScope::remote($connection, $query, $type),$type);
            if ($offsetMode && (empty($settings['username']) || empty($settings['password_encrypted']))) throw new \InvalidArgumentException('O formulário está vinculado. Cadastre o usuário e a senha do WebService Senior na conexão desta filial para consultar os registros.');
            $target = clone $connection;
            if ($method === 'webservice') {
                $id = $settings['form_services'][$binding['form']] ?? '';
                $service = null;
                foreach ($settings['webservices'] ?? [] as $entry) if (($entry['id'] ?? '') === $id && ($entry['active'] ?? true)) $service = $entry;
                if (!$service) throw new \InvalidArgumentException('Selecione um WebService ativo para este formulário.');
                $endpoint = trim($service['endpoint'] ?? '');
                if (!preg_match('#^https?://#i', $endpoint)) $endpoint = 'http://'.$endpoint;
                if (!empty($service['port']) && !parse_url($endpoint, PHP_URL_PORT)) $endpoint = preg_replace('#^(https?://[^/]+)#', '$1:'.$service['port'], $endpoint);
                $settings['endpoint'] = $endpoint;
                $target->setSettingsForMethod($method, $settings);
            }
            if (($query['adapter'] ?? '') === 'senior_service_directory') {
                if (!$this->services) throw new \InvalidArgumentException('Leitor de serviços indisponível.');
                $query['columns']=array_values(array_filter($mapping));
                $response = $this->services->catalog($connection,$query,$page,$perPage);
                $result['page'] = $response['page'];
            } elseif (($query['adapter'] ?? '') === 'senior_party_directory') {
                $response = $this->seniorDirectory->read($connection, $type, $query, $page, $perPage, $term);
                $result['page'] = $response['page'];
            } else {
            $load = fn () => $this->gateway->readForm($target, $query + ['method' => $method], $page, $perPage);
            $response = $method === 'webservice' && $this->concurrentRead
                ? $this->concurrentRead->read(json_encode([$connection->getId(), $settings, $query, $page, $perPage], JSON_THROW_ON_ERROR), $load)
                : $load();
            }
            $rows = ProcessGateway::readPath($response, $query['items_path']);
            if ($offsetMode) {
                $body = $response['result'] ?? $response;
                if (str_contains(mb_strtolower((string) ($body['erroExecucao'] ?? '')), 'não está parametrizado')) throw new \InvalidArgumentException('O vínculo está salvo, mas o Senior ainda não liberou esta consulta. Solicite ao responsável pelo ERP a liberação da operação '.$query['operation'].' na tela F000CWS, para a empresa '.($settings['company_code']??'não informada').' e filial '.($settings['branch_code']??'não informada').' selecionadas e o sistema integrado desta conexão. Depois clique em Atualizar dados.');
                if (!ProcessGateway::seniorEmptyPage($body) && ((string) ($body['tipoRetorno'] ?? '') !== '0' || !empty($body['erroExecucao']))) throw new \InvalidArgumentException(SeniorReadError::message($body));
                $rows = ProcessGateway::readPath($response, $query['items_path']) ?? ProcessGateway::readPath($body, $query['items_path']) ?? [];
                if (is_array($rows) && !array_is_list($rows)) $rows = [$rows];
                $total = (max(1, $page) - 1) * $perPage + count($rows);
            } else {
                $total = ProcessGateway::readPath($response, $query['total_path']);
            }
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > $perPage || !is_numeric($total) || $total < 0) throw new \InvalidArgumentException('O retorno '.$label.' deve conter a coleção paginada (no tamanho configurado) e o total nos caminhos vinculados.');
            $aliases = match ($type) {
                'services' => ['company'=>'CodEmp','service_code'=>'CodSer','service_name'=>'DesSer','unit'=>'UniMed'],
                'products' => ['company'=>'CodEmp','product_code'=>'CodPro','product_name'=>'DesPro','unit'=>'UniMed','ncm'=>'Ncm','origin_code'=>'CodOri','family'=>'CodFam','cst_pis'=>'CstPis','cst_cofins'=>'CstCofins','cst_icms'=>'CstIcms'],
                'customers' => ['company'=>'CodEmp','customer_code'=>'CodCli','name'=>'NomCli','document'=>'CgcCpf','state_registration'=>'InsEst','email'=>'EmlCli'],
                default => ['company'=>'CodEmp','supplier_code'=>'Code','carrier_code'=>'Code','name'=>'Name','document'=>'Document','state_registration'=>'StateRegistration','email'=>'Email','phone'=>'Phone'],
            };
            $defaults = match ($type) { 'products' => ['CplPro','DesNFv','TipPro'], 'customers' => ['EndCli','CidCli','SigUfs','DatAlt'], default => ['Address','City','State','UpdatedAt'] };
            if ($type === 'customers') $aliases += ['address'=>'EndCli','city'=>'CidCli','state'=>'SigUfs','updated_at'=>'DatAlt'];
            if ($type === 'suppliers') $aliases += ['address'=>'Address','city'=>'City','state'=>'State','updated_at'=>'UpdatedAt'];
            if ($type === 'carriers') $aliases += ['address'=>'Address','city'=>'City','state'=>'State','updated_at'=>'UpdatedAt'];
            $aliases['status']='Status';
            foreach ($rows as $row) {
                if (!is_array($row)) throw new \InvalidArgumentException('Registro inválido na coleção '.$label.'.');
                CatalogCompanyScope::assertRow($row,(string)($mapping['company']??''),(string)($settings['company_code']??''));
                $record = array_fill_keys([...array_values($aliases), ...$defaults], '');
                $statusPath=$mapping['status']??($connection->getErpName()==='Senior'?(in_array($query['adapter']??'',['senior_party_directory','senior_service_directory'],true)?strtoupper(CatalogSelection::field($type)):CatalogSelection::field($type)):'');
                $record['Status']=$statusPath!==''?(ProcessGateway::readPath($row,$statusPath)??''):'';
                foreach ($binding['mapping'] as $field => $path) {
                    if (!$path) continue;
                    $value = ProcessGateway::readPath($row, $path);
                    if (!is_scalar($value) && $value !== null) throw new \InvalidArgumentException('O campo vinculado '.$field.' deve retornar um valor simples.');
                    $record[$aliases[$field] ?? 'X_'.$field] = $value ?? '';
                }
                $result[$key][] = $record;
            }
            $result['recordCount'] = (int) $total;
            $result['pageCount'] = max(1, (int) ceil($total / $perPage));
            if ($offsetMode && count($rows) === $perPage) $result['pageCount'] = $page + 1;
        } catch (\InvalidArgumentException $e) {
            $result[$key] = []; $result['error'] = $e->getMessage();
        } catch (\Throwable $e) {
            $result[$key] = []; $result['error'] = 'Não foi possível consultar o '.$label.'. Verifique endereço, autenticação, operação e retorno vinculados. Os vínculos foram preservados.';
        }
        return $result;
    }
}
