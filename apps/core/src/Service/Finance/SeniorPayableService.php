<?php

declare(strict_types=1);

namespace App\Service\Finance;

use App\Entity\ErpConnection;
use App\Service\{ConnectionSecretCipher, DatabaseSchemaInspector, ProcessGateway, WebServiceTransport};
use Psr\Log\LoggerInterface;

/** Obtain and verify the contract before claiming the document. Only the returned action sends a title. */
final class SeniorPayableService
{
    public function __construct(
        private WebServiceTransport $transport,
        private ConnectionSecretCipher $cipher,
        private DatabaseSchemaInspector $sessions,
        private LoggerInterface $logger,
    ) {}

    public function check(ErpConnection $connection): void
    {
        $this->open($connection);
    }

    private function open(ErpConnection $connection, ?string $password = null, ?string $directory = null): \SoapClient
    {
        $ctx = PayableContract::context($connection);
        if (!$ctx['senior']) {
            throw new \InvalidArgumentException('Selecione uma conexão WebService Senior.');
        }
        $this->sessions->releaseSession();
        $settings = $connection->getSettingsForMethod('webservice');
        $timeout = max(1, min(45, (int) ($settings['timeout_seconds'] ?? 30)));
        $wsdl = $ctx['wsdl'];
        $operation=PayableContract::OPERATION;
        if ($directory!==null) {
            $suffix=match ($directory) {
                'type'=>'prj_tipostitulo',
                'center'=>'ger_cad_centrocusto',
                default=>throw new \InvalidArgumentException('Lista financeira inválida.'),
            };
            $wsdl=str_replace('mfi_cpa_titulos',$suffix,$wsdl);
            $operation='ConsultarGeral';
        }
        $endpoint = explode('?', $wsdl, 2)[0];
        $target = parse_url($wsdl, PHP_URL_HOST).':'.(parse_url($wsdl, PHP_URL_PORT) ?: 443);
        try {
            $auth = $password === null ? [] : ['login' => $settings['username'], 'password' => $password];
            $client = $this->transport->soapClient($wsdl, $auth + [
                'exceptions'=>true, 'connection_timeout'=>min(15, $timeout),
                'cache_wsdl'=>$password === null ? WSDL_CACHE_NONE : WSDL_CACHE_BOTH,
                'stream_context'=>stream_context_create(['http'=>['timeout'=>$timeout, 'follow_location'=>0]]),
            ], $settings);
            // Pin the SOAP location to this branch even if the WSDL advertises another environment.
            $client->__setLocation($endpoint);
            $functions = $client->__getFunctions() ?: [];
        } catch (\Throwable $e) {
            $this->logger->warning('Contrato financeiro Senior indisponível', [
                'connection'=>$connection->getId(), 'target'=>$target, 'exception_class'=>$e::class,
            ]);
            throw new \InvalidArgumentException("Não foi possível abrir o WSDL financeiro em $target. Nenhum título foi enviado. Confira a conexão e tente novamente.");
        }
        foreach ($functions as $function) {
            if (str_contains($function, ' '.$operation.'(')) {
                return $client;
            }
        }
        throw new \InvalidArgumentException("O WSDL em $target não oferece ".$operation.'. Nenhum título foi enviado.');
    }

    public function directory(ErpConnection $c, string $kind, int $page): array
    {
        $s=$c->getSettingsForMethod('webservice');
        $password=$this->cipher->decrypt($s['password_encrypted']??'');
        $user=trim((string)($s['username']??''));
        if ($user==='' || !$password) throw new \InvalidArgumentException('Confira as credenciais da filial.');
        $client=$this->open($c,$password,$kind);
        [$first,$last]=ProcessGateway::seniorPageBounds($page,100);
        $params=['codEmp'=>$s['company_code'],'codFil'=>$s['branch_code'],
            'identificadorSistema'=>'KFLOW360',
            'indicePagina'=>$first,'limitePagina'=>$last];
        if ($kind==='type') $params['sitTpt']='A';
        $response=$client->__soapCall('ConsultarGeral',[
            new \SoapParam($user,'user'),new \SoapParam($password,'password'),
            new \SoapParam((int)($s['encryption']??0),'encryption'),new \SoapParam($params,'parameters'),
        ]);
        $body=ProcessGateway::normalizeSoapResponse(json_decode(json_encode($response,JSON_THROW_ON_ERROR),true,32,JSON_THROW_ON_ERROR));
        $result=$body['result']??$body;
        if (!empty($result['erroExecucao']) || !in_array((string)($result['tipoRetorno']??''),['0','1'],true) || !empty($result['erros'])) {
            if (ProcessGateway::seniorEmptyPage($body)) return [];
            throw new \InvalidArgumentException('O Senior recusou a consulta. Confira a permissão de ConsultarGeral nesta filial.');
        }
        $rows=$result[$kind==='type'?'tipoTitulo':'centrosCusto']??[];
        return $rows && !array_is_list($rows) ? [$rows] : $rows;
    }

    public function prepare(ErpConnection $connection, array $data): \Closure
    {
        $settings = $connection->getSettingsForMethod('webservice');
        $user = trim((string) ($settings['username'] ?? ''));
        try {
            $password = $this->cipher->decrypt($settings['password_encrypted'] ?? '');
        } catch (\Throwable) {
            $password = '';
        }
        if ($user === '' || $password === '') {
            throw new \InvalidArgumentException('Confira as credenciais do WebService Senior. Nenhum título foi enviado.');
        }
        $parameters = PayableContract::parameters($data);
        $client = $this->open($connection, $password);
        $args = [
            new \SoapParam($user, 'user'),
            new \SoapParam($password, 'password'),
            new \SoapParam((string) ($settings['encryption'] ?? '0'), 'encryption'),
            new \SoapParam($parameters, 'parameters'),
        ];
        return static function () use ($client, $args, $data): array {
            $result = $client->__soapCall(PayableContract::OPERATION, $args);
            $response = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
            return PayableContract::receipt(ProcessGateway::normalizeSoapResponse($response), $data);
        };
    }
}
