<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\ErpConnection;
use App\Service\Finance\PayableContract;
use Psr\Cache\CacheItemPoolInterface;

final class SeniorSupply
{
    public const STATES=[1=>'Aberta',2=>'Recebida parcial',3=>'Suspensa',4=>'Liquidada',5=>'Cancelada',8=>'Aberta em consumo',9=>'Em digitação'];
    public function __construct(private WebServiceTransport $transport,private ConnectionSecretCipher $cipher,
        private DatabaseSchemaInspector $sessions,private CacheItemPoolInterface $cache) {}

    public static function wsdl(ErpConnection $c,bool $invoice=false): string
    {
        $ctx=PayableContract::context($c);
        if (!$ctx['senior']) throw new \InvalidArgumentException('A operação requer o WebService Senior da filial selecionada.');
        return str_replace('mfi_cpa_titulos',$invoice?'int_eletronicos_documentos':'mcm_cpr_ordemcompra',$ctx['wsdl']);
    }

    private function call(ErpConnection $c,string $op,array $parameters,bool $entry=false): array
    {
        $s=$c->getSettingsForMethod('webservice');
        $url=self::wsdl($c,$op==='Receber');
        if ($entry) $url=str_replace('mcm_cpr_ordemcompra','mcm_cpr_notafiscalentrada',$url);
        $user=trim($s['username']??'');
        $pwd=$this->cipher->decrypt($s['password_encrypted']??'');
        if (!$pwd || !$user) throw new \InvalidArgumentException('Confira o usuário do WebService da filial.');
        $this->sessions->releaseSession();
        $client=$this->transport->soapClient($url,[
            'exceptions'=>true,'connection_timeout'=>6,'cache_wsdl'=>WSDL_CACHE_BOTH,
            'login'=>$user,'password'=>$pwd,
            'stream_context'=>stream_context_create(['http'=>['timeout'=>18,'follow_location'=>0]])],$s);
        $client->__setLocation(explode('?',$url)[0]);
        $res=$client->__soapCall($op,[new \SoapParam($user,'user'),new \SoapParam($pwd,'password'),
            new \SoapParam((int)($s['encryption']??0),'encryption'),new \SoapParam($parameters,'parameters')]);
        $body=ProcessGateway::normalizeSoapResponse(json_decode(json_encode($res,JSON_THROW_ON_ERROR),true,128,JSON_THROW_ON_ERROR))['result'];
        $reason=self::refusal($body);
        if ($reason!==null) throw new \InvalidArgumentException($reason);
        return $body;
    }

    public static function refusal(array $body): ?string
    {
        $error=trim((string)($body['erroExecucao']??''));
        $details=$body['erros']??[];
        if (!$error && !$details && (int)($body['tipoRetorno']??0)>=0) return null;
        $message=$error.' '.json_encode($details,JSON_UNESCAPED_UNICODE).' '.($body['mensagemRetorno']??'');
        if (preg_match('/tipo de informaç[ãa]o\D{0,18}(\d{1,6}).{0,24}inativ/iu',$message,$m)) {
            return 'Senior · integração do tipo '.$m[1].' inativa. Solicite a conferência de KFLOW360 em F000SXT para esta empresa e filial.';
        }
        if (preg_match('/LDAP|credenciais inv|falha.*log[oai]n/iu',$message)) {
            return 'Senior · autenticação recusada. O administrador deve conferir o acesso da conta de integração neste ambiente antes de tentar de novo.';
        }
        return 'O Senior recusou a consulta. Confira a permissão da operação para o sistema integrado desta filial.';
    }

    public static function rows(array $data): array {return array_is_list($data)?$data:[$data];}

    public function orders(ErpConnection $c,array $filters,int $page,bool $refresh): array
    {
        $ctx=PayableContract::context($c);
        [$a,$b]=ProcessGateway::seniorPageBounds($page,20);
        $p=['codEmp'=>$ctx['company'],'codFil'=>$ctx['branch'],'identificadorSistema'=>'KFLOW360','indicePagina'=>$a,'limitePagina'=>$b];
        foreach (['numOcp','codFor','sitOcp'] as $field) if (($value=trim($filters[$field]??''))!=='') {
            if(!ctype_digit($value) || (int)$value<=0) throw new \InvalidArgumentException('Use o código numérico do ERP.');
            $p[$field]=[[$field=>$value]];
        }
        foreach (['datEmiIni','datEmiFim'] as $field) if (!empty($filters[$field])) {
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$filters[$field]);
            if (!$date || $date->format('Y-m-d')!==$filters[$field]) throw new \InvalidArgumentException('Período inválido.');
            $p[$field]=$date->format('d/m/Y');
        }
        $key=$this->cache->getItem('oc.'.hash('sha256',json_encode([$ctx['scope'],$p,$c->getUpdatedAt()?->getTimestamp()])));
        if (!$refresh && $key->isHit()) return $key->get();
        $failure=$this->cache->getItem('oc.fail.'.hash('sha256',$ctx['scope'].'|'.$c->getUpdatedAt()?->getTimestamp()));
        if (!$refresh && $failure->isHit()) throw new \InvalidArgumentException($failure->get());
        try {
            $body=$this->call($c,'ConsultarGeral',$p);
            $this->cache->deleteItem($failure->getKey());
        } catch (\InvalidArgumentException $e) {
            if (str_starts_with($e->getMessage(),'Senior ·')) $this->cache->save($failure->set($e->getMessage())->expiresAfter(60));
            throw $e;
        }
        $rows=[];
        foreach (self::rows($body['ordemCompra']??[]) as $row) {
            if ((int)($row['codEmp']??0)!==(int)$p['codEmp'] || (int)($row['codFil']??0)!==(int)$p['codFil'] || empty($row['numOcp'])) continue;
            $items=array_merge(self::rows($row['produto']??[]),self::rows($row['servico']??[]));
            $row['lines']=$items;
            $rows[]=$row;
        }
        if (!$rows && !empty($body['mensagemRetorno']) && !preg_match('/nenhum|sem registro|não (foram )?encontrad/iu',$body['mensagemRetorno'])) throw new \RuntimeException('Consulta sem confirmação.');
        $this->cache->save($key->set($rows)->expiresAfter(90));
        return $rows;
    }

    public function invoice(ErpConnection $c,array $data): ?array
    {
        $ctx=PayableContract::context($c);
        $params=['codEmp'=>$ctx['company'],'codFil'=>$ctx['branch'],'identificadorSistema'=>'KFLOW360',
            'numNfc'=>[['numNfc'=>$data['number']]],'codFor'=>[['cnpjFor'=>$data['tax_id']]],'indicePagina'=>1,'limitePagina'=>20];
        $body=$this->call($c,'ConsultarGeral',$params,true);
        return self::matchInvoice($body,$params,$data['key']);
    }

    public static function matchInvoice(array $body,array $params,string $key): ?array
    {
        $states=[1=>'Digitada',2=>'Fechada',3=>'Cancelada',4=>'Documento de saída emitido',5=>'Aguardando fechamento',6=>'Aguardando WMS',7=>'Digitada em integração',8=>'Agrupada'];
        foreach (self::rows($body['notaFiscal']??[]) as $row) {
            if (($row['chvNel']??'')!==$key || (int)($row['codEmp']??0)!==(int)$params['codEmp'] ||
                (int)($row['codFil']??0)!==(int)$params['codFil'] || (int)($row['numNfc']??0)!==(int)$params['numNfc'][0]['numNfc']) continue;
            $status=(int)($row['sitNfc']??0);
            return ['number'=>(string)$row['numNfc'],'status'=>$status,'label'=>$states[$status]??'Situação a conferir','at'=>gmdate('c')];
        }
        return null;
    }

    public function receive(ErpConnection $c,string $xml): bool
    {
        $response=$this->call($c,'Receber',['itensAProcessar'=>[['seqItn'=>1,'xmlItn'=>$xml]]]);
        $records=self::rows($response['retornos']??[]);
        return count($records)===1 && (int)($records[0]['seqItn']??0)===1 && trim($records[0]['retorno']??'')==='OK';
    }

    public static function orderNumber(array $response,array $payload): string
    {
        $body=$response['result']??$response;
        $rows=self::rows($body['dadosRetorno']??[]);
        $row=$rows[0]??[];
        if (count($rows)!==1 || (string)($body['tipoRetorno']??'')!=='0' || !empty($body['erroExecucao']) ||
            (int)($row['codEmp']??0)!==(int)$payload['company_code'] || (int)($row['codFil']??0)!==(int)$payload['branch_code'] ||
            (int)($row['numOcp']??0)<=0 || (int)($row['tipRet']??0)===2 ||
            (!empty($row['ideExt']) && (string)$row['ideExt']!==(string)$payload['external_identifier']))
            throw new \RuntimeException('Ordem sem número confirmado. Consulte o Senior antes de prosseguir.');
        return (string)(int)$row['numOcp'];
    }
}
