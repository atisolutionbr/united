<?php
namespace App\Service;
final class DocumentEditPolicy
{
    public static function allowed(string $status,?array $verification):bool
    {
        if($status==='draft')return true;
        if($status!=='failed'||!$verification||($verification['state']??'')!=='failed')return false;
        $refs=$verification['response_refs']??[];if(is_string($refs))$refs=json_decode($refs,true);
        return empty($refs)&&empty($verification['verified_at'])&&empty($verification['lease_token'])&&!filter_var($verification['acknowledged']??false,FILTER_VALIDATE_BOOL);
    }
}
