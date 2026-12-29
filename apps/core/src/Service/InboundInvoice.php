<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\ErpConnection;
use App\Service\Finance\PayableContract;

/** Only authorized NF-e envelopes belonging to the logged branch can enter the queue. */
final class InboundInvoice
{
    public static function parse(string $xml,string $cnpj,string $environment): array
    {
        if (strlen($xml)>2097152 || !$xml || str_contains($xml,"\0") || !preg_match('//u',$xml) ||
            preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) throw new \InvalidArgumentException('Use o XML autorizado da NF-e em UTF-8, até 2 MB.');
        $dom=new \DOMDocument();
        if (!@$dom->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)) throw new \InvalidArgumentException('XML inválido.');
        $xp=new \DOMXPath($dom);
        $xp->registerNamespace('n','http://www.portalfiscal.inf.br/nfe');
        $text=static fn(string $path)=>trim($xp->evaluate("string($path)"));
        $inf='/n:nfeProc/n:NFe/n:infNFe';
        $prot='/n:nfeProc/n:protNFe/n:infProt';
        $key=$text($prot.'/n:chNFe');
        if ($xp->evaluate("count($inf)")!==1.0 || !preg_match('/^\d{44}$/D',$key) ||
            $text($inf.'/@Id')!=='NFe'.$key || !in_array($text($prot.'/n:cStat'),['100','150'],true) ||
            $text($inf.'/n:ide/n:mod')!=='55' || $text($inf.'/n:emit/n:CNPJ')!==substr($key,6,14) ||
            (int)$text($inf.'/n:ide/n:nNF')!==(int)substr($key,25,9)) throw new \InvalidArgumentException('Confira a chave, a autorização e o modelo 55 da NF-e.');
        $taxId=preg_replace('/\D/','',$cnpj);
        if (strlen($taxId)!==14 || $text($inf.'/n:dest/n:CNPJ')!==$taxId) throw new \InvalidArgumentException('O destinatário da NF-e deve ser o CNPJ da filial ativa.');
        $expected=match($environment){'Produção'=>'1','Homologação'=>'2',default=>''};
        if (!$expected || $text($inf.'/n:ide/n:tpAmb')!==$expected || $text($prot.'/n:tpAmb')!==$expected) throw new \InvalidArgumentException('Ambiente da nota incompatível com a conexão ativa.');
        $items=[];$orders=[];
        foreach($xp->query($inf.'/n:det/n:prod') as $node) {
            $item=[];
            foreach(['cProd','xProd','uCom','qCom','vUnCom','vProd','xPed','nItemPed','CFOP','NCM'] as $field) $item[$field]=trim($xp->evaluate('string(n:'.$field.')',$node));
            if ($item['xPed']) $orders[]=$item['xPed'];
            $items[]=$item;
        }
        $amount=$text($inf.'/n:total/n:ICMSTot/n:vNF');
        if (!$items || !is_numeric($amount) || (float)$amount<=0) throw new \InvalidArgumentException('Faltam itens ou o valor da NF.');
        return ['key'=>$key,'number'=>$text($inf.'/n:ide/n:nNF'),'series'=>$text($inf.'/n:ide/n:serie'),
            'supplier'=>$text($inf.'/n:emit/n:xNome'),'tax_id'=>$text($inf.'/n:emit/n:CNPJ'),'total'=>$amount,
            'issued'=>substr($text($inf.'/n:ide/n:dhEmi'),0,10),'orders'=>array_values(array_unique($orders)),'items'=>$items];
    }
}
