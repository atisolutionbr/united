<?php
namespace App\Service;

/** GetDBInfo accepts SQLSenior2. Build SELECT and bound XML parameters only. */
final class SeniorDatabaseRead
{
    public static function identifier(string $name): string
    {
        if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$name))throw new \InvalidArgumentException('Tabela ou coluna da consulta Senior inválida.');
        return $name;
    }

    public static function parameters(string $table,array $expected,array $columns=[],bool $count=false):array
    {
        self::identifier($table);
        if(!$expected)throw new \InvalidArgumentException('A consulta exige as chaves do documento.');
        $xml=new \DOMDocument('1.0','UTF-8');$root=$xml->appendChild($xml->createElement('params'));$where=[];
        foreach($expected as $index=>$key){
            $column=self::identifier($key['response']);$name='p'.$index;$value=(string)$key['value'];
            $type=($key['type']??'')==='number'?'Integer':'String';
            if($type==='Integer'&&!preg_match('/^[0-9]+$/D',$value))throw new \InvalidArgumentException('Código numérico inválido na consulta Senior.');
            $where[]=$column.'=:'.$name;$node=$root->appendChild($xml->createElement('param'));
            foreach(['name'=>$name,'type'=>$type,'value'=>$value] as $field=>$content){$child=$node->appendChild($xml->createElement($field));$child->appendChild($xml->createTextNode($content));}
        }
        $columns=array_values(array_unique([...array_column($expected,'response'),...$columns]));
        $projection=$count?'COUNT(*) AS TOTAL':implode(',',array_map(self::identifier(...),$columns));
        return ['parameters'=>['pmSQL'=>'SELECT '.$projection.' FROM '.$table.' WHERE '.implode(' AND ',$where),'pmParams'=>$xml->saveXML()]];
    }

    public static function rows(array $response):array
    {
        $body=$response['result']??$response;
        if(!empty($body['erroExecucao']))throw new \InvalidArgumentException(SeniorReadError::message($body));
        $encoded=$body['pmReturnGetDBInfo']??null;
        if(!is_string($encoded)||$encoded===''||strlen($encoded)>12_000_000)throw new \RuntimeException('Retorno da consulta Senior ausente ou inválido.');
        $text=str_starts_with(ltrim($encoded),'<')?$encoded:base64_decode($encoded,true);
        if($text===false||preg_match('/<!DOCTYPE|<!ENTITY/i',$text))throw new \RuntimeException('XML da consulta Senior inválido.');
        $xml=new \DOMDocument();$before=libxml_use_internal_errors(true);
        try{$ok=$xml->loadXML($text,LIBXML_NONET|LIBXML_NOBLANKS);}finally{libxml_clear_errors();libxml_use_internal_errors($before);}
        if(!$ok||strtolower($xml->documentElement?->tagName??'')!=='table')throw new \RuntimeException('Coleção da consulta Senior inválida.');
        $rows=[];
        foreach($xml->documentElement->childNodes as $line){
            if(!$line instanceof \DOMElement||strtolower($line->tagName)!=='line')throw new \RuntimeException('Linha da consulta Senior inválida.');
            $row=[];foreach($line->childNodes as $field){if(!$field instanceof \DOMElement)continue;$row[strtoupper($field->tagName)]=trim($field->textContent);}
            $rows[]=$row;
        }
        return $rows;
    }
}
