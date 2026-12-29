<?php
namespace App\Service;
use App\Entity\ErpConnection;
use Psr\Cache\CacheItemPoolInterface;

final class ProductDerivations
{
    public function __construct(private readonly ProcessGateway $gateway,private readonly DatabaseSchemaInspector $schema,private readonly CacheItemPoolInterface $cache) {}
    public function config(ErpConnection $c):array {
        $config=$c->getSettingsForMethod($c->getConnectionMethod())['derivations']??[];
        if ($config && $c->getErpName()==='Senior' && ($config['method']??'')==='webservice' && !array_key_exists('average_price',$config['fields']??[])) $config['fields']['average_price']='preMed';
        return $config;
    }
    public static function collection(array $data,string $path):array
    {
        if (!str_contains($path,'[].')) {
            $value=ProcessGateway::readPath($data,$path);
            if ($value===null) return [];
            if (!is_array($value)) throw new \RuntimeException('A coleção de derivações não é uma lista.');
            return array_is_list($value)?$value:[$value];
        }
        [$parent,$child]=explode('[].',$path,2);$result=[];
        foreach(self::collection($data,$parent) as $row) {if(!is_array($row))throw new \RuntimeException('Registro de derivação inválido.');array_push($result,...self::collection($row,$child));}
        return $result;
    }
    public function list(ErpConnection $c,array $product):array
    {
        $config=$this->config($c);if(empty($config['enabled']))return [];
        $profile=$c->getSettingsForMethod($c->getConnectionMethod());
        $product['company']=(string)($profile['company_code']??'');
        $values=[];
        foreach($config['keys']??[] as $key) {
            $value=$product[$key['field']]??null;
            if (!is_scalar($value)||trim((string)$value)==='')throw new \InvalidArgumentException('Informe a chave do produto: '.$key['field']);
            $values[$key['field']]=trim((string)$value);
        }
        if (!isset($values['product_code'])) throw new \InvalidArgumentException('Vincule a chave do produto na aba Derivação.');
        $cacheKey='KFlow360.derivation.'.hash('sha256',json_encode([3,$c->getId(),$config,$c->getSettingsForMethod($config['method']),$values],JSON_THROW_ON_ERROR));
        $cached=$this->cache->getItem($cacheKey);if($cached->isHit())return $cached->get();
        $settings=$c->getSettingsForMethod($config['method']);
        if($config['method']==='database') {
            $driver=$settings['driver']??'';
            $quote=static function(string $column)use($driver):string {ProcessGateway::identifier($column);return implode('.',array_map(static fn($p)=>match($driver){'sqlserver'=>'['.$p.']','mysql','mariadb'=>'`'.$p.'`',default=>'"'.$p.'"'},explode('.',$column)));};
            $columns=[$config['value'],$config['label'],...array_values(array_filter($config['fields']??[]))];$where=[];$params=[];
            foreach($config['keys'] as $key){$columns[]=$key['column'];$where[]=$quote($key['column']).' = ?';$params[]=$values[$key['field']];}
            $sql='SELECT '.implode(', ',array_map($quote,array_unique($columns))).' FROM '.$quote($config['table']).' WHERE '.implode(' AND ',$where).' ORDER BY '.$quote($config['value']);
            $stmt=$this->schema->open($settings)->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll(\PDO::FETCH_ASSOC);
        }else {
            $params=json_decode(($config['parameters']??'')?:'{}',true,32,JSON_THROW_ON_ERROR);
            foreach($config['keys'] as $key){
                $value=$values[$key['field']];
                if($c->getErpName()==='Senior'&&$config['method']==='webservice'&&$key['field']==='product_code')$value=self::seniorProductCode($value);
                ProcessGateway::putPath($params,$key['parameter'],$value);
            }
            $r=$this->gateway->queryRead($c,$config,$params);$body=$r['result']??$r;
            if(!empty($body['erroExecucao']) || (isset($body['tipoRetorno']) && (string)$body['tipoRetorno']!=='0' && !ProcessGateway::seniorEmptyPage($body)))throw new \RuntimeException('O ERP recusou a consulta de derivações.');
            $rows=self::collection($r,$config['items_path']);
        }
        $result=[];
        foreach($rows as $row){
            if(!is_array($row))throw new \RuntimeException('Derivação inválida.');
            foreach($config['keys'] as $key)if(trim((string)ProcessGateway::readPath($row,$key['column']))!==$values[$key['field']])continue 2;
            $code=ProcessGateway::readPath($row,$config['value']);$label=ProcessGateway::readPath($row,$config['label']);
            if(!is_scalar($code))continue;
            $entry=self::describe($row,$config);$result[$entry['value']]=$entry;
        }
        $result=array_values($result);$cached->set($result)->expiresAfter(300);$this->cache->save($cached);return $result;
    }
    public static function describe(array $row,array $config):array
    {
        $read=static function(string $path)use($row):string{$v=$path!==''?ProcessGateway::readPath($row,$path):null;return is_scalar($v)?trim((string)$v):'';};
        $code=$read($config['value']);$description=$read($config['label']);
        $entry=['value'=>$code,'label'=>$description!==''?$description:$code,'codDer'=>$code,'desDer'=>$description];
        foreach(['codBar','codBa2','codRef'] as $field)$entry[$field]=$read($config['fields'][$field]??'');
        $price=$read($config['fields']['average_price']??'');
        $entry['average_price']=$price!=='' && is_numeric($price) && is_finite((float)$price) && (float)$price>=0 ? (float)$price : null;
        return $entry;
    }
    public static function seniorProductCode(string $value):string
    {
        if(!str_contains($value,'-'))return $value;
        if(str_contains($value,'"'))throw new \InvalidArgumentException('O código do produto contém aspas incompatíveis com a consulta Senior.');
        return '"'.$value.'"';
    }
    public static function select(array $options,string $code,bool $selected=false):array
    {
        // Only a successfully queried, empty collection authorizes a blank value.
        if ($options === [] && $code === '') return ['value'=>'','label'=>'','codDer'=>'','desDer'=>'','codBar'=>'','codBa2'=>'','codRef'=>''];
        if(count($options)===1&&$code===''&&!$selected)return $options[0];
        if(count($options)>1&&$code===''&&!$selected)throw new \InvalidArgumentException('Selecione a derivação do produto.');
        foreach($options as $option)if($option['value']===$code)return $option;
        throw new \InvalidArgumentException('Nenhuma derivação válida foi selecionada para o produto. Consulte as derivações antes de salvar.');
    }
}
