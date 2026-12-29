<?php
declare(strict_types=1);
namespace App\Service;
use App\Entity\ErpConnection;
use App\Service\Finance\PayableContract;

final class EdocsDownload
{
    public function __construct(private WebServiceTransport $transport,private ConnectionSecretCipher $cipher,private DatabaseSchemaInspector $sessions) {}

    public static function arguments(string $op,string $key,string $cnpj): array
    {
        if (!preg_match('/^\d{44}$/D',$key) || !preg_match('/^\d{14}$/D',$cnpj)) throw new \InvalidArgumentException('Confira chave e CNPJ da filial.');
        return match($op) {
            'BaixarXmlv2'=>['cnpjCpfFilial'=>(int)$cnpj,'tipoDocumento'=>1,'tipoProcessamento'=>2,'chave'=>$key,'gerarManifestacao'=>false,'marcarRetorno'=>false],
            'BaixarXmlManifestacao'=>['cnpjCpfFilial'=>(int)$cnpj,'chave'=>$key,'tipoDocumento'=>1,'marcarRetorno'=>false],
            'BaixarPdf'=>['tipoDocumento'=>1,'chave'=>$key,'tipoProcessamento'=>2,'adicionais'=>[]],
            default=>throw new \InvalidArgumentException('Operação de download desconhecida.')
        };
    }

    public static function endpoint(string $value,string $environment): string
    {
        $url=preg_replace('/\?wsdl$/i','',trim($value));
        $host=strtolower((string)parse_url($url,PHP_URL_HOST));
        if (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https'
            || parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_QUERY)!==null
            || parse_url($url,PHP_URL_FRAGMENT)!==null || !preg_match('~/Download$~iD',$url)
            || ($environment==='HML' && $host==='scnweb01.seniorcloud.com.br')
            || ($environment==='PRD' && $host==='scnweb02.seniorcloud.com.br')) {
            throw new \InvalidArgumentException('Confira a URL HTTPS do Download do eDocs para este ambiente.');
        }
        return $url;
    }

    public function fetch(ErpConnection $c,string $key,string $op): string
    {
        $s=$c->getSettingsForMethod('webservice');
        $ctx=PayableContract::context($c);
        if (!$ctx['senior']) throw new \InvalidArgumentException('Selecione uma conexão Senior.');
        $root=explode('/g5-senior-services/',$ctx['wsdl'])[0];
        $url=$root.'/SDE/Download';
        foreach ($s['webservices']??[] as $service) {
            if (!($service['active']??true)) continue;
            $candidate=explode('?',trim($service['endpoint']??''))[0];
            if (str_starts_with($candidate,$root.'/') && preg_match('~/[^/]*Download$~iD',$candidate)) {
                $url=$candidate;break;
            }
        }
        if (!str_starts_with($url,'https://')) throw new \InvalidArgumentException('O Download exige HTTPS.');
        // Only deployment-owned secrets may override the ERP origin. Never forward ERP credentials or DNS pins.
        $env=match($ctx['environment']){'Homologação'=>'HML','Produção'=>'PRD',default=>''};
        $prefix='KFLOW_EDOCS_'.$env.'_'.$c->getId().'_';
        $secret=static fn(string $key): string=>(string)($_ENV[$prefix.$key]??$_SERVER[$prefix.$key]??getenv($prefix.$key));
        $dedicated=$env!=='' && $secret('URL')!=='';
        if ($dedicated) {
            $url=self::endpoint($secret('URL'),$env);
            if ($secret('USER')==='' || $secret('PASSWORD')==='') throw new \InvalidArgumentException('Configure a conta própria do Download do eDocs nesta filial.');
        }
        $args=self::arguments($op,$key,preg_replace('/\D/','',(string)$c->getCompany()->getDocument()));
        $this->sessions->releaseSession();
        try {
            $client=$this->transport->soapClient($url.'?wsdl',['exceptions'=>true,'connection_timeout'=>6,
                'cache_wsdl'=>WSDL_CACHE_NONE,'stream_context'=>stream_context_create(['http'=>['timeout'=>15,'follow_location'=>0]])],$dedicated?[]:$s);
            $client->__setLocation($url);
            if (!preg_match('/\b'.preg_quote($op,'/').'\(/',implode("\n",$client->__getFunctions()))) throw new \RuntimeException();
        } catch (\Throwable $e) {
            if (preg_match('/HTTP (\d{3})/i',$e->getMessage(),$m)) throw new \InvalidArgumentException('Download eDocs: HTTP '.$m[1].' ao abrir o WSDL. Confira a publicação do serviço ou anexe o arquivo original.');
            if (preg_match('/resolve host|getaddrinfo/i',$e->getMessage())) throw new \InvalidArgumentException('O servidor do eDocs não foi localizado no DNS. Confira o endereço desta filial.');
            throw new \InvalidArgumentException('O WSDL Download da filial não publicou '.$op.' ou não respondeu. Use o XML ou o PDF manual enquanto o administrador confere a URL.');
        }
        try {
            $user=$dedicated?$secret('USER'):($s['username']??'');$pwd=$dedicated?$secret('PASSWORD'):$this->cipher->decrypt($s['password_encrypted']??'');
            if (!$user || !$pwd) throw new \RuntimeException();
            $response=$client->__soapCall($op,[['usuario'=>$user,'senha'=>$pwd]+$args]);
            $result=$response->{$op.'Result'}??null;
            $files=$op==='BaixarPdf'?[$result->Pdf??'']:(array)($result->Xmls->string??[]);
            foreach ($files as $encoded) {
                if (!is_string($encoded)) continue;
                $body=(str_starts_with($encoded,'%PDF-') || str_starts_with(ltrim($encoded),'<'))?$encoded:base64_decode($encoded,true);
                if (!$body) continue;
                if ($op==='BaixarPdf' && str_starts_with($body,'%PDF-')) return $body;
                if ($op!=='BaixarPdf') {
                    try {$nf=InboundInvoice::parse($body,(string)$c->getCompany()->getDocument(),$ctx['environment']);}
                    catch (\InvalidArgumentException) {continue;}
                    if ($nf['key']===$key) return $body;
                }
            }
        } catch (\Throwable) {throw new \InvalidArgumentException('O eDocs não concluiu o download. Confira a autorização da conta de integração.');}
        throw new \InvalidArgumentException('O eDocs não retornou um arquivo válido para esta chave e filial.');
    }
}
