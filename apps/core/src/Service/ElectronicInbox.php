<?php
declare(strict_types=1);
namespace App\Service;

final class ElectronicInbox
{
    public static function failure(\Throwable $error): string
    {
        $text=$error->getMessage();
        if (preg_match('/LDAP|credenciais inv|autenticaç|login/i',$text)) return 'O Senior recusou a autenticação. Solicite a verificação da conta de integração desta filial.';
        if (preg_match('/timeout|timed out|WSDL/i',$text)) return 'Não foi possível obter o WSDL do Senior. Confira o acesso da VPS ao servidor e à porta desta empresa.';
        return 'Consulta não concluída no Senior. A lista local permanece disponível.';
    }

    public static function entry(array $rows,string $key): ?array
    {
        if (!$rows) return null;
        $row=reset($rows);
        if (count($rows)!==1 || ($row['CHVNEL']??'')!==$key || (int)($row['NUMNFC']??0)<=0)
            throw new \RuntimeException('Não há uma correspondência única para esta chave.');
        $status=(int)($row['SITNFC']??0);
        $labels=[1=>'Digitada',2=>'Fechada',3=>'Cancelada',4=>'Documento de saída emitido',5=>'Aguardando fechamento',6=>'Aguardando WMS',7=>'Digitada em integração',8=>'Agrupada'];
        return ['number'=>(string)$row['NUMNFC'],'status'=>$status,'label'=>$labels[$status]??'Conferir situação '.$status,'at'=>gmdate('c')];
    }

    public static function invoice(array $header,array $lines,string $scope): array
    {
        $key=$header['CHVNEL']??'';
        if (!preg_match('/^[a-zA-Z0-9.-]{44,80}$/D',$key) || !$lines || !in_array($header['CODEDC'],['55','NFS'],true))
            throw new \InvalidArgumentException('Nota sem chave ou itens válidos na filial.');
        $items=[];$orders=[];
        foreach ($lines as $line) {
            if (($line['CHVNEL']??'')!==$key) throw new \InvalidArgumentException('O item não pertence à nota.');
            $oc=(int)($line['NUMOCP']??0);
            if ($oc>0) $orders[]=$oc;
            $product=isset($line['SEQIPC']);
            $num=static fn($x)=>str_replace(',','.',trim((string)$x));
            $items[]=['cProd'=>trim($line[$product?'CODPRO':'CODSER']??''),'xProd'=>$line[$product?'CPLIPC':'CPLISC']??'',
                'taxFields'=>array_intersect_key($line,array_flip(['CODSTR','CODCLF','VLRICM','CODDER'])),
                'type'=>$product?'product':'service','sequence'=>$line[$product?'SEQIPC':'SEQISC'],
                'uCom'=>$line['UNIMED']??'','qCom'=>$num($line['QTDREC']??''),'vUnCom'=>$num($line['PREUNI']??''),
                'vProd'=>$num($line['VLRBRU']??''),'center'=>$line['CODCCU']??'','xPed'=>$oc?:'','NCM'=>'','CFOP'=>''];
        }
        if ((int)($header['NUMOCP']??0)>0) $orders[]=(int)$header['NUMOCP'];
        $total=str_replace(',','.',$header['VLRLIQ']??'');
        if (!is_numeric($total) || (float)$total<=0) throw new \InvalidArgumentException('Confira o valor da nota no Senior.');
        return ['key'=>$key,'source'=>'Senior · F000INE','scope'=>$scope,'electronic'=>true,'model'=>$header['CODEDC'],
            'number'=>$header['NUMNFC'],'series'=>$header['CODSNF']??'','supplier'=>$header['supplier'],'tax_id'=>$header['CGCFOR'],
            'issued'=>implode('-',array_reverse(explode('/',$header['date']))),'total'=>$total,'orders'=>array_values(array_unique($orders)),
            'items'=>$items,'files'=>[],'senior_state'=>$header['SITNFC']??''];
    }

    public static function page(array $rows,string $query,string $issued,int $page): array
    {
        $q=preg_replace('/[\s.\/-]/','',trim($query));
        $filtered=[];
        foreach ($rows as $row) {
            $date=substr($row['DATEMI']??'',0,10);
            $iso=preg_match('~^\d{2}/\d{2}/\d{4}$~D',$date)?implode('-',array_reverse(explode('/',$date))):$date;
            if ($issued!=='' && $iso!==$issued) continue;
            $tax=str_pad((string)($row['CGCFOR']??''),14,'0',STR_PAD_LEFT);
            if ($q!=='' && !str_contains(implode('|',[$tax,$row['NUMNFC']??'',$row['CHVNEL']??'',$row['NUMOCP']??'']),$q)) continue;
            $row['CGCFOR']=$tax;
            $row['date']=preg_match('/^\d{4}-\d{2}-\d{2}$/D',$iso)?implode('/',array_reverse(explode('-',$iso))):$date;
            $filtered[]=$row;
        }
        $total=count($filtered);
        $pages=max(1,(int)ceil($total/20));
        $page=max(1,min($page,$pages));
        return ['rows'=>array_slice($filtered,($page-1)*20,20),'total'=>$total,'pages'=>$pages,'page'=>$page];
    }
}
