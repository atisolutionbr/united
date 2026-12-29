<?php

declare(strict_types=1);

use App\Entity\{Company,ErpConnection};
use App\Service\Finance\{PayableContract,PayableInput};
use App\Service\ProcessGateway;

$base = dirname(__DIR__);
foreach (['Entity/Company','Entity/ErpConnection','Service/ProcessGateway','Service/Finance/PayableInput','Service/Finance/PayableContract'] as $file) {
    require_once "$base/src/$file.php";
}
function checkFinance(bool $valid, string $reason): void {
    if (!$valid) throw new RuntimeException($reason);
}
function rejectFinance(callable $test): void {
    try { $test(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Validação não bloqueou a entrada inválida.');
}

$scopes = [];
foreach (['WLM'=>36801,'Super'=>36701] as $name=>$port) {
    foreach (['01'=>'Produção','02'=>'Homologação'] as $server=>$label) {
        $c = new ErpConnection((new Company($name.'-1'))->setHoldingName($name),'Senior');
        $settings = ['company_code'=>'10','branch_code'=>'1','environment'=>'PRODUCAO',
            'endpoint'=>"https://scnweb$server.seniorcloud.com.br:$port/g5-senior-services/sapiens_Syncscania"];
        $c->setIsActive(true)->setConnectionMethod('webservice')->setSettingsForMethod('webservice',$settings);
        $ctx = PayableContract::context($c);
        checkFinance($ctx['environment']===$label && str_ends_with($ctx['wsdl'],":$port/g5-senior-services/".PayableContract::SERVICE),'Ambiente ou empresa incorretos');
        checkFinance($settings===$c->getSettingsForMethod('webservice'),'Perfil foi alterado');
        $scopes[] = $ctx['scope'];
        $c->setSettingsForMethod('webservice',['port'=>'9999']+$settings);
        rejectFinance(fn()=>PayableContract::context($c));
    }
}
checkFinance(count(array_unique($scopes))===4,'Ambientes ou empresas misturados');
$input=['issued'=>'2026-12-01','due'=>'2026-12-15','amount'=>'1.234,56','description'=>'Despesa de viagem','reference'=>'a12'];
$data=PayableInput::expense($input,true,'2026-12-13');
checkFinance($data['amount']==='1234.56' && $data['reference']==='A12','Valor ou referência inválida');
foreach (['-1','0,00','1.999','1e3','12,,5','1.000,999'] as $invalid) {
    rejectFinance(fn()=>PayableInput::expense(['amount'=>$invalid]+$input,true,'2026-12-13'));
}
foreach (['2026-02-30','2026-11-11','x'] as $date) rejectFinance(fn()=>PayableInput::expense(['due'=>$date]+$input,true,'2026-12-13'));
$category=['name'=>'Multa','account'=>'123','title_type'=>'TST','transaction_code'=>'00001'];
rejectFinance(fn()=>PayableInput::category(['account'=>'ABC']+$category,true));
$data += PayableInput::category($category,true)+['company'=>'10','branch'=>'1','supplier'=>'17','cost_center'=>'045','entered'=>'2026-12-13','system'=>'KFLOW360'];
$payload=['parameters'=>PayableContract::parameters($data)];
$t=$payload['parameters']['titulos'][0];
checkFinance(count($t)===13 && $t['vlrOri']==='1234,56' && $t['datEnt']==='13/12/2026' && $t['vctOri']==='15/12/2026','Valor ou datas de gravação');
rejectFinance(fn()=>PayableContract::parameters(['supplier'=>'']+$data));
checkFinance($payload['parameters']['sistemaIntegracao']==='KFLOW360' && $t['codCcu']==='045' && $t['ctaFin']==='123' && $t['codFor']==='17' && $t['datEmi']==='01/12/2026' && !isset($t['ctaRed']),'Parâmetros de gravação');
$row=['tipRet'=>0,'codEmp'=>10,'codFil'=>1,'numTit'=>'A12','codTpt'=>'TST','codFor'=>17];
$receipt=fn($result,$status='0')=>PayableContract::receipt(['result'=>['tipoRetorno'=>$status,'resultado'=>$result]],$data)[0];
checkFinance($receipt($row)==='confirmed' && $receipt([$row])==='confirmed','Retorno único');
checkFinance($receipt(['codFil'=>true]+$row)==='review' && $receipt(['tipRet'=>false]+$row)==='review','Tipos inválidos no retorno');
foreach (['codEmp','codFil','numTit','codTpt','codFor','tipRet'] as $key) checkFinance($receipt([$key=>'99']+$row)==='review','Chave divergente aceita');
checkFinance($receipt([$row,$row])==='review' && $receipt([])==='review' && $receipt($row,'-1')==='review','Retorno ambíguo');
checkFinance($receipt(['tipRet'=>-1,'msgRet'=>'Título já existente']+$row)==='review','Duplicidade');
checkFinance($receipt(['tipRet'=>-1,'msgRet'=>'Tipo inválido']+$row)==='failed','Recusa');
foreach (['api','database','webservice'] as $method) {
    $custom=PayableContract::custom($method,['mapping'=>array_combine(array_keys(PayableContract::FIELDS),array_keys(PayableContract::FIELDS)),
        'target'=>$method==='api'?'/titulos':'Titulos','number_path'=>'id','success_path'=>'ok','success_value'=>'true','service_id'=>'saved']);
    checkFinance($custom['method']===$method && count($custom['mapping'])===13,'Mapeamento incompleto');
}
$titleInput=['reference'=>'abc123','document'=>'NF-005','due'=>'2026-12-23','amount'=>'1.204,15',
    'cost_center'=>'arbitrary','issued'=>'2020-01-01','description'=>'arbitrary'];
$title=PayableInput::title($titleInput,true,'2026-12-15');
checkFinance($title['document']==='NF-005' && $title['reference']==='ABC123' && $title['amount']==='1204.15','Documento e número do título são independentes');
checkFinance($title['issued']==='2026-12-15' && !isset($title['cost_center']) && $title['description']==='Documento NF-005','Campos derivados editados pelo cliente');
foreach (['document'=>'  ','due'=>'2026-12-14','reference'=>str_repeat('1',16),'amount'=>'0,00'] as $key=>$invalid) {
    rejectFinance(fn()=>PayableInput::title([$key=>$invalid]+$titleInput,true,'2026-12-15'));
}
$details=PayableInput::payment(['payment_method'=>'pix','pix_key'=>'financeiro@example.test','agency'=>'0001','bank_account'=>'00123-4']);
checkFinance($details['agency']==='0001' && $details['bank_account']==='00123-4' && !isset($details['account']),'Conta bancária não pode substituir a conta financeira.');
checkFinance(PayableInput::payment([])['payment_method']==='','Dados opcionais de pagamento');
rejectFinance(fn()=>PayableInput::payment(['payment_method'=>'invalid']));
rejectFinance(fn()=>PayableInput::payment(['observation'=>str_repeat('x',141)]));
checkFinance(PayableInput::title($titleInput+['observation'=>'Serviços'],true,'2026-12-15')['description']==='Documento NF-005 · Serviços','Observação do título');
echo "OK: WLM e Super x HML/PRD, payload e recibos Senior, categorias, valores, datas, API/BD/WS.\n";
