<?php
namespace App\Service;

final class InvoiceComparison
{
    private static function number(mixed $value): ?string
    {
        $n=str_replace(',','.',trim((string)$value));
        if (!preg_match('/^\d+(?:\.\d+)?$/D',$n)) return null;
        [$whole,$fraction]=array_pad(explode('.',$n),2,'');
        return (ltrim($whole,'0')?:'0').'.'.rtrim($fraction,'0');
    }

    public static function associate(array $data,array $orders,array $choices): array
    {
        $data['choices']=[];
        foreach ($orders as $order) {
            if (str_pad(preg_replace('/\D/','',(string)($order['CGCCPF']??'')),14,'0',STR_PAD_LEFT)!==$data['tax_id']) continue;
            foreach ($order['lines'] as $line) {
                $key=$order['NUMOCP'].'-'.$line['type'].'-'.($line['SEQIPO']??$line['SEQISO']??'');
                if (empty($line['code'])) continue;
                $data['choices'][$key]=['code'=>$line['code'],'type'=>$line['type'],'unit'=>$line['UNIMED']??'','center'=>$line['CODCCU']??'',
                    'label'=>'OC '.$order['NUMOCP'].' · '.$line['code'].' · '.$line['description'].' · '.($line['UNIMED']??'')];
            }
        }
        foreach ($data['items'] as $i=>&$item) {
            if (isset($item['originalCenter'])) $item['center']=$item['originalCenter'];
            else $item['originalCenter']=$item['center']??'';
            unset($item['mapped']);
            $key=$choices[$i]??'';
            if ($key==='') continue;
            $choice=$data['choices'][$key]??null;
            if (!$choice || (isset($item['type']) && $item['type']!==$choice['type']) ||
                (!empty($data['electronic']) && $item['cProd']!=='' && $item['cProd']!==$choice['code']))
                throw new \InvalidArgumentException('Confira a associação do item '.($i+1).' com a OC selecionada.');
            $item['mapped']=$key;
            if (empty($item['center']) && !empty($choice['center'])) $item['center']=$choice['center'];
        }
        unset($item);
        return $data;
    }

    /** Presentation only. Keep the original errors as the gate, including older records. */
    public static function guidance(array $errors): array
    {
        $tips=[
            'situação tributária'=>'Fiscal · Confira a situação tributária do fornecedor e a regra da operação.',
            'classificação fiscal'=>'Fiscal · Compare a classificação do produto no cadastro com a da nota.',
            'ICMS'=>'Fiscal · Verifique base, alíquota e tratamento do imposto na nota e na ordem.',
            'derivação'=>'Compras · Confirme a variante do produto na ordem e no recebimento.',
            'quantidade em aberto'=>'Recebimento · Confira a quantidade entregue e o saldo da ordem.',
            'preço unitário'=>'Compras · Confira o preço negociado e a unidade de medida.',
            'valor líquido'=>'Compras · Confira descontos, acréscimos e o total da linha.',
        ];
        $rows=[];
        foreach ($errors as $error) {
            if (!preg_match('/^(Item \d+ · .*?) · divergência de (.*)$/u',$error,$parts)) continue;
            preg_match_all('/([^,()]+) \(NF ([^()]+?), OC ([^()]+)\)/u',$parts[2],$matches,PREG_SET_ORDER);
            foreach ($matches as [, $field,$nf,$oc]) {
                $field=trim($field);
                if (!isset($tips[$field])) continue;
                if ($field==='ICMS') {
                    $money=static fn($v)=>preg_match('/^\d+([,.]\d+)?$/D',$v)
                        ? 'R$ '.number_format((float)str_replace(',','.',$v),2,',','.') : $v;
                    $nf=$money($nf); $oc=$money($oc);
                }
                $rows[]=['item'=>$parts[1],'field'=>$field,'nf'=>$nf,'oc'=>$oc,'tip'=>$tips[$field]];
            }
        }
        return $rows;
    }

    public static function differences(array $invoice,array $orders): array
    {
        $errors=[]; $lines=[];
        if (!$orders || empty($invoice['items'])) return ['Informe as ordens e confira os itens.'];
        foreach ($orders as $row) {
            $id=$row['NUMOCP'];
            if (!in_array((int)($row['SITOCP']??0),[1,2,8],true)) $errors[]="OC $id · ordem sem situação aberta confirmada.";
            $tax=preg_replace('/\D/','',(string)($row['CGCCPF']??''));
            if (!$tax || str_pad($tax,14,'0',STR_PAD_LEFT)!==$invoice['tax_id']) $errors[]="OC $id · CNPJ diferente do emitente.";
            if (empty($row['lines'])) $errors[]="OC $id · sem itens para conferir.";
            foreach ($row['lines']??[] as $item) $lines[]=['order'=>$id]+$item;
        }
        foreach ($invoice['items'] as $n=>$item) {
            $caption='Item '.($n+1).' · '.$item['cProd'];
            $found=false;$problems=[];
            foreach ($lines as $k=>$line) {
                $mapped=$item['mapped']??'';
                if ($mapped!=='') {
                    if ($mapped!==$line['order'].'-'.$line['type'].'-'.($line['SEQIPO']??$line['SEQISO']??'')) continue;
                } elseif ($item['cProd']==='' || (string)$line['code']!==(string)$item['cProd']) continue;
                if (isset($item['type']) && $item['type']!==($line['type']??'')) continue;
                $found=true;$problems=[];
                foreach (['qCom'=>['QTDABE','quantidade em aberto'],'vUnCom'=>['PREUNI','preço unitário'],'vProd'=>['VLRLIQ','valor líquido']] as $key=>[$field,$title]) {
                    $expected=self::number($line[$field]??null);
                    if ($expected===null || self::number($item[$key])!==$expected) $problems[]=$title.' (NF '.$item[$key].', OC '.($line[$field]??'ausente').')';
                }
                $unit=$item['uCom']!==''?$item['uCom']:($invoice['choices'][$mapped]['unit']??'');
                if ($unit==='' || strtoupper($unit)!==strtoupper($line['UNIMED']??'')) $problems[]='unidade';
                foreach (['CODSTR'=>'situação tributária','CODCLF'=>'classificação fiscal','VLRICM'=>'ICMS','CODDER'=>'derivação'] as $field=>$label) {
                    if (!array_key_exists($field,$item['taxFields']??[])) continue;
                    $a=trim((string)$item['taxFields'][$field]);
                    $b=trim((string)($line[$field]??''));
                    if ($field==='VLRICM' ? self::number($a)!==self::number($b) : $a!==$b)
                        $problems[]=$label.' (NF '.($a===''?'ausente':$a).', OC '.($b===''?'ausente':$b).')';
                }
                if (!$problems) {unset($lines[$k]);break;}
            }
            if (!$found) $errors[]=$caption.' · código sem correspondência na OC.';
            elseif ($problems) $errors[]=$caption.' · divergência de '.implode(', ',$problems);
        }
        foreach ($lines as $line) $errors[]='OC '.$line['order'].' · item '.$line['code'].' sem correspondência exata.';
        return $errors;
    }
}
