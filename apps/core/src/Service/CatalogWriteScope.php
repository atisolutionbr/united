<?php
namespace App\Service;

/** Keeps the configured company field bound to the active ERP connection. */
final class CatalogWriteScope
{
    public static function enforce(array $config,array $settings,array $data,array $keys):array
    {
        $destination=$config['mapping']['company']??'';
        if($destination==='')return [$data,$keys];
        $company=trim((string)($settings['company_code']??''));
        if($company==='')throw new \InvalidArgumentException('Informe a empresa no vínculo do ERP antes de gravar o cadastro.');
        if(isset($keys[$destination])&&trim((string)$keys[$destination])!==$company)throw new \InvalidArgumentException('A chave do cadastro pertence a outra empresa. Reabra o cadastro na empresa correta.');
        if(($config['action']??'')!=='delete')$data['company']=$company;
        return [$data,$keys];
    }
}
