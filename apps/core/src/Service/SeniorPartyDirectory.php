<?php
namespace App\Service;

use App\Entity\ErpConnection;
use Psr\Cache\CacheItemPoolInterface;

/** Explicit, read-only GetDBInfo catalog. Scope always comes from the connection. */
final class SeniorPartyDirectory
{
    public function __construct(private readonly ProcessGateway $gateway, private readonly CacheItemPoolInterface $cache) {}

    public static function definition(string $type): array
    {
        return match ($type) {
            'customers' => ['E085CLI','E085HCL','CODCLI',['CODCLI','NOMCLI','CGCCPF','INSEST','ENDCLI','CIDCLI','SIGUFS','SITCLI']],
            'suppliers' => ['E095FOR','E095HFO','CODFOR',['CODFOR','NOMFOR','CGCCPF','INSEST','ENDFOR','CIDFOR','SIGUFS','FONFOR','SITFOR']],
            default => throw new \InvalidArgumentException('Catálogo Senior não permitido.'),
        };
    }

    /** Find the key at a one-based rank, without downloading the full ERP directory. */
    public static function keyAt(int $rank, int $first, int $last, callable $count): int
    {
        if ($rank < 1 || $first < 0 || $last < $first) throw new \InvalidArgumentException('Página inválida.');
        // Small pages near the beginning need few count probes, even for a large directory.
        if ($rank <= 200) {
            $probe = min($last, $first + $rank * 2);
            while ($probe < $last && $count($probe) < $rank) $probe = min($last, $first + max(1, ($probe - $first) * 2));
            $last = $probe;
        }
        while ($first < $last) {
            $mid = $first + intdiv($last - $first, 2);
            if ($count($mid) >= $rank) $last = $mid; else $first = $mid + 1;
        }
        return $first;
    }

    public function read(ErpConnection $connection, string $type, array $query, int $page, int $size, string $term = ''): array
    {
        if ($connection->getConnectionMethod() !== 'webservice' || $connection->getErpName() !== 'Senior') throw new \InvalidArgumentException('Consulta disponível somente no WebService Senior.');
        [$table,$membership,$key,$columns] = self::definition($type);
        $settings = $connection->getSettingsForMethod('webservice');
        $scope = [];
        foreach (['company_code'=>'CODEMP'] as $field=>$column) {
            $value = (string)($settings[$field] ?? '');
            if (!ctype_digit($value) || (int)$value < 1) throw new \InvalidArgumentException('Configure empresa e filial na conexão.');
            $scope[] = ['response'=>$column,'value'=>$value,'type'=>'number'];
        }
        $term=trim($term);
        if ($term!=='') {
            $digits=preg_replace('/[.\/\s-]/','',$term);
            $byDocument=ctype_digit($digits);
            $nameColumn=$type==='customers'?'NOMCLI':'NOMFOR';
            $scope[]=['response'=>$byDocument?'CGCCPF':$nameColumn,
                'value'=>$byDocument ? (ltrim($digits,'0') ?: '0') :
                    '%'.($byDocument?$digits:mb_strtoupper($term)).'%',
                'type'=>'string'];
        }
        $base = SeniorDatabaseRead::parameters($membership,$scope);
        $service = $query['service_id'] ?? '';
        if ($service === '') throw new \InvalidArgumentException('Selecione o serviço de consulta Senior.');
        $read = function(string $sql) use($base,$connection,$service): array {
            $parameters=$base; $parameters['parameters']['pmSQL']=$sql;
            return SeniorDatabaseRead::rows($this->gateway->queryRead($connection,[
                'method'=>'webservice','operation'=>'GetDBInfo','list_service_id'=>$service,
                'soap_style'=>'named','soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption',
            ],$parameters));
        };
        $mode=$query['catalog_status']??'active';
        $cacheKey='KFlow360.party-directory.company-v3.'.hash('sha256',json_encode([$connection->getId(),$settings,$type,$service,$mode]));
        if ($term!=='') $cacheKey.='.'.hash('sha256','doc4'.$term);
        $cached=function(string $suffix, callable $load) use($cacheKey): mixed {
            $entry=$this->cache->getItem($cacheKey.'.'.$suffix);
            if($entry->isHit()) return $entry->get();
            $value=$load();$entry->set($value)->expiresAfter(300);$this->cache->save($entry);return $value;
        };
        // One master record per company, regardless of how many branches use it.
        $where=' FROM '.$table.' C WHERE EXISTS (SELECT 1 FROM '.$membership.' H WHERE H.'.$key.'=C.'.$key.' AND H.CODEMP=:p0)';
        if($mode!=='all')$where.=' AND C.'.($type==='customers'?'SITCLI':'SITFOR')."='".($mode==='inactive'?'I':'A')."'";
        if ($term!=='') $where.=$byDocument
            ? (ctype_digit($term) && strlen($term)<11
                ? " AND (C.CGCCPF=:p1 OR C.$key=:p1)"
                : ' AND C.CGCCPF=:p1')
            : " AND UPPER(C.$nameColumn) LIKE :p1";
        $stats=$cached('stats',fn()=> $read('SELECT MIN(C.'.$key.') AS FIRSTID,MAX(C.'.$key.') AS LASTID,COUNT(*) AS TOTAL'.$where)[0]);
        if (!isset($stats['TOTAL'])) throw new \RuntimeException('Consulta sem total.');
        $total=(int)$stats['TOTAL'];$size=max(1,min(100,$size));$page=max(1,min($page,max(1,(int)ceil($total/$size))));
        if(!$total)return ['rows'=>[],'total'=>0,'page'=>$page];
        $count=fn(int $id)=>$cached('count.'.$id,fn()=>(int)$read('SELECT COUNT(*) AS TOTAL'.$where.' AND C.'.$key.'<='.$id)[0]['TOTAL']);
        $at=fn(int $rank)=>$cached('rank.'.$rank,fn()=>self::keyAt($rank,(int)$stats['FIRSTID'],(int)$stats['LASTID'],$count));
        $start=($page-1)*$size+1;$end=min($total,$page*$size);
        $first=$start===1?(int)$stats['FIRSTID']:$at($start);
        $last=$end===$total?(int)$stats['LASTID']:$at($end);
        $rows=$cached('page.'.$page.'.'.$size,fn()=> $read('SELECT '.implode(',',array_map(fn($column)=>'C.'.$column,$columns)).$where.' AND C.'.$key.'>='.$first.' AND C.'.$key.'<='.$last.' ORDER BY C.'.$key));
        foreach($rows as &$row)$row['CODEMP']=(string)$settings['company_code'];unset($row);
        if(count($rows)>$size)throw new \RuntimeException('O catálogo mudou durante a consulta. Atualize os dados.');
        return ['rows'=>$rows,'total'=>$total,'page'=>$page];
    }
}
