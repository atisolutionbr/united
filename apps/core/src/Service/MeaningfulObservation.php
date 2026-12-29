<?php
namespace App\Service;

/** Deterministic quality checks; these do not claim to understand the business meaning of prose. */
final class MeaningfulObservation
{
    public static function validate(string $text):string
    {
        $text=trim(preg_replace('/[\s\p{Cf}]+/u',' ',$text)??'');
        if(mb_strlen($text)<20)throw new \InvalidArgumentException('Descreva a aplicação do item com pelo menos 20 caracteres.');
        $content=mb_strtolower(preg_replace('/[^\pL\pN]/u','',$text)??'');
        if(mb_strlen($content)<15)throw new \InvalidArgumentException('A observação precisa conter pelo menos 15 letras ou números; espaços e pontuação não completam esse mínimo.');
        $lower=mb_strtolower($text);
        preg_match_all('/[\pL\pN]+/u',$lower,$matches);$words=$matches[0];$unique=array_unique($words);
        $letters=preg_split('//u',$content,-1,PREG_SPLIT_NO_EMPTY);$frequency=array_count_values($letters);
        if(count($unique)<3||count($unique)/max(1,count($words))<0.6||max($frequency)/count($letters)>0.45||preg_match('/(.)\1{5,}/u',$content)||preg_match('/\b(?:bla(?:bla)+|blá(?:blá)+|asdf\w*|qwerty\w*|lorem|ipsum)\b|\bbl[aá]\s+bl[aá]/u',$lower))throw new \InvalidArgumentException('Explique a aplicação do item com palavras variadas. Não use letras, frases repetidas ou textos de preenchimento como blablabla.');
        return $text;
    }
}
