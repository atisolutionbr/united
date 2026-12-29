<?php
declare(strict_types=1);
use App\Service\PurchaseOrderFeed;
require __DIR__.'/../src/Service/PurchaseOrderFeed.php';
$row=['SEQIPC'=>'1','CODPRO'=>'001','CODDER'=>'1','NUMOCP'=>'0','SITDER'=>'A','SITPRO'=>'A'];
$items=[['code'=>'001','derivation'=>'1']];
PurchaseOrderFeed::checkOriginRows([$row],$items);
foreach ([[],[$row,$row],[['NUMOCP'=>'7']+$row],[['SITPRO'=>'I']+$row],[['SITDER'=>'I']+$row],[['CODDER'=>'2']+$row],[['CODPRO'=>'1']+$row]] as $case) {
    try { PurchaseOrderFeed::checkOriginRows($case,$items); }
    catch (InvalidArgumentException) {continue;}
    throw new RuntimeException('OC indevida');
}
echo 'OC 720 OK'.PHP_EOL;
