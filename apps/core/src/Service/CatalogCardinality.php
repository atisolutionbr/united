<?php
namespace App\Service;

/** Count indexed remote records without downloading every record. */
final class CatalogCardinality
{
    public static function advance(array $state,callable $exists,int $budget=3):array
    {
        for($i=0;$i<$budget;$i++){
            if(isset($state['total']))return $state;
            if(!$state){if(!$exists(1))return ['total'=>0];$state=['low'=>1,'high'=>1024,'phase'=>'expand'];continue;}
            if($state['phase']==='expand'){
                if($exists($state['high'])){if($state['high']>intdiv(PHP_INT_MAX,2))throw new \RuntimeException('Índice inválido.');$state['low']=$state['high'];$state['high']*=2;}
                else $state['phase']='binary';
            }else{
                if($state['high']-$state['low']<=1)return ['total'=>$state['low']];
                $middle=$state['low']+intdiv($state['high']-$state['low'],2);
                if($exists($middle))$state['low']=$middle;else $state['high']=$middle;
            }
        }
        return $state;
    }
    public static function count(callable $exists): int
    {
        if (!$exists(1)) return 0;
        $low=1;$high=1024;
        while ($exists($high)) {
            $low=$high;
            if ($high>intdiv(PHP_INT_MAX,2)) throw new \RuntimeException('Índice de catálogo inválido.');
            $high*=2;
        }
        while ($high-$low>1) {
            $middle=$low+intdiv($high-$low,2);
            if ($exists($middle)) $low=$middle; else $high=$middle;
        }
        return $low;
    }
}
