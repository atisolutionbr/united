<?php
namespace App\Service;

/** Templates only; endpoints, credentials and chosen operations remain in connection configuration. */
final class SeniorDocumentVerification
{
    public static function allStatuses(string $kind,string $service):array
    {
        $config=self::preset($kind,$service);$request=$kind==='requests';
        $config=array_replace($config,['query_adapter'=>'senior_dbinfo','coverage'=>'all_statuses','operation'=>'GetDBInfo','table'=>$request?'E405SOL':'E207EME','requester_column'=>'USUSOL','search_without_number'=>true,'page_param'=>'','size_param'=>'','success_path'=>'','rows_path'=>'','select_columns'=>$request?['NUMSOL','SEQSOL','SITAPR','QTDSOL','QTDCAN','NUMCOT']:['NUMEME','SEQEME','SITEME','SITAPR']]);
        $config['keys'][0]['response']='CODEMP';$config['keys'][1]['response']=$request?'FILSOL':'FILEME';$config['keys'][2]['response']=$request?'NUMSOL':'NUMEME';
        return DocumentVerificationContract::normalize($config,'webservice');
    }
    public static function preset(string $kind, string $service): array
    {
        $request=$kind==='requests';
        if(!in_array($kind,['requests','requisitions'],true))throw new \InvalidArgumentException('Processo não suportado pelo modelo Senior.');
        return DocumentVerificationContract::normalize([
            'enabled'=>true,'service_id'=>$service,'operation'=>$request?'buscarPendentes_3':'buscar',
            'parameters'=>['parameters'=>[]],'rows_path'=>$request?'result.solicitacao':'result.requisicao',
            'error_path'=>'result.erroExecucao','success_path'=>'result.codigoResultado','success_value'=>'1',
            'page_param'=>'parameters.indicePagina','size_param'=>'parameters.limitePagina','page_mode'=>'senior_range','page_size'=>100,
            'receipt_path'=>$request?'result.retornoSolicitacao':'result.retorno','receipt_mapping'=>['number'=>$request?'numSol':'numEme'],
            'keys'=>[
                ['source'=>'data.company_code','request'=>'','response'=>'codigoEmpresa','type'=>'number'],
                ['source'=>'data.branch_code','request'=>'','response'=>'codigoFilial','type'=>'number'],
                ['source'=>'receipt.number','request'=>'','response'=>$request?'numero':'numeroRequisicao','type'=>'number'],
            ],
        ],'webservice');
    }
}
