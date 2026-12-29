<?php
namespace App\Service;

/** Resumable, complete-catalog quality metrics; partial values are never totals. */
final class CatalogQuality
{
    public static function consume(array $state, array $page, string $type): array
    {
        if(empty($page['configured'])||!empty($page['error'])||!empty($page['syncFailed'])||!empty($page['pending']))throw new \RuntimeException('A origem nao confirmou a pagina da analise.');
        $state += ['page'=>1,'count'=>0,'seen'=>[],'names'=>[],'similar'=>[],'ncmInvalid'=>0,'missingAddress'=>0,'stale'=>0,'unknownDate'=>0,'started'=>time()];
        $state['available']??=$page['qualityFields']??['duplicates'=>true,'fiscalPending'=>true,'missingAddress'=>true,'stale'=>true];
        if((int)($page['page']??0)!==$state['page'])throw new \RuntimeException('A origem repetiu uma pagina; reinicie a analise.');
        $key=match($type){'products'=>'products','customers'=>'customers',default=>'parties'};
        $rows=$page[$key]??null;if(!is_array($rows))throw new \RuntimeException('Colecao invalida.');
        foreach($rows as $row){
            $code=$row[match($type){'products'=>'CodPro','customers'=>'CodCli',default=>'Code'}]??'';
            if(!is_scalar($code)||trim((string)$code)==='')throw new \RuntimeException('Vincule a chave do cadastro antes de analisar.');
            $id=hash('sha256',(string)($row['CodEmp']??'').'|'.$code);
            if(isset($state['seen'][$id]))throw new \RuntimeException('A origem repetiu uma chave entre paginas.');
            $state['seen'][$id]=true;$state['count']++;
            if($type==='products'){
                $name=trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',mb_strtoupper((string)($row['DesPro']??''))));
                if($name!==''){
                    foreach($state['names'] as $other=>$text){
                        $a=strlen($name);$b=strlen($text);if(200*min($a,$b)/($a+$b)<88)continue;
                        similar_text($name,$text,$score);if($score>=88){$state['similar'][$id]=true;$state['similar'][$other]=true;}
                    }
                    $state['names'][$id]=$name;
                }
                if(!preg_match('/^\d{8}$/D',trim((string)($row['Ncm']??''))))$state['ncmInvalid']++;
            }else{
                $address=$row[$type==='customers'?'EndCli':'Address']??'';if(trim((string)$address)==='')$state['missingAddress']++;
                $date=trim((string)($row[$type==='customers'?'DatAlt':'UpdatedAt']??$row['X_updated_at']??''));
                $stamp=$date!==''?strtotime($date):false;
                if(preg_match('~^\d{2}/\d{2}/\d{4}~',$date)){$parsed=\DateTimeImmutable::createFromFormat('!d/m/Y',substr($date,0,10));$stamp=$parsed&&$parsed->format('d/m/Y')===substr($date,0,10)?$parsed->getTimestamp():false;}
                if($stamp===false||$stamp<=0)$state['unknownDate']++;
                elseif($stamp<strtotime('-365 days',$state['started']))$state['stale']++;
            }
        }
        $perPage=(int)($page['perPage']??10);$known=$page['totalKnown']??true;
        if($known){
            $expected=(int)($page['recordCount']??-1);
            if(isset($state['expected'])&&$state['expected']!==$expected)throw new \RuntimeException('A base mudou durante a analise; reinicie.');
            $state['expected']=$expected;
            if($state['count']>$expected||(!$rows&&$state['count']<$expected))throw new \RuntimeException('A paginacao nao corresponde ao total informado.');
            $done=$state['count']===$expected;
        }else $done=count($rows)<$perPage;
        if($done){
            $state['complete']=true;$state['metrics']=$type==='products'?['duplicates'=>count($state['similar']),'fiscalPending'=>$state['ncmInvalid']]:['missingAddress'=>$state['missingAddress'],'stale'=>$state['unknownDate']===0?$state['stale']:null,'unknownDate'=>$state['unknownDate']];
            foreach($state['metrics'] as $metric=>$value)if(array_key_exists($metric,$state['available'])&&!$state['available'][$metric])$state['metrics'][$metric]=null;
            unset($state['seen'],$state['names'],$state['similar']);
        }else $state['page']++;
        return $state;
    }
}
