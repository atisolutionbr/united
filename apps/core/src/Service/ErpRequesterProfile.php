<?php
namespace App\Service;

use App\Entity\ErpConnection;
use Psr\Cache\CacheItemPoolInterface;

final class ErpRequesterProfile
{
    public function __construct(private readonly ProcessGateway $gateway,private readonly CacheItemPoolInterface $cache){}

    private function key(ErpConnection $connection, string $identifier): string
    {
        $settings=$connection->getSettingsForMethod($connection->getConnectionMethod()??'');
        return 'KFlow360.requester.'.hash('sha256',json_encode([$connection->getId(),$identifier,$settings],JSON_THROW_ON_ERROR));
    }

    /** Render immediately. Network refresh is a separate authenticated request. */
    public function preview(ErpConnection $connection, string $identifier): array
    {
        $key=$this->key($connection,$identifier);$value=$this->cache->getItem($key);
        if($value->isHit())return $value->get();
        return ['cost_center'=>'','pending'=>!$this->cache->getItem($key.'.failure')->isHit(),'unavailable'=>$this->cache->getItem($key.'.failure')->isHit()];
    }

    public function read(ErpConnection $connection, string $identifier): array
    {
        $key=$this->key($connection,$identifier);$failure=$this->cache->getItem($key.'.failure');
        if($failure->isHit())throw new \RuntimeException('Consulta do requisitante temporariamente indisponível.');
        try{return $this->fetch($connection,$identifier);}
        catch(\Throwable $error){$failure->set(true)->expiresAfter(30);$this->cache->save($failure);throw $error;}
    }

    /** The company connection and ERP identifier are server-owned, never supplied by a form field. */
    private function fetch(ErpConnection $connection,string $identifier):array
    {
        $method=$connection->getConnectionMethod();$settings=$connection->getSettingsForMethod($method??'');$access=$settings['user_access']??[];
        $key='KFlow360.requester.'.hash('sha256',json_encode([$connection->getId(),$identifier,$settings],JSON_THROW_ON_ERROR));$cached=$this->cache->getItem($key);
        if($cached->isHit())return $cached->get();
        $profile=$access['requester_profile']??[];
        if(($profile['adapter']??'')==='senior_dbinfo'){
            if($method!=='webservice')throw new \InvalidArgumentException('O perfil Senior exige uma conexão WebService.');
            $expected=[['response'=>$profile['company_column'],'value'=>(string)($settings['company_code']??''),'type'=>'number'],['response'=>$profile['user_column'],'value'=>$identifier,'type'=>'number']];
            $rows=$this->gateway->seniorVerificationRead($connection,['method'=>'webservice'],['operation'=>'GetDBInfo','service_id'=>$profile['service_id'],'table'=>$profile['table'],'select_columns'=>[$profile['cost_center_column']]],$expected);
            $field=strtoupper($profile['cost_center_column']);
        }elseif(in_array($method,['webservice','api'],true)&&!empty($access['mapping']['cost_center_code'])){
            $rows=array_values(array_filter($this->gateway->readUsers($connection,$method,$access),fn($r)=>(string)ProcessGateway::readPath($r,$access['mapping']['identifier'])===$identifier));$field=$access['mapping']['cost_center_code'];
        }else throw new \InvalidArgumentException('Vincule o campo centro de custo na consulta de usuários do ERP.');
        if(count($rows)!==1)throw new \InvalidArgumentException('A consulta não identificou um único cadastro para o usuário ERP '.$identifier.'.');
        $value=ProcessGateway::readPath($rows[0],$field);
        if($value!==null&&!is_scalar($value))throw new \InvalidArgumentException('Centro de custo do usuário retornado em formato inválido.');
        $result=['identifier'=>$identifier,'cost_center'=>trim((string)$value),'checked_at'=>gmdate(DATE_ATOM)];
        $cached->set($result)->expiresAfter(60);$this->cache->save($cached);return $result;
    }
}
