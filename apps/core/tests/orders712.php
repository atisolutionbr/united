<?php
declare(strict_types=1);
use App\Service\PurchaseOrderFeed as Feed;
require_once dirname(__DIR__).'/src/Service/PurchaseOrderFeed.php';
function check712(bool $ok):void {
    if (!$ok) throw new RuntimeException('Falha na conferência da ordem 712');
}
$key=str_repeat('b',48);
check712(Feed::marker($key)===Feed::marker($key) && Feed::marker($key)!==Feed::marker('other'));
$headers=[['NUMOCP'=>'485','CODFOR'=>'12473','CODEMP'=>'10','CODFIL'=>'1']];
$product=['code'=>'10030093','derivation'=>'44','type'=>'product','quantity'=>'1','estimated_unit_price'=>'150'];
$service=['code'=>'ABC','type'=>'service','quantity'=>2,'estimated_unit_price'=>'10.05'];
$d=['company_code'=>10,'branch_code'=>1,'supplier_code'=>12473,'items'=>[$product,$service]];
check712(Feed::matchesOrder($d,$headers,[$service,$product])==='485');
foreach([[],array_merge($headers,$headers),[['CODFIL'=>'11']+$headers[0]],[['CODFOR'=>'2']+$headers[0]],[['CODEMP'=>'3']+$headers[0]]] as $invalid)
    check712(Feed::matchesOrder($d,$invalid,$d['items'])===null);
foreach(['code'=>'9','derivation'=>'43','quantity'=>2,'estimated_unit_price'=>153,'type'=>'service'] as $k=>$v)
    check712(Feed::matchesOrder($d,$headers,[[$k=>$v]+$product,$service])===null);
check712(Feed::matchesOrder($d,$headers,[$product])===null);
check712(Feed::matchesOrder($d,$headers,[$product,$service,$product])===null);
echo "ORDERS_712_OK\n";
