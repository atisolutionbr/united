<?php
declare(strict_types=1);
use App\Service\{InboundInvoice,SeniorSupply,DocumentUpload,MeaningfulObservation,PurchasingCatalog};
use Symfony\Component\HttpFoundation\File\UploadedFile;
require dirname(__DIR__).'/vendor/autoload.php';

function verify708(bool $ok): void {if (!$ok) throw new RuntimeException('Falha no contrato 708');}
function refuses708(callable $test): void {
    try {$test();} catch (RuntimeException|InvalidArgumentException) {return;}
    throw new RuntimeException('Entrada incorreta aceita');
}
MeaningfulObservation::validate('Manutenção do estoque');
refuses708(fn()=>MeaningfulObservation::validate('Texto muito curto'));
refuses708(fn()=>MeaningfulObservation::validate(str_repeat('.',21)));
$key='352612'.'12345678000190'.'55001'.'000000123'.'1234567890';
$tax='45678901000122';
$xml=<<<XML
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
<NFe><infNFe Id="NFe$key"><ide><mod>55</mod><nNF>123</nNF><tpAmb>2</tpAmb><serie>1</serie></ide>
<emit><CNPJ>12345678000190</CNPJ></emit><dest><CNPJ>$tax</CNPJ></dest>
<det><prod><cProd>F1</cProd><qCom>1</qCom><xPed>901</xPed></prod></det>
<total><ICMSTot><vNF>10.00</vNF></ICMSTot></total></infNFe></NFe>
<protNFe><infProt><tpAmb>2</tpAmb><chNFe>$key</chNFe><cStat>100</cStat></infProt></protNFe></nfeProc>
XML;
$nf=InboundInvoice::parse($xml,$tax,'Homologação');
verify708($nf['key']===$key && $nf['orders'][0]==='901');
refuses708(fn()=>InboundInvoice::parse($xml,$tax,'Produção'));
refuses708(fn()=>InboundInvoice::parse($xml,'99999999000199','Homologação'));
refuses708(fn()=>InboundInvoice::parse('<!DOCTYPE x>'.$xml,$tax,'Homologação'));
$p=['codEmp'=>10,'codFil'=>1,'numNfc'=>[['numNfc'=>123]]];
$row=['codEmp'=>10,'codFil'=>1,'numNfc'=>123,'sitNfc'=>'2','chvNel'=>$key];
verify708(SeniorSupply::matchInvoice(['notaFiscal'=>$row],$p,$key)['label']==='Fechada');
foreach (['codFil'=>5,'codEmp'=>9,'numNfc'=>122,'chvNel'=>'other'] as $f=>$v)
    verify708(SeniorSupply::matchInvoice(['notaFiscal'=>[[$f=>$v]+$row]],$p,$key)===null);
$payload=['company_code'=>10,'branch_code'=>1,'external_identifier'=>'test'];
$oc=['codEmp'=>10,'codFil'=>1,'numOcp'=>901,'tipRet'=>1];
verify708(SeniorSupply::orderNumber(['tipoRetorno'=>0,'dadosRetorno'=>$oc],$payload)==='901');
foreach ([[$oc,$oc],['codFil'=>5]+$oc,['ideExt'=>'other']+$oc,['tipRet'=>2]+$oc] as $bad)
    refuses708(fn()=>SeniorSupply::orderNumber(['tipoRetorno'=>0,'dadosRetorno'=>$bad],$payload));
$temp=tempnam(sys_get_temp_dir(),'attach');
try {
    $file=new UploadedFile($temp,'test.pdf',null,null,true);
    file_put_contents($temp,"%PDF-1.4\n%%EOF");
    verify708(DocumentUpload::read($file)['mime']==='application/pdf');
    file_put_contents($temp,'<html>bad</html>');
    refuses708(fn()=>DocumentUpload::read($file));
} finally {unlink($temp);}
verify708(str_contains(SeniorSupply::refusal(['erros'=>['mensagemErro'=>'Integração do tipo de informação "64" está inativa.']]),'64'));
verify708(str_contains(SeniorSupply::refusal(['erroExecucao'=>'LDAP: credenciais inválidas.']),'autenticação recusada'));
verify708(SeniorSupply::refusal(['tipoRetorno'=>0,'erros'=>[]])===null);
$item=['type'=>'product','code'=>'P-1','description'=>'Item de teste','unit'=>'UN','quantity'=>1,'priority'=>'4','notes'=>'Aplicação do item no processo de teste do portal KFlow360.'];
$validated=PurchasingCatalog::validateItems([$item],'requests');
verify708($validated[0]['priority']==='4');
$item['priority']='9';
refuses708(fn()=>PurchasingCatalog::validateItems([$item],'requests'));
echo "SUPPLY_708_OK\n";
