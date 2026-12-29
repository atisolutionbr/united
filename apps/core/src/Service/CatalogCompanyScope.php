<?php
namespace App\Service;
use App\Entity\ErpConnection;

/** Company scope is taken from the selected connection, never from the browser. */
final class CatalogCompanyScope
{
    public static function remote(ErpConnection $connection, array $query, string $type): array
    {
        $settings=$connection->getSettingsForMethod($connection->getConnectionMethod());
        $company=trim((string)($settings['company_code']??''));
        if ($company==='') throw new \InvalidArgumentException('Informe o código da empresa no vínculo do ERP.');
        $payload=json_decode(($query['parameters']??'')?:'{}',true,32,JSON_THROW_ON_ERROR);
        if (!is_array($payload)) throw new \InvalidArgumentException('Parâmetros da consulta inválidos.');
        if ($connection->getErpName()==='Senior' && $connection->getConnectionMethod()==='webservice' && ($query['adapter']??'')!=='senior_party_directory') {
            $companyPath=($query['company_parameter']??'')?:(array_key_exists('CodEmp',$payload['parameters']??[])?'parameters.CodEmp':'parameters.codEmp');
            ProcessGateway::putPath($payload,$companyPath,$company);
            $branchPath=($query['branch_parameter']??'')?:(array_key_exists('CodFil',$payload['parameters']??[])?'parameters.CodFil':'parameters.codFil');
            ProcessGateway::putPath($payload,$branchPath,(string)($settings['branch_code']??''));
        } elseif (!empty($query['company_parameter'])) {
            ProcessGateway::putPath($payload,$query['company_parameter'],$company);
        }
        $query['parameters']=json_encode($payload,JSON_THROW_ON_ERROR);
        return $query;
    }

    public static function assertRow(array $row, string $path, string $company): void
    {
        if ($path==='') return;
        $actual=ProcessGateway::readPath($row,$path);
        if (!is_scalar($actual) || trim((string)$actual)!==trim($company)) throw new \InvalidArgumentException('A consulta retornou um cadastro fora da empresa selecionada. Revise o vínculo de empresa.');
    }

    /** SQL Server catalog readers; values remain bound even for numeric company codes. */
    public static function sql(array $settings,array $mapping,array $columns,string $table):array
    {
        [$where,$values]=self::companySql($settings,$mapping,$columns,$table);
        $name=strtoupper(substr($table,strrpos('.'.$table,'.')));
        $default=match($name){'E075PRO'=>'SitPro','E085CLI'=>'SitCli','E095FOR'=>'SitFor','E073TRA'=>'SitTra',default=>''};
        $field=$columns[strtolower($mapping['status']??$default)]??null;
        $mode=$settings['_catalog_status']??'active';
        if($mode!=='all' && $field){
            ProcessGateway::identifier($field);$where='('.$where.') AND ['.$field.'] = ?';
            $values[]=$mode==='inactive'?($settings['inactive_value']??'I'):($settings['active_value']??'A');
        }elseif($mode==='inactive')throw new \InvalidArgumentException('Vincule o campo situação para consultar cadastros inativos.');
        return [$where,$values];
    }
    private static function companySql(array $settings,array $mapping,array $columns,string $table):array
    {
        $company=trim((string)($settings['company_code']??''));
        if ($company==='') throw new \InvalidArgumentException('Informe o código da empresa no vínculo do ERP.');
        $field=$columns[strtolower($mapping['company']??'CodEmp')]??null;
        if ($field) {
            ProcessGateway::identifier($field);
            return ['['.$field.'] = ?',[$company]];
        }
        $parts=explode('.',$table);$name=strtoupper(array_pop($parts));
        $link=match($name){'E085CLI'=>['E085HCL','CodCli'],'E095FOR'=>['E095HFO','CodFor'],default=>null};
        if (!$link) throw new \InvalidArgumentException('Vincule uma coluna de empresa ou uma visão que relacione o cadastro à empresa.');
        $key=$columns[strtolower($link[1])]??null;
        if (!$key) throw new \InvalidArgumentException('Código do cadastro não vinculado.');
        $membership=implode('.',array_map(fn($p)=>'['.ProcessGateway::identifier($p).']',[...$parts,$link[0]]));
        $master=implode('.',array_map(fn($p)=>'['.ProcessGateway::identifier($p).']',[...$parts,$name]));
        return ['EXISTS (SELECT 1 FROM '.$membership.' scope WHERE scope.['.$link[1].']='.$master.'.['.$key.'] AND scope.[CodEmp]=?)',[$company]];
    }
}
