<?php
declare(strict_types=1);
use App\Service\{ElectronicInbox,InvoiceComparison};
require __DIR__.'/../src/Service/ElectronicInbox.php';
require __DIR__.'/../src/Service/InvoiceComparison.php';
function assert717(bool $ok,string $msg):void {if (!$ok) throw new RuntimeException($msg);}
$key=str_repeat('3',44);
$entry=['NUMNFC'=>'123','SITNFC'=>'2','CHVNEL'=>$key];
assert717(ElectronicInbox::entry([],$key)===null,'missing');
assert717(ElectronicInbox::entry([$entry],$key)['label']==='Fechada','posted');
foreach ([[$entry,$entry],[array_replace($entry,['CHVNEL'=>'different'])]] as $rows) {
    try { ElectronicInbox::entry($rows,$key); } catch (RuntimeException) { continue; }
    throw new RuntimeException('ambiguous');
}
$tax=['CODSTR'=>'060','CODCLF'=>'ABC','VLRICM'=>'0','CODDER'=>''];
$d=['tax_id'=>'12345678901234','items'=>[['cProd'=>'A','taxFields'=>$tax,'uCom'=>'UN','qCom'=>'5','vUnCom'=>'512.5','vProd'=>'2562.50']]];
$o=[['NUMOCP'=>3,'SITOCP'=>1,'CGCCPF'=>$d['tax_id'],'lines'=>[['type'=>'product','code'=>'A','description'=>'Item','SEQIPO'=>1,'CODCCU'=>'17','UNIMED'=>'UN','QTDABE'=>5,'PREUNI'=>'512,50','VLRLIQ'=>'2562,5']+$tax]]];
assert717(!InvoiceComparison::differences($d,$o),'match');
$d=InvoiceComparison::associate($d,$o,['3-product-1']);
assert717($d['items'][0]['center']==='17','center');
foreach (['CODSTR'=>'000','CODCLF'=>'DEF','VLRICM'=>'461,25','CODDER'=>'01'] as $field=>$value) {
    $bad=$o;$bad[0]['lines'][0][$field]=$value;
    assert717((bool)InvoiceComparison::differences($d,$bad),$field);
}
echo "INVOICE_717_OK\n";
