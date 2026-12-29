<?php
use App\Service\PortalApproval;
require_once __DIR__.'/../src/Service/PortalApproval.php';
require_once __DIR__.'/../src/Service/PurchasingCatalog.php';
function verify713(bool $ok): void {
    if (!$ok) throw new RuntimeException('Política de solicitação inválida');
}
$binding = ['id'=>9,'config'=>['purpose'=>'create','method'=>'webservice','preset'=>'senior-gerar-solicitacao']];
foreach (['WLM','SUPER'] as $company) {
    verify713(PortalApproval::directBinding($company,'requests',[$binding])===9);
    verify713(PortalApproval::directBinding($company,'requests',[$binding,$binding])===null);
    verify713(PortalApproval::directBinding($company,'requests',[])===null);
    foreach (['purchase-orders','requisitions','product-needs'] as $kind) {
        verify713(PortalApproval::directBinding($company,$kind,[$binding])===null);
    }
}
$req=$binding;
$req['config']['preset']='senior-requisicao-agrupada';
foreach (['WLM','SUPER'] as $company) {
    verify713(PortalApproval::directBinding($company,'requisitions',[$req])===9);
    verify713(PortalApproval::directBinding($company,'requisitions',[$req,$req])===null);
    verify713(PortalApproval::directBinding($company,'purchase-orders',[$req])===null);
}
verify713(PortalApproval::directBinding('OTHER','requisitions',[$req])===null);
verify713(App\Service\PurchasingCatalog::requiresLocalReview('requisitions',['new_product'=>1]));
verify713(PortalApproval::directBinding('WLM','requests',[$req])===null);
verify713(PortalApproval::directBinding('OTHER','requests',[$binding])===null);
$binding['config']['purpose']='query';
verify713(PortalApproval::directBinding('WLM','requests',[$binding])===null);
verify713(App\Service\PurchasingCatalog::requiresLocalReview('requests',['new_product'=>1]));
$doc=PortalApproval::directRequest(['quantity'=>1]);
verify713(PortalApproval::status($doc)['approved']);
$doc['quantity']=2;
verify713(!PortalApproval::status($doc)['approved']);
echo "713 OK\n";
