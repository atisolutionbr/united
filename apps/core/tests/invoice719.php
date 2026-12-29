<?php
declare(strict_types=1);
use App\Service\{InvoiceOrigin,EdocsDownload};
require __DIR__.'/../src/Service/InvoiceOrigin.php';
require __DIR__.'/../src/Service/EdocsDownload.php';
function check719(bool $ok):void {if (!$ok) throw new RuntimeException('Falha na regra de recebimento');}
function rejects719(callable $fn):void {try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('Valor indevido aceito');}
$key='3524011234567800019055001000000001100000000';
$sum=0;foreach(str_split(strrev($key)) as $n=>$digit)$sum+=(int)$digit*(2+$n%8);
$key.=(11-$sum%11)%10;
$cnpj='12345678000199';
$x=['key'=>$key,'recipient'=>$cnpj,'issued'=>'2024-01-10','total'=>'11,60','supplier'=>'Fornecedor teste','lines'=>[['cProd'=>'ABC','xProd'=>'Item','qCom'=>'2','vUnCom'=>'5,80','uCom'=>'UN']]];
$d=InvoiceOrigin::manual($x,$cnpj);
check719($d['number']==='1' && $d['series']==='001' && $d['items'][0]['vProd']==='11.60' && InvoiceOrigin::eligible($d));
check719(!InvoiceOrigin::eligible($d+['order'=>1]) && !InvoiceOrigin::eligible($d+['checked_orders'=>[12]]));
check719(!InvoiceOrigin::eligible(InvoiceOrigin::manual($x+['order'=>'123'],$cnpj)));
check719(InvoiceOrigin::lines($d)[0]['code']==='' && InvoiceOrigin::lines($d+['electronic'=>true])[0]['code']==='ABC');
foreach (['total'=>'23','recipient'=>'000','key'=>'1','issued'=>'2023-01-01','lines'=>[]] as $k=>$v) rejects719(fn()=>InvoiceOrigin::manual(array_replace($x,[$k=>$v]),$cnpj));
$a=EdocsDownload::arguments('BaixarXmlv2',$key,$cnpj);
check719(!$a['marcarRetorno'] && !$a['gerarManifestacao'] && $a['tipoProcessamento']===2);
check719(!EdocsDownload::arguments('BaixarXmlManifestacao',$key,$cnpj)['marcarRetorno']);
check719(EdocsDownload::arguments('BaixarPdf',$key,$cnpj)['chave']===$key);
rejects719(fn()=>EdocsDownload::arguments('Receber',$key,$cnpj));
echo "INVOICE_719_OK\n";
