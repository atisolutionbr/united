<?php
namespace App\Service;
use App\Entity\ErpConnection;
use Psr\Cache\CacheItemPoolInterface;

/** Bounded, read-only service batches for SQLSenior2, which has no offset clause. */
final class SeniorServiceDirectory
{
    public function __construct(private readonly ProcessGateway $gateway,private readonly CacheItemPoolInterface $cache){}
    private function read(ErpConnection $c,array $source,string $projection,array $extra=[],string $suffix=''):array
    {
        if($c->getErpName()!=='Senior'||$c->getConnectionMethod()!=='webservice')throw new \InvalidArgumentException('A lista de serviços exige WebService Senior.');
        $company=(string)($c->getSettingsForMethod('webservice')['company_code']??'');
        $expected=[['response'=>'CODEMP','value'=>$company,'type'=>'number']];
        foreach($extra as $part)$expected[]=['response'=>'CODSER','value'=>$part['value'],'type'=>'string'];
        $term=trim((string)($source['_term']??''));$searchIndex=count($expected);
        if($term!=='')$expected[]=['response'=>'DESSER','value'=>'%'.mb_strtoupper($term).'%','type'=>'string'];
        $params=SeniorDatabaseRead::parameters('E080SER',$expected);
        $mode=$source['catalog_status']??'active'; $where="CODEMP=:p0"; if($mode!=='all')$where.=" AND SITSER='".($mode==='inactive'?'I':'A')."'";
        foreach($extra as $i=>$part)$where.=' AND CODSER '.$part['operator'].' :p'.($i+1);
        if($term!=='')$where.=' AND (UPPER(CODSER) LIKE :p'.$searchIndex.' OR UPPER(DESSER) LIKE :p'.$searchIndex.')';
        $params['parameters']['pmSQL']='SELECT '.$projection.' FROM E080SER WHERE '.$where.$suffix;
        return SeniorDatabaseRead::rows($this->gateway->queryRead($c,['method'=>'webservice','operation'=>'GetDBInfo','list_service_id'=>$source['service_id'],'soap_style'=>'named','soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption'],$params));
    }
    private function key(ErpConnection $c,array $source):string{return 'KFlow360.services.v2.'.hash('sha256',json_encode([$c->getId(),$c->getSettingsForMethod('webservice'),$source['service_id'],$source['_term']??'',$source['catalog_status']??'active',$source['columns']??[]]));}
    public function total(ErpConnection $c,array $source):array
    {
        $key=$this->key($c,$source).'.stats';$entry=$this->cache->getItem($key);
        if($entry->isHit())return $entry->get();
        $row=$this->read($c,$source,'MIN(CODSER) AS FIRSTID,COUNT(*) AS TOTAL')[0]??[];
        if(!isset($row['TOTAL'])||!ctype_digit((string)$row['TOTAL']))throw new \RuntimeException('Total de serviços não confirmado.');
        $result=['total'=>(int)$row['TOTAL'],'first'=>(string)($row['FIRSTID']??''),'generation'=>bin2hex(random_bytes(8))];$entry->set($result)->expiresAfter(300);$this->cache->save($entry);return $result;
    }
    public function page(ErpConnection $c,array $source,int $page,int $size=20):array
    {
        $stats=$this->total($c,$source);$size=max(1,min(100,$size));$page=max(1,min($page,max(1,(int)ceil($stats['total']/$size))));$offset=($page-1)*$size;$target=min($stats['total'],$offset+$size);
        $key=$this->key($c,$source).'.rows.'.$stats['generation'];$lock=fopen(sys_get_temp_dir().'/'.hash('sha256',$key).'.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new \RuntimeException('A lista de serviços está sendo atualizada. Tente novamente.');}
        try{
            $entry=$this->cache->getItem($key);$state=$entry->isHit()?$entry->get():['rows'=>[],'last'=>null];$batches=0;
            while(count($state['rows'])<$target){
                if(++$batches>20)throw new \RuntimeException('Carregue as páginas anteriores antes de avançar para esta página.');
                $after=$state['last']===null?[]:[['operator'=>'>','value'=>$state['last']]];
                $first=$state['last']===null?$stats['first']:(string)($this->read($c,$source,'MIN(CODSER) AS FIRSTID',$after)[0]['FIRSTID']??'');
                if($first==='')throw new \RuntimeException('O catálogo mudou durante a consulta. Atualize a lista.');
                $length=min(6,mb_strlen($first));
                do{
                    $prefix=mb_substr($first,0,$length);
                    $exact=$length>=mb_strlen($first)||strpbrk($prefix,'%_')!==false;
                    $range=[...$after,['operator'=>$exact?'=':'LIKE','value'=>$exact?$first:$prefix.'%']];
                    $count=(int)($this->read($c,$source,'COUNT(*) AS TOTAL',$range)[0]['TOTAL']??0);
                    $length+=2;
                }while($count>200&&!$exact);
                if($count<1||$count>200)throw new \RuntimeException('Faixa de serviços inconsistente.');
                $columns=['CODEMP','CODSER','DESSER','UNIMED','SITSER'];
                foreach($source['columns']??[] as $column){if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column))throw new \InvalidArgumentException('Vincule nomes de colunas válidos para Serviços.');$columns[]=strtoupper($column);}
                $rows=$this->read($c,$source,implode(',',array_unique($columns)),$range,' ORDER BY CODSER');
                if(count($rows)!==$count)throw new \RuntimeException('Os serviços foram alterados durante a leitura. Atualize a lista.');
                foreach($rows as $row){CatalogCompanyScope::assertRow($row,'CODEMP',(string)$c->getSettingsForMethod('webservice')['company_code']);$state['rows'][]=['value'=>(string)$row['CODSER'],'label'=>(string)$row['DESSER'],'company'=>(string)$row['CODEMP'],'unit'=>(string)($row['UNIMED']??''),'average_price'=>null,'barcode'=>'','record'=>$row];$state['last']=(string)$row['CODSER'];}
                $entry->set($state)->expiresAfter(300);$this->cache->save($entry);
            }
            return ['items'=>array_slice($state['rows'],$offset,$size),'total'=>$stats['total'],'page'=>$page,'more'=>$offset+$size<$stats['total']];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function catalog(ErpConnection $c,array $query,int $page,int $size):array
    {
        $result=$this->page($c,$query,$page,$size);
        return ['rows'=>array_column($result['items'],'record'),'total'=>$result['total'],'page'=>$result['page']];
    }
}
