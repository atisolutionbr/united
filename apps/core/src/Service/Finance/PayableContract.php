<?php

declare(strict_types=1);

namespace App\Service\Finance;

use App\Entity\ErpConnection;
use App\Service\ProcessGateway;
use InvalidArgumentException;

/** Finance owns its binding. No changes to purchasing presets or connection profiles. */
final class PayableContract
{
    public const FIELDS = [
        'company' => 'Empresa', 'branch' => 'Filial', 'reference' => 'Número do título',
        'title_type' => 'Tipo de título', 'supplier' => 'Fornecedor',
        'transaction_code' => 'Transação', 'entered' => 'Entrada', 'issued' => 'Emissão',
        'description' => 'Descrição', 'due' => 'Vencimento', 'amount' => 'Valor',
        'account' => 'Conta financeira', 'cost_center' => 'Centro de custo',
    ];
    public const SERVICE = 'sapiens_Synccom_senior_g5_co_mfi_cpa_titulos?wsdl';
    public const OPERATION = 'GravarTitulosCP_4';

    public static function context(ErpConnection $connection): array
    {
        $method = $connection->getConnectionMethod();
        if (!in_array($method, ['database','api','webservice'], true) || !$connection->isActive()) {
            throw new InvalidArgumentException('Selecione uma conexão ERP ativa.');
        }
        $s = $connection->getSettingsForMethod($method);
        $company = trim((string) ($s['company_code'] ?? ''));
        $branch = trim((string) ($s['branch_code'] ?? ''));
        if ($company === '' || $branch === '' || !($s['active'] ?? true)) {
            throw new InvalidArgumentException('Confira a empresa, a filial e a ativação da conexão no ERP.');
        }
        $senior = $method === 'webservice' && strcasecmp($connection->getErpName(), 'Senior') === 0;
        $host = strtolower((string) parse_url((string) ($s['endpoint'] ?? ''), PHP_URL_HOST));
        $port = (string) (($s['port'] ?? '') ?: parse_url((string) ($s['endpoint'] ?? ''), PHP_URL_PORT));
        $environment = $s['environment'] ?? 'Conexão ativa';
        $destination = [$s['endpoint'] ?? '', $s['host'] ?? '', $port, $s['database'] ?? '', $environment];
        $wsdl = '';
        if ($senior) {
            if (!preg_match('/^[1-9]\d{0,3}$/D', $company) || !preg_match('/^[1-9]\d{0,4}$/D', $branch)) {
                throw new InvalidArgumentException('Códigos Senior de empresa ou filial inválidos.');
            }
            $unit = $connection->getCompany();
            $name = strtoupper(trim($unit->getOrganization()?->getName() ?: ($unit->getHoldingName() ?: $unit->getName())));
            $environmentByHost = ['scnweb01.seniorcloud.com.br' => 'Produção', 'scnweb02.seniorcloud.com.br' => 'Homologação'];
            $expected = preg_match('/^WLM\b/', $name) ? '36801' : (preg_match('/^SUPER\b/', $name) ? '36701' : null);
            if ($expected && (!isset($environmentByHost[$host]) || $expected !== $port)) {
                throw new InvalidArgumentException('O servidor ou a porta da filial não corresponde ao ambiente financeiro da empresa.');
            }
            if (!$host || parse_url($s['endpoint'], PHP_URL_SCHEME) !== 'https' || ($port !== '' && (!ctype_digit($port) || (int) $port > 65535))) {
                throw new InvalidArgumentException('Confira o endereço HTTPS do WebService Senior.');
            }
            // A label left over from a PRD copy must never redirect an HML request.
            $environment = $environmentByHost[$host] ?? $environment;
            $base = 'https://'.$host.($port !== '' ? ':'.$port : '');
            $wsdl = $base.'/g5-senior-services/'.self::SERVICE;
            $destination = [$wsdl, $environment];
        }
        $scope = hash('sha256', json_encode([$connection->getId(), $connection->getCompany()->getId(),
            $connection->getErpName(), $method, $company, $branch, $destination], JSON_THROW_ON_ERROR));

        return compact('scope','method','company','branch','senior','environment','wsdl');
    }

    public static function senior(): array
    {
        return [
            'method' => 'webservice', 'purpose' => 'create', 'create_operation' => self::OPERATION,
            'soap_style' => 'named', 'soap_user_path' => 'user', 'soap_password_path' => 'password',
            'soap_encryption_path' => 'encryption', 'payload_path' => 'parameters', 'date_format' => 'd/m/Y',
            'header_path' => 'titulos', 'header_collection' => true,
            'root_mapping' => ['system' => 'sistemaIntegracao'],
            'mapping' => [
                'company' => 'codEmp', 'branch' => 'codFil', 'reference' => 'numTit',
                'title_type' => 'codTpt', 'supplier' => 'codFor', 'transaction_code' => 'codTns',
                'entered' => 'datEnt', 'issued' => 'datEmi', 'description' => 'obsTcp',
                'due' => 'vctOri', 'amount' => 'vlrOri', 'account' => 'ctaFin', 'cost_center' => 'codCcu',
            ],
            'success_path' => 'result.tipoRetorno', 'success_value' => '0',
        ];
    }

    public static function custom(string $method, array $input): array
    {
        $mapping = [];
        foreach (self::FIELDS as $key => $label) {
            $mapping[$key] = PayableInput::field((array) ($input['mapping'] ?? []), $key, $label, 130);
        }
        $config = ['purpose' => 'create', 'method' => $method, 'mapping' => $mapping];
        if ($method === 'database') {
            return $config + ['table' => ProcessGateway::identifier(PayableInput::field($input, 'target', 'tabela de integração', 120))];
        }
        $target = PayableInput::field($input, 'target', 'rota ou operação', 160);
        if ($method === 'api' && !preg_match('~^/[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*/?$~D', $target)) {
            throw new InvalidArgumentException('Use uma rota relativa de inclusão da API.');
        }
        if ($method === 'webservice') {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $target)) {
                throw new InvalidArgumentException('Operação SOAP inválida.');
            }
            $config['service_id'] = PayableInput::field($input, 'service_id', 'serviço ativo', 160);
            $config['soap_style'] = isset($input['named']) ? 'named' : '';
            foreach (['soap_user_path','soap_password_path','soap_encryption_path'] as $field) {
                $path = trim((string) ($input[$field] ?? ''));
                if ($path !== '') {
                    ProcessGateway::readPath([], $path);
                    $config[$field] = $path;
                }
            }
        }
        $number = PayableInput::field($input, 'number_path', 'campo do número no retorno', 120);
        $success = PayableInput::field($input, 'success_path', 'campo de confirmação', 120);
        ProcessGateway::readPath([], $number);
        ProcessGateway::readPath([], $success);
        return $config + [
            'create_operation' => $target, 'success_path' => $success,
            'success_value' => PayableInput::field($input, 'success_value', 'valor de sucesso', 80),
            'number_path' => $number, 'payload_path' => trim((string) ($input['payload_path'] ?? '')),
            'date_format' => isset($input['br_date']) ? 'd/m/Y' : '',
        ];
    }

    public static function parameters(array $data): array
    {
        $title = [];
        foreach (self::senior()['mapping'] as $key => $destination) {
            if (!is_scalar($data[$key] ?? null) || trim((string) $data[$key]) === '') {
                throw new InvalidArgumentException('Confira o campo '.self::FIELDS[$key].' do lançamento.');
            }
            $value = (string) $data[$key];
            $title[$destination] = match ($key) {
                'issued','entered','due' => implode('/',array_reverse(explode('-', $value))),
                'amount' => str_replace('.', ',', $value),
                default => $value,
            };
        }
        return ['sistemaIntegracao'=>'KFLOW360', 'titulos'=>[$title]];
    }

    /** Never infer success from HTTP 200, a batch status alone, or a different title. */
    public static function receipt(array $response, array $data): array
    {
        $batch = $response['result'] ?? [];
        $rows = $batch['resultado'] ?? [];
        if (!is_array($batch) || !is_array($rows) || !empty($batch['erroExecucao'])) {
            return self::uncertain();
        }
        $rows = array_is_list($rows) ? $rows : [$rows];
        if (count($rows) !== 1 || !is_array($rows[0])) {
            return self::uncertain();
        }
        $row = $rows[0];
        foreach (['company'=>'codEmp','branch'=>'codFil','reference'=>'numTit','supplier'=>'codFor','title_type'=>'codTpt'] as $field => $key) {
            if ((!is_string($row[$key] ?? null) && !is_int($row[$key] ?? null)) || trim((string) $row[$key]) !== (string) $data[$field]) {
                return self::uncertain();
            }
        }
        if (in_array($row['tipRet'] ?? null, [-1,'-1'], true)) {
            $message = trim((string) (($row['msgRet'] ?? '') ?: ($row['resultado'] ?? '')));
            if ($message === '' || preg_match('/duplic|exist|cadastrad|timeout|tempo esgotado|já gravad/iu', $message)) {
                return self::uncertain();
            }
            if (preg_match('/senha|password|token|credencial|usuario|login|ldap/i', $message)) {
                $message = 'Confira a autorização do serviço Senior com a TI.';
            }
            return ['failed', null, mb_substr('Senior recusou o título. '.$message, 0, 500)];
        }
        if (!in_array($batch['tipoRetorno'] ?? null, [0,'0'], true) || !in_array($row['tipRet'] ?? null, [0,'0'], true)) {
            return self::uncertain();
        }
        return ['confirmed', (string) $row['numTit'], 'Título confirmado pelo Senior.'];
    }

    public static function uncertain(): array
    {
        return ['review', null, 'Sem confirmação segura. Confira a chave do título no ERP com o financeiro antes de qualquer outra ação. O reenvio está bloqueado.'];
    }
}
