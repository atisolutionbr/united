<?php
declare(strict_types=1);
namespace App\Service;

final class InvoiceOrigin
{
    public static function manual(array $input,string $recipient): array
    {
        $get=static fn($key)=>is_string($input[$key]??null)?trim($input[$key]):'';
        $key=preg_replace('/\s/','',$get('key'));
        if (!preg_match('/^\d{44}$/D',$key) || substr($key,20,2)!=='55' || !(int)substr($key,25,9))
            throw new \InvalidArgumentException('Informe a chave de 44 dígitos da NF-e modelo 55.');
        $sum=0;
        for ($i=42;$i>=0;--$i) $sum+=(int)$key[$i]*(2+(42-$i)%8);
        if ((11-$sum%11)%10!==(int)$key[43]) throw new \InvalidArgumentException('Dígito verificador da chave inválido.');
        if (!$recipient || preg_replace('/\D/','',$recipient)!==preg_replace('/\D/','',$get('recipient')))
            throw new \InvalidArgumentException('O CNPJ de destino deve ser o da filial ativa.');
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$get('issued'));
        if (!$date || $date->format('Y-m-d')!==$get('issued') || $date->format('ym')!==substr($key,2,4) || $date>new \DateTimeImmutable('today'))
            throw new \InvalidArgumentException('Confira a emissão no DANFE e o mês indicado pela chave.');
        $supplier=$get('supplier');
        if ($supplier==='' || mb_strlen($supplier)>160) throw new \InvalidArgumentException('Informe o fornecedor do DANFE.');
        $amount=str_replace(',','.',$get('total'));
        $lines=$input['lines']??null;
        if (!is_array($lines) || !$lines || count($lines)>100 || !preg_match('/^\d{1,10}(\.\d{1,2})?$/D',$amount) || (float)$amount<=0)
            throw new \InvalidArgumentException('Informe o total da nota e de 1 a 100 itens.');
        $items=[];$sum=0;
        foreach ($lines as $line) {
            if (!is_array($line) || array_filter($line,fn($v)=>!is_string($v))) throw new \InvalidArgumentException('Item inválido.');
            $item=[];
            foreach (['cProd'=>40,'xProd'=>250,'uCom'=>12,'qCom'=>16,'vUnCom'=>18] as $field=>$size) {
                $v=trim($line[$field]??'');
                if (!$v || mb_strlen($v)>$size) throw new \InvalidArgumentException('Preencha código, descrição, unidade, quantidade e preço de cada item.');
                if (in_array($field,['qCom','vUnCom'],true)) {
                    $v=str_replace(',','.',$v);
                    if (!preg_match('/^\d{1,10}(\.\d{1,6})?$/D',$v) || (float)$v<=0) throw new \InvalidArgumentException('Confira quantidade e preço de cada item.');
                }
                $item[$field]=$v;
            }
            $cents=round((float)$item['qCom']*(float)$item['vUnCom']*100);
            $sum+=$cents;
            $items[]=$item+['vProd'=>number_format($cents/100,2,'.',''),'xPed'=>'','nItemPed'=>'','CFOP'=>'','NCM'=>''];
        }
        if ($sum!=round((float)$amount*100)) throw new \InvalidArgumentException('A soma dos itens difere do total. Confira valores ou importe o XML com os ajustes da nota.');
        $oc=$get('order');
        if ($oc!=='' && !preg_match('/^[1-9]\d{0,8}$/D',$oc)) throw new \InvalidArgumentException('Confira o número da OC.');
        return ['key'=>$key,'tax_id'=>substr($key,6,14),'number'=>(string)(int)substr($key,25,9),'series'=>substr($key,22,3),
            'issued'=>$get('issued'),'supplier'=>$supplier,'items'=>$items,'total'=>$amount,'orders'=>$oc!==''?[$oc]:[],'pdf_only'=>true];
    }

    public static function eligible(array $note): bool
    {
        return !empty($note['items']) && empty($note['orders']) && empty($note['checked_orders']) && empty($note['order']) && empty($note['erp']);
    }

    public static function lines(array $note): array
    {
        $items=[];
        foreach ($note['items'] as $n=>$i) {
            $items[]=['sequence'=>$n+1,'code'=>!empty($note['electronic'])?$i['cProd']:'',
                'type'=>$i['type']??'product','description'=>$i['xProd'],'quantity'=>$i['qCom'],
                'unit'=>$i['uCom'],'estimated_unit_price'=>$i['vUnCom'],'cost_center'=>$i['center']??'',
                'derivation'=>$i['taxFields']['CODDER']??'','notes'=>'NF '.$note['number'].' · Item de origem '.$i['cProd'].' · '.$i['xProd']];
        }
        return $items;
    }

    public static function confirmed(array $doc): ?string
    {
        if (($doc['delivery_status']??'')!=='sent' || !preg_match('/^OC ([1-9]\d*)$/D',$doc['receipt']??'',$m)) return null;
        $payload=json_decode($doc['payload'],true);
        return $payload && PortalApproval::status($payload)['approved']?$m[1]:null;
    }
}
