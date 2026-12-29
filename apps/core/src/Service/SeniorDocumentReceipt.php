<?php
namespace App\Service;

final class SeniorDocumentReceipt
{
    public static function diagnostic(array $response):string
    {
        $messages=[];$visit=function(array $node)use(&$visit,&$messages):void{
            foreach($node as $key=>$value){
                if(is_array($value))$visit($value);
                elseif(in_array($key,['erroExecucao','mensagemRetorno','msgRet','mensagemErro','msgErr','retorno'],true)&&is_string($value)&&trim($value)!=='')$messages[]=mb_substr(trim(strip_tags($value)),0,1000);
            }
        };$visit($response);return mb_substr(implode(' · ',array_unique($messages)),0,2000);
    }
    public static function solicitation(array $response): string
    {
        $result = $response['result'] ?? $response;
        $rows = $result['retornoSolicitacao'] ?? [];
        if (!is_array($rows) || !$rows || (string) ($result['tipoRetorno'] ?? '') !== '1') {
            throw new \RuntimeException('O Senior nao confirmou a solicitacao. Confira o retorno no ERP antes de reenviar.');
        }
        if (!array_is_list($rows)) $rows = [$rows];
        $numbers = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['tipRet'] ?? '') !== '1' || (int) ($row['numSol'] ?? 0) <= 0) {
                throw new \RuntimeException('O Senior nao confirmou todos os itens. Confira o ERP para evitar duplicidade.');
            }
            $numbers[] = (string) $row['numSol'];
        }
        return 'Senior confirmou a solicitacao: '.implode(', ', array_unique($numbers)).'.';
    }
    public static function reservedRequisition(array $response): string
    {
        $result = $response['result'] ?? $response;
        $errors = $result['erros'] ?? [];
        if (!is_array($errors)) throw new \RuntimeException('Retorno de erros inválido do Senior. Confira o ERP.');
        if ($errors && !array_is_list($errors)) $errors = [$errors];
        foreach ($errors as $error) {
            if (!is_array($error) || trim((string) ($error['msgErr'] ?? '')) !== '') {
                throw new \RuntimeException('O Senior recusou um item. Confira o ERP antes de reenviar.');
            }
        }
        if (!empty($result['erroExecucao']) || (string) ($result['tipoRetorno'] ?? '') !== '0'
            || !ctype_digit((string) ($result['numEme'] ?? '')) || (int) $result['numEme'] <= 0) {
            throw new \RuntimeException('O Senior não confirmou a requisição. Confira o retorno antes de reenviar.');
        }
        return 'Senior confirmou a requisição: '.$result['numEme'].'.';
    }

    public static function requisition(array $response): string
    {
        $result=$response['result']??$response;
        $rows=$result['retorno']??[];
        if(!empty($result['erroExecucao'])||!is_array($rows)||!$rows)throw new \RuntimeException('O Senior nao confirmou a requisicao. Confira o retorno antes de reenviar.');
        if(!array_is_list($rows))$rows=[$rows];
        $numbers=[];
        foreach($rows as $row){
            if((int)($row['numEme']??0)<=0)throw new \RuntimeException('O Senior não retornou o número da requisição. Confira antes de reenviar.');
            $numbers[]=(string)$row['numEme'];
            if((string)($row['tipoRetorno']??'')!=='0')throw new \RuntimeException('O Senior recusou a requisicao.');
            $items=$row['itensRetorno']??[];
            if(!is_array($items)||!$items)throw new \RuntimeException('O Senior nao confirmou os itens da requisicao.');
            if(!array_is_list($items))$items=[$items];
            foreach($items as $item){
                // The original operation has no item-level tpRetorno in its WSDL.
                // It still must return a positive document number and an identified item.
                $legacy=!array_key_exists('tpRetorno',$item)&&(int)($row['numEme']??0)>0&&(!empty($item['codPro'])||!empty($item['codSer']));
                if(!$legacy&&(string)($item['tpRetorno']??'')!=='0')throw new \RuntimeException('O Senior recusou um item da requisicao. Confira o ERP antes de reenviar.');
            }
        }
        return 'Senior confirmou a requisição: '.implode(', ',array_unique($numbers)).'.';
    }

    public static function order(array $response): string
    {
        $result=$response['result']??$response;$rows=$result['dadosRetorno']??[];
        if(!empty($result['erroExecucao'])||(string)($result['tipoRetorno']??'')!=='0'||!is_array($rows)||!$rows)throw new \RuntimeException('O Senior nao confirmou a ordem. Confira o ERP antes de reenviar.');
        if(!array_is_list($rows))$rows=[$rows];$numbers=[];
        foreach($rows as $row){if((int)($row['numOcp']??0)<=0)throw new \RuntimeException('O Senior nao retornou o numero da ordem.');$numbers[]=$row['numOcp'];}
        return 'Senior confirmou a ordem: '.implode(', ',array_unique($numbers)).'.';
    }
}
