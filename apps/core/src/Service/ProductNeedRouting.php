<?php
namespace App\Service;
use App\Entity\ErpConnection;

/** Resolves routing from the ERP; posted classifications are never trusted. */
final class ProductNeedRouting
{
    public function __construct(private readonly ProcessGateway $gateway, private readonly DatabaseSchemaInspector $schema) {}

    public static function split(array $items, array $classes): array
    {
        $groups=[];
        foreach($items as $item){
            if (!in_array($item['type'] ?? 'product', ['product', 'service'], true)) throw new \InvalidArgumentException('Tipo de item inválido.');
            $code=(string)($item['product_code']??$item['code']??'');
            $kind=($item['type']??'')==='service'?'requests':match((string)($classes[$code]??'')){
                '1'=>'requisitions','2'=>'requests',default=>throw new \InvalidArgumentException('Produto '.$code.': classe não reconhecida. Estoque deve ser 1 e passagem direta deve ser 2. Nenhum documento foi gerado.')
            };
            $groups[$kind][]=$item;
        }
        return $groups;
    }

    public function groups(ErpConnection $connection,array $items):array
    {
        $codes=array_values(array_unique(array_map(fn($i)=>(string)($i['product_code']??$i['code']),array_filter($items,fn($i)=>($i['type']??'')!=='service'))));
        if(!$codes)return self::split($items,[]);
        $method=$connection->getConnectionMethod();$settings=$connection->getSettingsForMethod($method);
        $config=$settings['product_need']??[];$senior=$connection->getErpName()==='Senior';
        $binding=$method==='database'?FormBindingRegistry::resolve($settings,'products',$connection->getProductMapping()):RemoteFormCatalog::binding($connection,'products');
        $classField=trim(($config['class_field']??'')?:($binding['mapping']['product_class']??($senior?'claPro':'')));
        if($classField==='')throw new \InvalidArgumentException('Configure o campo de classificação do produto nesta conexão.');
        $classes=[];
        $classificationService=trim((string)($binding['query']['classification_service_id']??''));
        if($senior && $method==='webservice' && $classificationService!==''){
            $expected=[['response'=>'CODEMP','value'=>(string)($settings['company_code']??''),'type'=>'number']];
            foreach($codes as $code)$expected[]=['response'=>'CODPRO','value'=>$code,'type'=>'string'];
            $payload=SeniorDatabaseRead::parameters('E075PRO',$expected);
            $params=[];foreach($codes as $index=>$code)$params[]=':p'.($index+1);
            $payload['parameters']['pmSQL']='SELECT CODEMP,CODPRO,CLAPRO FROM E075PRO WHERE CODEMP=:p0 AND CODPRO IN ('.implode(',',$params).')';
            $response=$this->gateway->queryRead($connection,['method'=>'webservice','operation'=>'GetDBInfo','list_service_id'=>$classificationService,'soap_style'=>'named','soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption'],$payload);
            foreach(SeniorDatabaseRead::rows($response) as $row){
                CatalogCompanyScope::assertRow($row,'CODEMP',(string)$settings['company_code']);
                $classes[(string)$row['CODPRO']]=(string)$row['CLAPRO'];
            }
            return self::split($items,$classes);
        }
        if($method==='database'){
            $binding=FormBindingRegistry::resolve($settings,'products',$connection->getProductMapping());
            $codeField=$binding['mapping']['product_code']??'';$companyField=$binding['mapping']['company']??'';
            foreach([$binding['table']??'',$codeField,$companyField,$classField] as $name)ProcessGateway::identifier($name);
            if(trim((string)($settings['company_code']??''))==='')throw new \InvalidArgumentException('Configure o código da empresa no vínculo.');
            $driver=strtolower($settings['driver']??'');
            $quote=static fn($name)=>implode('.',array_map(static fn($part)=>in_array($driver,['sqlserver','mssql','sql server'],true)?'['.$part.']':(in_array($driver,['mysql','mariadb'],true)?'`'.$part.'`':'"'.$part.'"'),explode('.',$name)));
            $statement=$this->schema->open($settings)->prepare('SELECT '.$quote($codeField).' AS code, '.$quote($classField).' AS class FROM '.$quote($binding['table']).' WHERE '.$quote($companyField).'=? AND '.$quote($codeField).' IN ('.implode(',',array_fill(0,count($codes),'?')).')');
            $statement->execute([$settings['company_code'],...$codes]);foreach($statement->fetchAll(\PDO::FETCH_ASSOC) as $row)$classes[(string)($row['code']??$row['CODE'])]=(string)($row['class']??$row['CLASS']);
        }else{
            $binding=RemoteFormCatalog::binding($connection,'products');$query=$binding['query']??[];
            if(empty($query['operation'])||empty($query['items_path']))throw new \InvalidArgumentException('Vincule a consulta de produtos para classificar a necessidade.');
            $parameter=trim($config['code_parameter']??($senior?'parameters.codPro':''));
            if($parameter==='')throw new \InvalidArgumentException('Configure o parâmetro de consulta por código do produto.');
            $payload=json_decode($query['parameters']??'{}',true,32,JSON_THROW_ON_ERROR);
            ProcessGateway::putPath($payload,$parameter,$senior?array_map(fn($code)=>['codPro'=>ProductDerivations::seniorProductCode($code)],$codes):$codes);
            if($senior){ProcessGateway::putPath($payload,'parameters.codEmp',$settings['company_code']??'');ProcessGateway::putPath($payload,'parameters.codFil',$settings['branch_code']??'');}
            else {
                $companyParameter = trim($config['company_parameter'] ?? '');
                if ($companyParameter === '' || trim((string)($settings['company_code'] ?? '')) === '') throw new \InvalidArgumentException('Configure o parâmetro de empresa para consultar a classificação com segurança.');
                ProcessGateway::putPath($payload, $companyParameter, $settings['company_code']);
            }
            ProcessGateway::putPath($payload,($query['page_param']??'')?:($senior?'parameters.indicePagina':'page'),1);
            ProcessGateway::putPath($payload,($query['size_param']??'')?:($senior?'parameters.limitePagina':'page_size'),100);
            $query['method']=$method;$query['service_id']=$settings['form_services'][$binding['form']]??'';
            $response=$this->gateway->queryRead($connection,$query,$payload);$body=$response['result']??$response;
            if(!empty($body['erroExecucao']) || ($senior && isset($body['tipoRetorno']) && (string)$body['tipoRetorno'] !== '0'))throw new \InvalidArgumentException('O ERP não confirmou a classificação dos produtos.');
            $rows=ProcessGateway::readPath($response,$query['items_path'])??ProcessGateway::readPath($body,$query['items_path'])??[];
            if (!is_array($rows)) throw new \InvalidArgumentException('O ERP retornou uma coleção de produtos inválida.');
            if(!array_is_list($rows))$rows=[$rows];
            foreach($rows as $row){
                if (!is_array($row)) throw new \InvalidArgumentException('O ERP retornou um produto inválido.');
                $code=(string)ProcessGateway::readPath($row,$binding['mapping']['product_code']??'codPro');
                $company=ProcessGateway::readPath($row,$binding['mapping']['company']??'codEmp');
                if($company!==null&&(string)$company!==(string)($settings['company_code']??''))throw new \InvalidArgumentException('O ERP retornou produto de outra empresa.');
                $value=(string)ProcessGateway::readPath($row,$classField);
                if(isset($classes[$code])&&$classes[$code]!==$value)throw new \InvalidArgumentException('Classificação divergente para o produto '.$code.'.');
                $classes[$code]=$value;
            }
        }
        return self::split($items,$classes);
    }
}
