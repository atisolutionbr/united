<?php
declare(strict_types=1);
use App\Service\InvoiceComparison;
require __DIR__.'/invoice717.php';
$bad=$o;
$bad[0]['lines'][0]=array_replace($bad[0]['lines'][0],['CODSTR'=>'000','CODCLF'=>'TNY','VLRICM'=>'461,25']);
$errors=InvoiceComparison::differences($d,$bad);
$cards=InvoiceComparison::guidance($errors);
assert717(array_column($cards,'nf')===['060','ABC','R$ 0,00'],'NF values');
assert717(array_column($cards,'oc')===['000','TNY','R$ 461,25'],'OC values');
assert717(count($errors)===2 && !InvoiceComparison::guidance([]),'keep validation');
echo "INVOICE_718_OK\n";
