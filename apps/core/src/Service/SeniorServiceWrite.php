<?php
namespace App\Service;

use App\Entity\ErpConnection;

/** Senior service upsert with explicit create/update guards and fresh readback. */
final class SeniorServiceWrite
{
    public const PRESET = 'senior-service-write';
    public const FIELDS = ['company'=>'codEmp','service_code'=>'codSer','service_name'=>'desSer','unit'=>'uniMed','family'=>'codFam','status'=>'sitSer','notes'=>'obsSer'];

    public static function preset(string $serviceId,string $readId,string $action):array
    {
        if(!in_array($action,['insert','update'],true))throw new \InvalidArgumentException('Operação de serviço inválida.');
        return ['preset'=>self::PRESET,'method'=>'webservice','action'=>$action,'service_id'=>$serviceId,'verification_service_id'=>$readId,
            'write_operation'=>'Cadastrar_4','soap_style'=>'named','soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption',
            'success_operator'=>'all_equals','success_path'=>'result.retorno','success_field'=>'desRet','success_value'=>'OK',
            'key_columns'=>$action==='insert'?'':'parameters.servico.codEmp,parameters.servico.codSer',
            'mapping'=>array_map(static fn($field)=>'parameters.servico.'.$field,self::FIELDS)];
    }

    public static function payload(ErpConnection $connection,array $config,array $data,array $keys):array
    {
        if($connection->getErpName()!=='Senior'||$config['method']!=='webservice'||!in_array($config['action'],['insert','update'],true))throw new \InvalidArgumentException('Vínculo de gravação de serviço inválido.');
        if(($config['write_operation']??'')!=='Cadastrar_4')throw new \InvalidArgumentException('Use a operação Cadastrar_4 no vínculo de serviços.');
        if(($config['mapping']['company']??'')!=='parameters.servico.codEmp'||($config['mapping']['service_code']??'')!=='parameters.servico.codSer')throw new \InvalidArgumentException('Preserve os vínculos da empresa e do código do serviço.');
        $expected=$config['action']==='insert'?[]:['parameters.servico.codEmp','parameters.servico.codSer'];
        if(array_diff($expected,array_keys($keys))||array_diff(array_keys($keys),$expected))throw new \InvalidArgumentException('Informe a chave completa do serviço.');
        [$data,$keys]=CatalogWriteScope::enforce($config,$connection->getSettingsForMethod('webservice'),$data,$keys);
        $data=ProcessGateway::protectRecordKeys($config,$data,$keys);
        if($config['action']==='update'&&!$data)throw new \InvalidArgumentException('Selecione ao menos um campo para alterar.');
        $company=(string)($connection->getSettingsForMethod('webservice')['company_code']??'');
        $code=trim((string)($keys['parameters.servico.codSer']??$data['service_code']??''));
        if($company===''||!ctype_digit($company)||$code===''||mb_strlen($code)>14)throw new \InvalidArgumentException('Informe empresa e código do serviço (até 14 caracteres).');
        if(empty($config['verification_service_id']))throw new \InvalidArgumentException('Vincule a consulta de confirmação do serviço.');
        if($config['action']==='insert')foreach(['service_name','unit','family'] as $field)if(trim((string)($data[$field]??''))==='')throw new \InvalidArgumentException('Preencha descrição, unidade e família do serviço.');
        foreach(['service_name','unit','family'] as $field)if(isset($data[$field])&&trim((string)$data[$field])==='')throw new \InvalidArgumentException('Descrição, unidade e família não podem ser enviados vazios.');
        $limits=['service_name'=>70,'unit'=>3,'family'=>6,'notes'=>250];
        foreach($limits as $field=>$limit)if(isset($data[$field])&&mb_strlen((string)$data[$field])>$limit)throw new \InvalidArgumentException('O campo '.$field.' ultrapassa '.$limit.' caracteres.');
        if(isset($data['status'])&&!in_array($data['status'],['A','I'],true))throw new \InvalidArgumentException('Situação deve ser A ou I.');
        $payload=['codEmp'=>(int)$company,'codSer'=>$code];
        foreach($data as $field=>$value){
            if(!isset(self::FIELDS[$field])||($config['mapping'][$field]??'')!=='parameters.servico.'.self::FIELDS[$field])throw new \InvalidArgumentException('Revise o mapeamento de gravação do serviço.');
            $payload[self::FIELDS[$field]]=$value;
        }
        return [$company,$code,$payload];
    }

    public static function execute(ProcessGateway $gateway,ErpConnection $connection,array $config,array $data,array $keys,callable $send):string
    {
        [$company,$code,$payload]=self::payload($connection,$config,$data,$keys);
        // Serialize writes for the same ERP/company/code across PHP workers.
        $endpoint='';foreach($connection->getSettingsForMethod('webservice')['webservices']??[] as $ws)if(($ws['id']??'')===($config['service_id']??'')&&($ws['active']??true))$endpoint=(string)$ws['endpoint'];
        if(!str_ends_with(strtolower(parse_url($endpoint,PHP_URL_PATH)?:''),'sapiens_synccom_senior_g5_co_ger_cad_servico'))throw new \InvalidArgumentException('Selecione o WebService de cadastro de serviços.');
        $lock=fopen(sys_get_temp_dir().'/kflow-service-write-'.hash('sha256',json_encode([strtolower($endpoint),$company,mb_strtoupper($code)])).'.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new \RuntimeException('Este serviço já está sendo enviado. Aguarde e confira o resultado.');}
        try{
            $read=static function()use($gateway,$connection,$config,$company,$code){
                $parameters=SeniorDatabaseRead::parameters('E080SER',[
                    ['response'=>'CODEMP','value'=>$company,'type'=>'number'],['response'=>'CODSER','value'=>$code,'type'=>'string']]);
                $parameters['parameters']['pmSQL']='SELECT CODEMP,CODSER,DESSER,UNIMED,CODFAM,SITSER,OBSSER FROM E080SER WHERE CODEMP=:p0 AND CODSER=:p1';
                return SeniorDatabaseRead::rows($gateway->queryRead($connection,['method'=>'webservice','operation'=>'GetDBInfo','list_service_id'=>$config['verification_service_id'],'soap_style'=>'named','soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption'],$parameters));
            };
            $before=$read();
            if($config['action']==='insert'&&$before)throw new ServiceWriteNotSent('Este código de serviço já existe no ERP. Use Ajustar para alterá-lo.');
            if($config['action']==='update'&&count($before)!==1)throw new ServiceWriteNotSent('O serviço não foi localizado de forma única no ERP. Nenhuma alteração foi enviada.');
            $response=$send(['parameters'=>['servico'=>$payload]]);
            $body=$response['result']??$response;$rows=$body['retorno']??[];
            if(is_array($rows)&&!array_is_list($rows))$rows=[$rows];
            if(!empty($body['erroExecucao'])||count($rows)!==1||($rows[0]['desRet']??'')!=='OK'||(string)($rows[0]['codEmp']??'')!==$company||(string)($rows[0]['codSer']??'')!==$code)throw new \RuntimeException('O ERP não confirmou a gravação do serviço solicitado. Não reenvie sem conferir.');
            $after=$read();
            if(count($after)!==1)throw new \RuntimeException('Gravação respondida, mas a consulta ainda não confirmou o serviço. Não reenvie.');
            foreach($payload as $field=>$value)if(trim((string)($after[0][strtoupper($field)]??''))!==trim((string)$value))throw new \RuntimeException('A consulta do ERP não confirmou todos os campos enviados. Não reenvie.');
            return 'ERP confirmou e conferiu o serviço '.$code.' da empresa '.$company.'.';
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
