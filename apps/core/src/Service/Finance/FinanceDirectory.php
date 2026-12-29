<?php

declare(strict_types=1);

namespace App\Service\Finance;

use App\Entity\{ErpConnection,User};
use App\Service\{DatabaseSchemaInspector,LookupCatalog,ProcessGateway,RemoteFormCatalog,SeniorDatabaseRead,SeniorPartyDirectory};
use InvalidArgumentException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Only a choice read for this user, connection, environment and field can be posted. */
final class FinanceDirectory
{
    public function __construct(
        private SeniorPayableService $senior,
        private ProcessGateway $gateway,
        private SeniorPartyDirectory $parties,
        private \App\Service\PurchaseOrderFeed $orders,
        private RemoteFormCatalog $remote,
        private LookupCatalog $lookups,
        private DatabaseSchemaInspector $schema,
        private CacheItemPoolInterface $cache,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {}

    public function choice(string $scope, int $uid, string $kind, string $code, string $name): string
    {
        $data=base64_encode(json_encode([$code,$name,time()+7200],JSON_THROW_ON_ERROR));
        return $data.'.'.hash_hmac('sha256',"finance|$scope|$uid|$kind|$data",$this->secret);
    }

    public function resolve(array $ctx, User $user, string $kind, mixed $choice): array
    {
        $invalid=new InvalidArgumentException('Selecione um resultado da lista do ERP para esta filial. A seleção vale por duas horas.');
        if (!is_string($choice) || strlen($choice)>3000) throw $invalid;
        [$data,$mac]=array_pad(explode('.',$choice,2),2,'');
        $expected=hash_hmac('sha256',"finance|".$ctx['scope'].'|'.$user->getId()."|$kind|$data",$this->secret);
        if (!hash_equals($expected,$mac)) throw $invalid;
        [$code,$name,$expires]=json_decode(base64_decode($data,true),true,4,JSON_THROW_ON_ERROR);
        if ($expires < time()) throw $invalid;
        $length=$ctx['senior'] ? ($kind==='type'?3:9) : ($kind==='type'?30:40);
        return [PayableInput::code(['value'=>$code],'value','registro selecionado',$length,$ctx['senior'] && $kind==='supplier'),$name];
    }

    /** Senior uses a global type table. Check the selected company and branch before returning any type. */
    private function seniorList(ErpConnection $c,array $ctx,string $kind,string $service): array
    {
        $keys=[['response'=>'CODEMP','value'=>$ctx['company'],'type'=>'number'],
            ['response'=>'CODFIL','value'=>$ctx['branch'],'type'=>'number']];
        $params=SeniorDatabaseRead::parameters('E070FIL',$keys);
        $branch='EXISTS (SELECT 1 FROM E070FIL F WHERE F.CODEMP=:p0 AND F.CODFIL=:p1)';
        $params['parameters']['pmSQL']=$kind==='type'
            ? "SELECT CODTPT,DESTPT FROM E002TPT WHERE SITTPT='A' AND APLTPT IN ('P','A') AND ".$branch.' ORDER BY CODTPT'
            : "SELECT CODEMP,CODCCU,DESCCU FROM E044CCU WHERE CODEMP=:p0 AND ANASIN='A' AND ".$branch.' ORDER BY CODCCU';
        $rows=SeniorDatabaseRead::rows($this->gateway->queryRead($c,[
            'method'=>'webservice','operation'=>'GetDBInfo','list_service_id'=>$service,'soap_style'=>'named',
            'soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption',
        ],$params));
        $records=[];
        foreach ($rows as $row) {
            if ($kind==='center' && (string)($row['CODEMP']??'')!==$ctx['company']) continue;
            $records[]=$kind==='type' ? [$row['CODTPT'],$row['DESTPT']] : [$row['CODCCU'],$row['DESCCU']];
        }
        return $records;
    }

    public function search(ErpConnection $c, User $user, string $kind, string $term, int $page): array
    {
        $ctx=PayableContract::context($c);
        $this->schema->releaseSession();
        $term=mb_substr(trim($term),0,80);
        $page=max(1,min($page,100000));
        $s=$c->getSettingsForMethod($ctx['method']);
        $binding=RemoteFormCatalog::binding($c,'suppliers');
        $query=$binding['query']??[];
        $soapList=$ctx['senior'] && $kind!=='supplier';
        $service=$query['service_id']??$s['form_services'][$binding['form']??'suppliers']??'';
        $directory=$ctx['senior'] && ($query['adapter']??'')==='senior_party_directory';
        $localPage=$soapList && $directory;
        $filter=$soapList?'':$term;
        $key='finance.list.doc4.'.hash('sha256',json_encode([$ctx['scope'],$s,$kind,$filter,$localPage?0:$page],JSON_THROW_ON_ERROR));
        $cached=$this->cache->getItem($key);
        if ($cached->isHit()) {
            [$records,$more]=$cached->get();
        } else {
            $records=[];
            if ($localPage) {
                $records=$this->seniorList($c,$ctx,$kind,$service);
                $more=false;
            } elseif ($soapList) {
                $rows=$this->senior->directory($c,$kind,$page);
                $more=count($rows)>=100;
                foreach ($rows as $r) {
                    if (isset($r['codEmp']) && (int)$r['codEmp']!==(int)$ctx['company']) continue;
                    if ($kind==='type' && (($r['sitTpt']??'')!=='A' || !in_array($r['aplTpt']??'',['A','P'],true))) continue;
                    if ($kind==='center' && ($r['anaSin']??'')!=='A') continue;
                    $records[]=$kind==='type' ? [$r['codTpt']??'',$r['desTpt']??''] : [$r['codCcu']??'',$r['desCcu']??''];
                }
            } elseif ($ctx['senior'] && ($query['adapter']??'')==='senior_party_directory') {
                if (empty($binding['mapping']['supplier_code']) || empty($binding['mapping']['name'])) {
                    throw new InvalidArgumentException('Confira o vínculo de fornecedores desta empresa.');
                }
                $query['service_id']=$service;
                if (!$service || !array_filter($s['webservices']??[],fn($w)=>($w['id']??null)===$service && ($w['active']??true))) {
                    throw new InvalidArgumentException('Confira o serviço de fornecedores da filial.');
                }
                $query['catalog_status']='active';
                $result=null;
                if ($term!=='' && mb_strlen($term)>=2) {
                    try {
                        $matches=$this->orders->suggest($c,$term,$page,null);
                        $result=['total'=>$matches['total'],'rows'=>array_map(static fn($row)=>[
                            'CODFOR'=>$row['value'],'NOMFOR'=>$row['label'],'CGCCPF'=>$row['document']
                        ],$matches['items'])];
                    } catch (\Throwable) { /* Keep the original directory as fallback. */ }
                }
                $result??=$this->parties->read($c,'suppliers',$query,$page,20,$term);
                $more=$page*20<$result['total'];
                foreach ($result['rows'] as $row) $records[]=[$row['CODFOR']??'',$row['NOMFOR']??'',$row['CGCCPF']??''];
            } elseif ($kind==='supplier' && $ctx['method']!=='database' && !empty($binding['mapping']['supplier_code'])) {
                $result=$this->remote->list($c,'suppliers',$page,50);
                if (!empty($result['error'])) throw new InvalidArgumentException('Falha na consulta de fornecedores desta filial.');
                $more=$result['pageCount']>$page;
                foreach ($result['parties'] as $row) $records[]=[$row['Code'],$row['Name'],$row['Document']??''];
            } else {
                $field=match ($kind) {'center'=>'cost_center','type'=>'title_type','supplier'=>'supplier'};
                $source=$this->lookups->source($c,'finance',$field);
                if ($source['method']!==$ctx['method'] || ($source['method']==='database' && empty($source['company_column']))) {
                    throw new InvalidArgumentException('Confira o vínculo da lista financeira com o ERP e a coluna de empresa.');
                }
                $result=$this->lookups->search($c,'finance',$field,$term,$page,$ctx['company']);
                $more=(bool)$result['more'];
                foreach ($result['items'] as $r) {
                    if (($r['company']??'')!=='' && (string)$r['company']!==$ctx['company']) continue;
                    $records[]=[$r['value'],$r['label']];
                }
            }
            $cached->set([$records,$more])->expiresAfter(180);
            $this->cache->save($cached);
        }
        if ($localPage) {
            $records=array_values(array_filter($records,static fn($r)=>$term==='' || mb_stripos(implode(' ',$r),$term)!==false));
            $size=$term===''?250:30;
            $more=$page*$size<count($records);
            $records=array_slice($records,($page-1)*$size,$size);
        }
        $items=[];
        foreach ($records as $record) {
            [$code,$name]=$record;
            $document=(string)($record[2]??'');
            $code=trim((string)$code);
            $name=mb_substr(trim((string)$name),0,200);
            if ($code==='') continue;
            $digits=preg_replace('/[.\/\s-]/','',$term);
            if ($term!=='' && !($directory && $kind==='supplier') && mb_stripos($code.' '.$name,$term)===false
                && !(ctype_digit($digits) && str_contains(preg_replace('/\D/','',$document),$digits))) continue;
            $items[]=['code'=>$code,'document'=>$document,'label'=>$name,'choice'=>$this->choice($ctx['scope'],$user->getId(),$kind,$code,$name)];
        }
        return compact('items','more','page');
    }
}
