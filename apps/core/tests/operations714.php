<?php
use App\Service\{InvoiceComparison,PurchasingCatalog};
require_once __DIR__.'/../src/Service/InvoiceComparison.php';
require_once __DIR__.'/../src/Service/PurchasingCatalog.php';
require_once __DIR__.'/../src/Service/MeaningfulObservation.php';
function check714(bool $ok,string $what): void {if (!$ok) throw new RuntimeException($what);}
$invoice=['tax_id'=>'01234567890123','items'=>[['cProd'=>'A','qCom'=>'2.00','vUnCom'=>'1.5','vProd'=>'3.00','uCom'=>'UN']]];
$orders=[['NUMOCP'=>5,'SITOCP'=>1,'CGCCPF'=>'1234567890123','lines'=>[['code'=>'A','QTDABE'=>'2','PREUNI'=>'1,500','VLRLIQ'=>3,'UNIMED'=>'UN']]]];
check714(!InvoiceComparison::differences($invoice,$orders),'equal');
foreach (['QTDABE','PREUNI','VLRLIQ','UNIMED','code'] as $field) {
 $bad=$orders;$bad[0]['lines'][0][$field]='10';
 check714((bool)InvoiceComparison::differences($invoice,$bad),$field);
}
foreach ([3,4,5,9,null] as $state) {
 $bad=$orders;$bad[0]['SITOCP']=$state;
 check714((bool)InvoiceComparison::differences($invoice,$bad),'closed order');
}
$bad=$orders;$bad[0]['CGCCPF']='9';
check714((bool)InvoiceComparison::differences($invoice,$bad),'different companies');
check714((bool)InvoiceComparison::differences($invoice,[$orders[0],$orders[0]]),'duplicate');
$two=$invoice;$two['items'][]=$invoice['items'][0];$second=$orders[0];$second['NUMOCP']=6;
check714(!InvoiceComparison::differences($two,[$orders[0],$second]),'two orders');
$items=PurchasingCatalog::validateItems([['code'=>'A','quantity'=>'1','unit'=>'UN','notes'=>'Proteção para manutenção dos motores'],['type'=>'service','code'=>'B','unit'=>'H','quantity'=>2,'notes'=>'Instalação do equipamento na oficina']], 'requests');
check714($items[0]['estimated_unit_price']==1,'price');
check714(PurchasingCatalog::justification($items)===implode(' · ',array_column($items,'notes')),'notes');
echo "OPERATIONS_714_OK\n";
