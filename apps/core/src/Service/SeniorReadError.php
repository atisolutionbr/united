<?php
namespace App\Service;

/** Business errors are returned with HTTP 200 by Senior and must stay visible. */
final class SeniorReadError
{
    public static function message(array $body): string
    {
        $messages=[];
        if(is_string($body['erroExecucao']??null)&&trim($body['erroExecucao'])!=='')$messages[]=$body['erroExecucao'];
        $errors=$body['erros']??[];
        if(is_array($errors)&&isset($errors['mensagemErro']))$errors=[$errors];
        foreach(is_array($errors)?$errors:[]as$error)if(is_array($error)&&is_string($error['mensagemErro']??null))$messages[]=$error['mensagemErro'];
        if(!$messages&&is_string($body['mensagemRetorno']??null))$messages[]=$body['mensagemRetorno'];
        $text=implode(' · ',array_unique(array_filter(array_map('trim',$messages))));
        $text=preg_replace('~<(?:\w+:)?(?:password|senha|token)\b[^>]*>.*?</(?:\w+:)?(?:password|senha|token)>~is','[OCULTADO]',$text);
        $text=preg_replace('~\b(password|senha|token)\s*[:=]\s*[^\s,;]+~i','$1=[OCULTADO]',strip_tags($text));
        return 'Senior: '.mb_substr($text?:'A consulta foi recusada sem detalhamento do motivo.',0,1000);
    }
}
