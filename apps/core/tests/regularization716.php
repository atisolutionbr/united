<?php
declare(strict_types=1);
use App\Service\{ElectronicInbox,InvoiceComparison};
require __DIR__.'/../src/Service/ElectronicInbox.php';
require __DIR__.'/../src/Service/InvoiceComparison.php';
function verify716($ok,$name){if(!$ok)throw new RuntimeException($name);}
$header=['CHVNEL'=>str_repeat('7',50),'CODEDC'=>'NFS','VLRLIQ'=>'12,50','NUMNFC'=>'29','date'=>'09/12/2026','supplier'=>'Test','CGCFOR'=>'01234567890123'];
$line=['CHVNEL'=>$header['CHVNEL'],'SEQISC'=>1,'CODSER'=>'','CPLISC'=>'Test','QTDREC'=>'1','PREUNI'=>'12,5','VLRBRU'=>'12,50','NUMOCP'=>'345'];
$d=ElectronicInbox::invoice($header,[$line],'hml');
verify716($d['key']===$header['CHVNEL'] && $d['issued']==='2026-12-09' && $d['orders']===[345],'source');
$orders=[['NUMOCP'=>345,'SITOCP'=>1,'CGCCPF'=>'1234567890123','lines'=>[['code'=>'A','type'=>'service','SEQISO'=>2,'description'=>'Test','QTDABE'=>1,'PREUNI'=>'12.50','VLRLIQ'=>'12.50','UNIMED'=>'HR']]]];
verify716(InvoiceComparison::differences($d,$orders),'missing association');
$d=InvoiceComparison::associate($d,$orders,['345-service-2']);
verify716(!InvoiceComparison::differences($d,$orders),'selected');
$orders[0]['lines'][0]['PREUNI']='13.00';
verify716(InvoiceComparison::differences($d,$orders),'price');
$orders[0]['CGCCPF']='999';
try{InvoiceComparison::associate($d,$orders,['345-service-2']);throw new RuntimeException('supplier');}catch(InvalidArgumentException){}
$line['CHVNEL']='1';
try{ElectronicInbox::invoice($header,[$line],'hml');throw new RuntimeException('key');}catch(InvalidArgumentException){}
verify716(str_contains(ElectronicInbox::failure(new RuntimeException('LDAP')),'autenticação'),'LDAP');
verify716(str_contains(ElectronicInbox::failure(new RuntimeException('Connection timeout')),'WSDL'),'timeout');
echo "REGULARIZATION_716_OK\n";
