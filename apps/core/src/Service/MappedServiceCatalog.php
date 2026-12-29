<?php
namespace App\Service;

final class MappedServiceCatalog
{
    public function __construct(private readonly DatabaseSchemaInspector $schema) {}
    public function list(array $binding,array $settings,int $page,int $size=10):array
    {
        $out=['configured'=>false,'services'=>[],'error'=>null,'sourceTable'=>$binding['table']??'','recordCount'=>0,'page'=>max(1,$page),'perPage'=>$size,'pageCount'=>1,'totalKnown'=>true];
        if(empty($binding['table']))return $out;
        $out['configured']=true;
        try{
            $meta=$this->schema->columns($settings,$binding['table']);
            if($meta['error'])throw new \RuntimeException('Não foi possível consultar as colunas vinculadas.');
            $columns=array_combine(array_map('strtolower',$meta['columns']),$meta['columns']);$mapping=$binding['mapping']??[];
            foreach(['company','service_code','service_name'] as $field)if(empty($mapping[$field])||!isset($columns[strtolower($mapping[$field])]))throw new \InvalidArgumentException('Vincule empresa, código e nome do serviço.');
            $company=trim((string)($settings['company_code']??''));if($company==='')throw new \InvalidArgumentException('Informe a empresa na conexão.');
            $driver=strtolower($settings['driver']??'sqlserver');
            $quote=static function(string $id)use($driver){ProcessGateway::identifier($id);return implode('.',array_map(static fn($part)=>match($driver){'sqlserver','mssql','sql server'=>'['.$part.']','mysql','mariadb'=>'`'.$part.'`',default=>'"'.$part.'"'},explode('.',$id)));};
            $table=$quote($binding['table']);$where=$quote($mapping['company']).' = ?';$values=[$company];$mode=$settings['_catalog_status']??'active';
            $status=$columns[strtolower($mapping['status']??'SitSer')]??null;
            if($mode!=='all'){
                if(!$status)throw new \InvalidArgumentException('Vincule o campo situação do serviço.');
                $where.=' AND '.$quote($status).' = ?';$values[]=$mode==='inactive'?($settings['inactive_value']??'I'):($settings['active_value']??'A');
            }
            if(($term=trim((string)($settings['_catalog_search']??'')))!==''){
                $where.=' AND (UPPER('.$quote($mapping['service_code']).') LIKE ? OR UPPER('.$quote($mapping['service_name']).') LIKE ?)';
                $values[]='%'.mb_strtoupper($term).'%';$values[]='%'.mb_strtoupper($term).'%';
            }
            $aliases=['company'=>'CodEmp','service_code'=>'CodSer','service_name'=>'DesSer','unit'=>'UniMed','status'=>'Status'];$select=[];
            if($status)$mapping['status']=$status;
            foreach($mapping as $field=>$column)if($column!==''&&isset($columns[strtolower($column)]))$select[]=$quote($columns[strtolower($column)]).' AS '.$quote($aliases[$field]??'X_'.$field);
            $db=$this->schema->open($settings);$stmt=$db->prepare('SELECT COUNT(*) FROM '.$table.' WHERE '.$where);$stmt->execute($values);$out['recordCount']=(int)$stmt->fetchColumn();$out['pageCount']=max(1,(int)ceil($out['recordCount']/$size));$out['page']=max(1,min($page,$out['pageCount']));$offset=($out['page']-1)*$size;
            $sql='SELECT '.implode(',',$select).' FROM '.$table.' WHERE '.$where.' ORDER BY '.$quote($mapping['service_code']);
            $sql.=match($driver){'mysql','mariadb','postgresql','postgres','pgsql','sqlite'=>' LIMIT '.$size.' OFFSET '.$offset,'firebird'=>' ROWS '.($offset+1).' TO '.($offset+$size),default=>' OFFSET '.$offset.' ROWS FETCH NEXT '.$size.' ROWS ONLY'};
            $stmt=$db->prepare($sql);$stmt->execute($values);$out['services']=$stmt->fetchAll(\PDO::FETCH_ASSOC);
        }catch(\InvalidArgumentException $e){$out['error']=$e->getMessage();}catch(\Throwable $e){$out['error']=DatabaseSchemaInspector::queryFailure($e);}
        return $out;
    }
}
