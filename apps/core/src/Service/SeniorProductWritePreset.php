<?php
namespace App\Service;

/** Contract: com.senior.g5.co.ger.cad.produto / Cadastrar. Endpoints remain in the connection profile. */
final class SeniorProductWritePreset
{
    public static function propose(array $settings, string $action): array
    {
        if (!in_array($action, ['insert', 'update'], true)) return [];
        $serviceId = null;
        foreach ($settings['webservices'] ?? [] as $service) {
            $path = parse_url($service['endpoint'] ?? '', PHP_URL_PATH) ?: '';
            if (($service['active'] ?? true) && str_ends_with(strtolower($path), 'sapiens_synccom_senior_g5_co_ger_cad_produto')) $serviceId = $service['id'];
        }
        if (!$serviceId) return [];
        $fields = ['company'=>'codEmp', 'product_code'=>'codPro', 'product_name'=>'desPro', 'unit'=>'uniMed', 'origin_code'=>'codOri', 'family'=>'codFam', 'cst_pis'=>'CSTPIS', 'cst_cofins'=>'CSTCOF'];
        return [
            'method'=>'webservice', 'action'=>$action, 'service_id'=>$serviceId,
            'write_operation'=>'Cadastrar', 'soap_style'=>'named',
            'soap_user_path'=>'user', 'soap_password_path'=>'password', 'soap_encryption_path'=>'encryption',
            'success_operator'=>'all_equals', 'success_path'=>'result.retorno', 'success_field'=>'desRet', 'success_value'=>'OK',
            'key_columns'=>$action === 'insert' ? '' : 'parameters.produto.codEmp,parameters.produto.codPro',
            'mapping'=>array_map(static fn (string $field): string => 'parameters.produto.'.$field, $fields),
        ];
    }
}
