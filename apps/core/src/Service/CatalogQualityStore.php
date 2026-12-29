<?php
namespace App\Service;
use App\Entity\ErpConnection;

final class CatalogQualityStore
{
    public function __construct(private readonly ErpSnapshotStore $snapshots){}
    private function key(ErpConnection $connection, string $type): string
    {
        $settings=$connection->getSettingsForMethod($connection->getConnectionMethod());
        return 'qa-'.substr(hash('sha256',json_encode([2,$type,$connection->getConnectionMethod(),$settings],JSON_THROW_ON_ERROR)),0,29);
    }

    public function preview(ErpConnection $connection, string $type): array
    {
        return $this->snapshots->qualitySummary($connection->getId(), $this->key($connection, $type));
    }

    public function advance(ErpConnection $connection,string $type,callable $load):array
    {
        $key=$this->key($connection,$type);
        $lock=fopen(sys_get_temp_dir().'/kflow-quality-'.$connection->getId().'-'.$key.'.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);return ['pending'=>true];}
        try{
            $saved=$this->snapshots->read($connection->getId(),$key,1);$state=$saved['state']??[];
            if(!empty($state['complete'])&&strtotime($saved['syncedAt'])>time()-3600)return ['complete'=>true,'metrics'=>$state['metrics'],'total'=>$state['count'],'syncedAt'=>$saved['syncedAt']];
            if(!empty($state['complete'])||($state['started']??time())<time()-3600)$state=[];
            $started=microtime(true);$page=$load($state['page']??1);
            $state=CatalogQuality::consume($state,$page,$type);
            $this->snapshots->success($connection->getId(),$key,1,['state'=>$state],(int)((microtime(true)-$started)*1000));
            return !empty($state['complete'])?['complete'=>true,'metrics'=>$state['metrics'],'total'=>$state['count'],'syncedAt'=>date('c')]:['pending'=>true,'processed'=>$state['count']];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
