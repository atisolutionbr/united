<?php
namespace App\Service;
use App\Entity\ErpConnection;

final class CatalogTotals
{
    public function __construct(private readonly ProcessGateway $gateway,private readonly ErpSnapshotStore $snapshots, private readonly SeniorPartyDirectory $seniorDirectory,private readonly SeniorServiceDirectory $serviceDirectory) {}
    public static function query(ErpConnection $c,string $type):array
    {
        $binding=RemoteFormCatalog::binding($c,$type);$method=$c->getConnectionMethod();
        return CatalogSelection::query($c,CatalogCompanyScope::remote($c,array_replace(($binding['query']??[])+['method'=>$method,'service_id'=>$c->getSettingsForMethod($method)['form_services'][$binding['form']??$type]??''], ['catalog_type'=>$type]),$type),$type);
    }
    private function key(ErpConnection $c,array $query):string
    {
        return 'ct-'.substr(hash('sha256',json_encode(['company-v2',CatalogSelection::cacheSettings($c->getSettingsForMethod($query['method'])),$query],JSON_THROW_ON_ERROR)),0,29);
    }
    public function read(ErpConnection $c,array $query):?array
    {
        $result=$this->snapshots->read($c->getId(),$this->key($c,$query),1);
        return $result;
    }
    public function refresh(ErpConnection $c,array $query):array
    {
        $cached=$this->read($c,$query);
        if(isset($cached['total']) && empty($cached['needsRefresh'])) return $cached;
        $key=$this->key($c,$query);$lock=fopen(sys_get_temp_dir().'/kflow-total-'.$c->getId().'-'.$key.'.lock','c');
        if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);return ['pending'=>true,'total'=>null];}
        try{
            $cached=$this->read($c,$query);
            if(isset($cached['total'])&&empty($cached['needsRefresh']))return $cached;
            $started=microtime(true);
            if (($query['adapter'] ?? '') === 'senior_service_directory') {
                $result=['total'=>$this->serviceDirectory->total($c,$query)['total'],'totalKnown'=>true];
            } elseif (($query['adapter'] ?? '') === 'senior_party_directory') {
                $page = $this->seniorDirectory->read($c, $query['catalog_type'], $query, 1, 10);
                $result = ['total'=>$page['total'], 'totalKnown'=>true];
            } elseif(($query['pagination']??'')==='senior_offset'){
                // Persist each step: counting must not hold a worker through several ERP waits.
                $state=CatalogCardinality::advance($cached['progress']??[],fn($index)=>$this->gateway->existsAt($c,$query,$index),1);
                $result=isset($state['total'])?['total'=>$state['total'],'totalKnown'=>true]:['pending'=>true,'progress'=>$state];
            }else $result=['total'=>$this->gateway->total($c,$query),'totalKnown'=>true];
            $this->snapshots->success($c->getId(),$key,1,$result,(int)((microtime(true)-$started)*1000));
            return array_diff_key($result,['progress'=>true])+['total'=>$result['total']??null];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
