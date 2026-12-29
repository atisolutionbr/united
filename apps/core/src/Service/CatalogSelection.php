<?php
namespace App\Service;
use App\Entity\ErpConnection;

final class CatalogSelection
{
    public static function connection(?ErpConnection $connection,string $status):?ErpConnection
    {
        if(!$connection)return null;
        $selected=clone $connection;$method=$selected->getConnectionMethod();$settings=$selected->getSettingsForMethod($method);
        $settings['_catalog_status']=in_array($status,['active','inactive','all'],true)?$status:'active';
        $selected->setSettingsForMethod($method,$settings);return $selected;
    }
    /** The dashboard requests active records with an empty search, just like the default forms. */
    public static function cacheSettings(array $settings): array
    {
        if (($settings['_catalog_status'] ?? null) === 'active') unset($settings['_catalog_status']);
        if (($settings['_catalog_search'] ?? null) === '') unset($settings['_catalog_search']);
        return $settings;
    }

    /** The first key is used for writes. Read equivalent snapshots saved by earlier forms too. */
    public static function profileKeys(ErpConnection $connection, string $type): array
    {
        $method=$connection->getConnectionMethod();
        $settings=self::cacheSettings($connection->getSettingsForMethod($method ?? ''));
        $key=static fn(array $profile): string => substr(hash('sha256',json_encode(['company-v2',$method,$profile],JSON_THROW_ON_ERROR)),0,20);
        $keys=[$key($settings)];
        if (!isset($settings['_catalog_status'])) {
            $active=$settings+['_catalog_status'=>'active'];
            $keys[]=$key($active);
            if ($type==='services' && !isset($settings['_catalog_search'])) $keys[]=$key($active+['_catalog_search'=>'']);
        }
        return $keys;
    }

    public static function field(string $type):string
    {
        return match($type){'products'=>'sitPro','services'=>'sitSer','customers'=>'sitCli','suppliers'=>'sitFor','carriers'=>'sitTra',default=>''};
    }
    public static function query(ErpConnection $connection,array $query,string $type):array
    {
        $settings=$connection->getSettingsForMethod($connection->getConnectionMethod());
        $mode=$settings['_catalog_status']??'active';$query['catalog_status']=$mode;
        if(in_array($query['adapter']??'',['senior_party_directory','senior_service_directory'],true)){
            if($type==='services')$query['_term']=$settings['_catalog_search']??'';
            return $query;
        }
        $path=$query['status_parameter']??'';
        if($path===''&&$connection->getErpName()==='Senior'&&$connection->getConnectionMethod()==='webservice')$path='parameters.'.self::field($type);
        $payload=json_decode(($query['parameters']??'')?:'{}',true,32,JSON_THROW_ON_ERROR);
        if($type==='services' && ($term=trim((string)($settings['_catalog_search']??'')))!==''){
            if(empty($query['search_param']))throw new \InvalidArgumentException('Vincule o parâmetro de pesquisa do serviço em Vínculos e campos.');
            ProcessGateway::putPath($payload,$query['search_param'],$term);
        }
        if($path===''){
            if($mode!=='active')throw new \InvalidArgumentException('Configure o parâmetro de situação para consultar inativos ou todos os cadastros.');
            $query['parameters']=json_encode($payload,JSON_THROW_ON_ERROR);return $query;
        }
        $value=$mode==='all'?'':($mode==='inactive'?(($query['inactive_value']??'')?:'I'):(($query['active_value']??'')?:'A'));
        ProcessGateway::putPath($payload,$path,$value);
        if($type==='products'&&$connection->getErpName()==='Senior'&&$mode!=='active')unset($payload['parameters']['sitDer']);
        $query['parameters']=json_encode($payload,JSON_THROW_ON_ERROR);return $query;
    }
}
