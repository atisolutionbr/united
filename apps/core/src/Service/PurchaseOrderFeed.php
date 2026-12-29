<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{User,ErpConnection};
use App\Service\Finance\PayableContract;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;

final class PurchaseOrderFeed
{
    public function __construct(
        private Connection $db, private MovementHistory $history, private ProcessGateway $gateway,
        private CacheItemPoolInterface $cache, private DatabaseSchemaInspector $sessions
    ) {}

    /** Some GetDBInfo text fields contain literal ampersands in the inner XML. */
    public static function decode(array $response): array
    {
        $body=&$response;
        if (isset($response['result'])) $body=&$response['result'];
        $raw=$body['pmReturnGetDBInfo']??null;
        if (is_string($raw) && strlen($raw)<=12000000) {
            $xml=str_starts_with(ltrim($raw),'<')?$raw:base64_decode($raw,true);
            if ($xml!==false && str_contains($xml,'&')) {
                $body['pmReturnGetDBInfo']=preg_replace(
                    '/<!\[CDATA\[.*?\]\]>(*SKIP)(*F)|&(?!(?:amp|lt|gt|apos|quot|#\d+|#x[0-9A-Fa-f]+);)/s',
                    '&amp;', $xml
                ) ?? $raw;
            }
        }
        return SeniorDatabaseRead::rows($response);
    }

    private function reader(ErpConnection $c,bool $refresh,bool $companyOnly=false): \Closure
    {
        $ctx=PayableContract::context($c);
        $s=$c->getSettingsForMethod('webservice');
        $binding=RemoteFormCatalog::binding($c,'suppliers');
        $id=$binding['query']['service_id']??$s['form_services'][$binding['form']??'suppliers']??'';
        if (!$ctx['senior'] || !$id || ($binding['query']['adapter']??'')!=='senior_party_directory')
            throw new \RuntimeException('Diretório Senior indisponível.');
        return function(string $sql,array $params=[]) use($c,$id,$ctx,$refresh,$companyOnly) {
            $keys=[['response'=>'CODEMP','value'=>$ctx['company'],'type'=>'number'],
                   ['response'=>'CODFIL','value'=>$ctx['branch'],'type'=>'number']];
            if($companyOnly) array_pop($keys);
            foreach ($params as $value) $keys[]=['response'=>'FILTRO','value'=>$value,'type'=>'string'];
            $key=$this->cache->getItem('purchase711.'.hash('sha256',serialize([$ctx['scope'],$c->getUpdatedAt()?->getTimestamp(),$id,$sql,$keys])));
            if (!$refresh && $key->isHit()) return $key->get();
            $p=SeniorDatabaseRead::parameters('E420OCP',$keys);
            $p['parameters']['pmSQL']=$sql;
            $rows=self::decode($this->gateway->queryRead($c,[
                'method'=>'webservice','operation'=>'GetDBInfo','list_service_id'=>$id,'soap_style'=>'named',
                'soap_user_path'=>'user','soap_password_path'=>'password','soap_encryption_path'=>'encryption',
            ],$p));
            $this->cache->save($key->set($rows)->expiresAfter(90));
            return $rows;
        };
    }


    public function electronicInvoices(ErpConnection $c,string $q,string $issued,int $page,bool $refresh): array
    {
        $this->sessions->releaseSession();
        $read=$this->reader($c,$refresh);
        $rows=$read("SELECT N.CHVNEL,N.NUMNFC,N.CODSNF,N.DATEMI,N.CGCFOR,N.VLRLIQ,N.SITNFC,N.NUMOCP,N.CODEDC FROM E000NFC N,E070FIL F WHERE F.CODEMP=:p0 AND F.CODFIL=:p1 AND N.CGCFIL=F.NUMCGC AND N.CGCFIL>0 AND N.CODEDC IN ('55','NFS') ORDER BY N.DATEMI DESC,N.NUMNFC DESC");
        $result=ElectronicInbox::page($rows,$q,$issued,$page);
        $ids=array_unique(array_filter(array_map(static fn($r)=>(int)$r['CGCFOR'],$result['rows'])));
        $names=[];
        if ($ids) {
            try {
                $suppliers=$read("SELECT DISTINCT S.CGCCPF,S.NOMFOR FROM E095FOR S,E070FIL F WHERE F.CODEMP=:p0 AND F.CODFIL=:p1 AND S.CGCCPF IN (".implode(',',$ids).")");
                foreach ($suppliers as $s) $names[(int)$s['CGCCPF']]=$s['NOMFOR'];
            } catch (\Throwable) { $result['missingNames']=true; }
        }
        foreach ($result['rows'] as &$row) $row['supplier']=$names[(int)$row['CGCFOR']]??'Nome não localizado';
        unset($row);
        return $result;
    }

    public function entryByKey(ErpConnection $c,string $key): ?array
    {
        if (!preg_match('/^[a-zA-Z0-9.-]{44,80}$/D',$key)) throw new \InvalidArgumentException('Confira a chave da nota.');
        $read=$this->reader($c,true);
        $rows=$read("SELECT N.NUMNFC,N.SITNFC,N.CHVNEL FROM E440NFC N WHERE N.CODEMP=:p0 AND N.CODFIL=:p1 AND N.CHVNEL=:p2",[$key]);
        return ElectronicInbox::entry($rows,$key);
    }

    public function electronicDetail(ErpConnection $c,string $key,bool $refresh): array
    {
        if (!preg_match('/^[a-zA-Z0-9.-]{44,80}$/D',$key)) throw new \InvalidArgumentException('Chave de nota inválida.');
        $result=$this->electronicInvoices($c,$key,'',1,$refresh);
        $matches=array_filter($result['rows'],static fn($row)=>($row['CHVNEL']??'')===$key);
        if (count($matches)!==1) throw new \InvalidArgumentException('Nota não localizada de forma única na filial ativa.');
        $read=$this->reader($c,$refresh);
        $lines=[];
        foreach (['IPC'=>'PRO','ISC'=>'SER'] as $t=>$s) {
            $taxFields=$t==='IPC'?',I.CODSTR,I.CODCLF,I.VLRICM,I.CODDER':'';
            $items=$read("SELECT I.CHVNEL,I.SEQ$t,I.COD$s,I.CPL$t,I.UNIMED,I.QTDREC,I.PREUNI,I.VLRBRU,I.NUMOCP,I.CODCCU$taxFields
                FROM E000$t I,E070FIL F WHERE F.CODEMP=:p0 AND F.CODFIL=:p1 AND I.CGCFIL=F.NUMCGC AND I.CHVNEL=:p2 ORDER BY I.SEQ$t",[$key]);
            array_push($lines,...$items);
        }
        return ElectronicInbox::invoice(reset($matches),$lines,PayableContract::context($c)['scope']);
    }

    /** Only for an approved order created from this branch's electronic inbox. */
    public function verifyOriginProducts(ErpConnection $c,int $id,array $payload): bool
    {
        $raw=$this->db->fetchOne('SELECT detail FROM kflow_inbound WHERE id=? AND connection_id=?',
            [$payload['_inbound_id'],$c->getId()]);
        $note=json_decode($raw?:'null',true);
        if (!$note || (int)($note['order']??0)!==$id || ($note['scope']??'')!==PayableContract::context($c)['scope']) {
            throw new \InvalidArgumentException('A nota de origem não corresponde à OC e à filial selecionada.');
        }
        if (empty($note['electronic']) || ($note['model']??'')!=='55') return false;
        foreach ($payload['items'] as $line) {
            if ($line['type']!=='product' || trim((string)($line['derivation']??''))==='') return false;
        }
        try {
            if ($this->entryByKey($c,$note['key'])) throw new \InvalidArgumentException('Entrada já localizada. Confira a nota antes de continuar.');
            $read=$this->reader($c,true);
            $rows=$read("SELECT I.SEQIPC,I.CODPRO,I.CODDER,I.NUMOCP,D.SITDER,P.SITPRO,P.CODORI
                FROM E000IPC I,E075DER D,E075PRO P,E070FIL F
                WHERE F.CODEMP=:p0 AND F.CODFIL=:p1 AND I.CGCFIL=F.NUMCGC AND I.CHVNEL=:p2
                AND D.CODEMP=F.CODEMP AND D.CODPRO=I.CODPRO AND D.CODDER=I.CODDER
                AND D.CODEMP=P.CODEMP AND D.CODPRO=P.CODPRO ORDER BY I.SEQIPC",[$note['key']]);
        } catch (\InvalidArgumentException $e) { throw $e; }
        catch (\Throwable $e) { throw new \InvalidArgumentException('Falha ao conferir a nota e as derivações no Senior. A OC não foi enviada.',0,$e); }
        self::checkOriginRows($rows,$payload['items']);
        return true;
    }

    public static function checkOriginRows(array $rows,array $items): void
    {
        if (!$items || count($rows)!==count($items)) throw new \InvalidArgumentException('Itens ou derivações da NF incompletos no Senior.');
        $seen=[];
        foreach ($items as $i=>$item) {
            $row=$rows[$i];
            $seq=(int)($row['SEQIPC']??0);
            if ($seq<1 || isset($seen[$seq]) || (int)($row['NUMOCP']??0)>0 ||
                ($row['SITDER']??'')!=='A' || ($row['SITPRO']??'')!=='A' ||
                trim((string)$row['CODPRO'])!==(string)($item['product_code']??$item['code']) ||
                trim((string)$row['CODDER'])!==(string)$item['derivation']) {
                throw new \InvalidArgumentException('Confira o item '.($i+1).' da NF. Já existe OC, o cadastro está inativo ou a derivação diverge.');
            }
            $seen[$seq]=true;
        }
    }

    public function verifyInvoiceSupplier(ErpConnection $c,string $tax,string $code): void
    {
        if (!preg_match('/^\d{14}$/D',$tax) || !(int)$tax || !preg_match('/^\d{1,10}$/D',$code)) throw new \InvalidArgumentException();
        $read=$this->reader($c,true);
        $rows=$read('SELECT S.CODFOR,S.CGCCPF FROM E095FOR S,E070FIL F WHERE F.CODEMP=:p0 AND F.CODFIL=:p1 AND S.CODFOR=:p2',[$code]);
        if (count($rows)!==1 || (int)$rows[0]['CGCCPF']!==(int)$tax) throw new \InvalidArgumentException();
    }

    public function openOrders(ErpConnection $c, string $tax): array
    {
        if (!preg_match('/^[0-9]{14}$/D',$tax) || !(int)$tax) throw new \InvalidArgumentException('Confira o CNPJ do fornecedor.');
        $read=$this->reader($c,false);
        return $read("SELECT O.NUMOCP,O.DATEMI,O.SITOCP,O.VLRLIQ FROM E420OCP O,E095FOR F
            WHERE O.CODEMP=:p0 AND O.CODFIL=:p1 AND F.CODFOR=O.CODFOR AND F.CGCCPF=".(int)$tax."
            AND O.SITOCP IN (1,2,8) ORDER BY O.DATEMI DESC,O.NUMOCP DESC");
    }

    public function invoiceOrders(ErpConnection $c, array $numbers): array
    {
        if (!$numbers || count($numbers)>20) throw new \InvalidArgumentException('Informe de uma a vinte ordens.');
        $rows=[];
        foreach ($numbers as $value) {
            if (!preg_match('/^[1-9][0-9]{0,8}$/D',(string)$value)) throw new \InvalidArgumentException('Use números de OC separados por vírgula.');
            $rows[(int)$value]=['remote'=>true,'NUMOCP'=>(int)$value,'lines'=>[]];
        }
        $rows=array_values($rows);
        $this->enrich($this->reader($c,true),$rows);
        return $rows;
    }

    public function priorities(ErpConnection $c): array
    {
        $read=$this->reader($c,false,true);
        $result=[];
        foreach ($read('SELECT CODPRI,DESPRI,QTDDIA FROM E405PRI WHERE CODEMP=:p0 AND CODPRI IN (1,2,3,4,5) ORDER BY CODPRI') as $row) {
            $code=(int)($row['CODPRI']??0);
            $days=(int)($row['QTDDIA']??0);
            if ($code>=1 && $code<=5 && $days>=1 && $days<=999 && trim($row['DESPRI']??'')!=='') {
                $result[$code]=['label'=>trim($row['DESPRI']),'days'=>$days];
            }
        }
        return $result;
    }

    /** Search only the mapped Senior catalogue, never another tenant or an unfiltered product source. */
    public function suggest(ErpConnection $c,string $term,int $page,?array $product): array
    {
        $read=$this->reader($c,false,true);
        $params=[];
        $bind=static function(string $value) use (&$params): string {
            $params[]=$value;
            return ':p'.count($params);
        };
        $pattern='%'.mb_strtoupper($term).'%';
        if ($product!==null) {
            $cfg=json_decode($product['parameters']??'',true)['parameters']??[];
            if (($product['operation']??'')!=='ConsultarGeral_6' || ($product['method']??'')!=='webservice'
                || ($product['value']??'')!=='codPro' || !empty($product['barcode'])
                || ($product['catalog_status']??'active')!=='active' || ($cfg['sitPro']??'A')!=='A'
                || array_diff(array_keys($cfg),['codEmp','codFil','codOri','identificadorSistema','sitDer','sitPro'])
                || (string)($cfg['codEmp']??'')!==(string)$c->getSettingsForMethod('webservice')['company_code'])
                throw new \InvalidArgumentException('Manter pesquisa do catálogo configurado.');
            $where="P.CODEMP=:p0 AND P.SITPRO='A'";
            if (($cfg['sitDer']??'')==='A') {
                $where.=" AND EXISTS (SELECT 1 FROM E075DER D WHERE D.CODEMP=P.CODEMP AND D.CODPRO=P.CODPRO AND D.SITDER='A')";
            }
            $origin=$cfg['codOri']??[];
            if(isset($origin['codOri']))$origin=$origin['codOri'];
            foreach ([['CODORI',(array)$origin],['CODORI',$product['allowed_origins']??[]],['CODFAM',$product['allowed_families']??[]]] as [$col,$list]) {
                if (!$list) continue;
                $where.=" AND P.$col IN (".implode(',',array_map($bind,$list)).')';
            }
            $where.=' AND (UPPER(P.CODPRO) LIKE '.$bind($pattern).' OR UPPER(P.DESPRO) LIKE '.$bind($pattern).')';
            $rows=$read("SELECT P.CODPRO,P.DESPRO,P.UNIMED,P.CODORI,P.CODFAM FROM E075PRO P WHERE $where ORDER BY P.CODPRO",$params);
            $items=array_map(static fn($r)=>['value'=>$r['CODPRO'],'label'=>$r['DESPRO'],'unit'=>$r['UNIMED'],'origin'=>$r['CODORI'],'family'=>$r['CODFAM']],$rows);
        } else {
            if (!preg_match('/[\p{L}\p{N}]/u',$term) || (mb_strlen($term)<2 && !ctype_digit($term)))return ['items'=>[],'total'=>0,'more'=>false];
            $digits=preg_replace('~[.\/\s-]~','',$term);
            $where="C.SITFOR='A' AND EXISTS (SELECT 1 FROM E095HFO H WHERE H.CODFOR=C.CODFOR AND H.CODEMP=:p0)";
            if (ctype_digit($digits) && strlen($digits)<=14) {
                // CODFOR is INT on SQL Server. Long documents must never be converted to INT.
                $number=ltrim($digits,'0') ?: '0';
                $where.=' AND (C.CGCCPF='.$bind($number);
                if (strlen($digits)<11 && (int)$number<=2147483647) $where.=' OR C.CODFOR='.$bind($number);
                $where.=')';
            } else {
                $where.=' AND UPPER(C.NOMFOR) LIKE '.$bind($pattern);
            }
            $rows=$read("SELECT C.CODFOR,C.NOMFOR,C.CGCCPF FROM E095FOR C WHERE $where ORDER BY C.CODFOR",$params);
            $items=array_map(static fn($r)=>['value'=>$r['CODFOR'],'label'=>$r['NOMFOR'],'document'=>$r['CGCCPF']??''],$rows);
        }
        $total=count($items);
        foreach($items as $k=>$item)if($item['value']===$term && $k){unset($items[$k]);array_unshift($items,$item);break;}
        return ['items'=>array_slice($items,($page-1)*20,20),'total'=>$total,'more'=>$page*20<$total,'filtered'=>true];
    }

    public static function marker(string $key): string
    {
        if ($key==='') throw new \InvalidArgumentException('Ordem sem chave de envio.');
        return 'KF-OC-'.strtoupper(substr(hash('sha256',$key),0,24));
    }

    public static function matchesOrder(array $data,array $headers,array $lines): ?string
    {
        if(count($headers)!==1 || !$lines || count($lines)!==count($data['items']))return null;
        $h=$headers[0];
        if(!ctype_digit((string)$h['NUMOCP']) || (int)$h['NUMOCP']<1 ||
            (int)$h['CODEMP']!==(int)$data['company_code'] || (int)$h['CODFIL']!==(int)$data['branch_code'] ||
            (int)$h['CODFOR']!==(int)$data['supplier_code'])return null;
        $signature=static function(array $i):string {
            $number=static fn($v)=>number_format((float)str_replace(',','.',(string)$v),6,'.','');
            return json_encode([$i['type'],trim((string)$i['code']),trim((string)($i['derivation']??'')),
                $number($i['quantity']),$number($i['estimated_unit_price'])],JSON_THROW_ON_ERROR);
        };
        $expected=array_map($signature,$data['items']);
        $actual=array_map($signature,$lines);
        sort($actual);sort($expected);
        return $actual===$expected?(string)$h['NUMOCP']:null;
    }

    public function reconcile(ErpConnection $c,array $data,string $key): ?string
    {
        $read=$this->reader($c,true);
        $tag=self::marker($key);
        $where='CODEMP=:p0 AND CODFIL=:p1';
        $headers=$read("SELECT CODEMP,CODFIL,NUMOCP,CODFOR,OBSOCP FROM E420OCP WHERE $where AND OBSOCP LIKE :p2",[$tag.'%']);
        if(count($headers)!==1 || !str_starts_with($headers[0]['OBSOCP']??'',$tag))return null;
        $id=(int)$headers[0]['NUMOCP'];
        if($id<=0)return null;
        $lines=[];
        foreach(['product'=>['E420IPO','CODPRO,CODDER','CODPRO'],'service'=>['E420ISO','CODSER','CODSER']] as $type=>[$table,$cols,$code]){
            $rows=$read("SELECT $cols,QTDPED,PREUNI FROM $table WHERE $where AND NUMOCP=$id");
            foreach($rows as $r)$lines[]=['type'=>$type,'code'=>$r[$code],'derivation'=>$r['CODDER']??'',
                'quantity'=>$r['QTDPED'],'estimated_unit_price'=>$r['PREUNI']];
        }
        return self::matchesOrder($data,$headers,$lines);
    }
    private function index(\Closure $read,array $f): array
    {
        $where='O.CODEMP=:p0 AND O.CODFIL=:p1';
        $params=[];
        $bind=static function(string $value) use(&$params): string {
            $params[]='%'.mb_strtoupper($value).'%';
            return ':p'.(1+count($params));
        };
        if (($v=$f['codFor'])!=='') {
            $digits=preg_replace('~[.\s/-]~','',$v);
            if (ctype_digit($digits) && strlen($digits)<=14) {
                $n=(int)$digits;
                $where.=" AND (O.CODFOR=$n OR EXISTS (SELECT 1 FROM E095FOR F WHERE F.CODFOR=O.CODFOR AND F.CGCCPF=$n))";
            } else $where.=' AND EXISTS (SELECT 1 FROM E095FOR F WHERE F.CODFOR=O.CODFOR AND UPPER(F.NOMFOR) LIKE '.$bind($v).')';
        }
        if (($v=$f['buyer'])!=='') {
            $where.=ctype_digit($v)?' AND O.CODUSU='.(int)$v:
                ' AND EXISTS (SELECT 1 FROM E099USU U WHERE U.CODEMP=O.CODEMP AND U.CODUSU=O.CODUSU AND UPPER(U.NOMUSU) LIKE '.$bind($v).')';
        }
        if ($f['item']!=='' || $f['lineType']!=='') {
            $parts=[];
            foreach ([['product','E420IPO','E075PRO','PRO','IPO'],['service','E420ISO','E080SER','SER','ISO']] as [$kind,$table,$master,$suffix,$line]) {
                if ($f['lineType'] && $f['lineType']!==$kind) continue;
                $match='';
                if ($f['item']!=='') {
                    $p=$bind($f['item']);
                    $match=" AND (UPPER(I.COD$suffix) LIKE $p OR UPPER(I.CPL$line) LIKE $p OR EXISTS (SELECT 1 FROM $master M WHERE M.CODEMP=I.CODEMP AND M.COD$suffix=I.COD$suffix AND UPPER(M.DES$suffix) LIKE $p))";
                }
                $parts[]="EXISTS (SELECT 1 FROM $table I WHERE I.CODEMP=O.CODEMP AND I.CODFIL=O.CODFIL AND I.NUMOCP=O.NUMOCP$match)";
            }
            if (!$parts) throw new \InvalidArgumentException();
            $where.=' AND ('.implode(' OR ',$parts).')';
        }
        $sql="SELECT O.NUMOCP,O.DATEMI,O.HORGER,O.SITOCP FROM E420OCP O WHERE $where";
        $result=[];
        $count=(int)($read("SELECT COUNT(*) AS TOTAL FROM E420OCP O WHERE $where",$params)[0]['TOTAL']??-1);
        if ($count===0) return [];
        if ($count<0) throw new \RuntimeException();
        do {
            $window=$count>10000 ? ' AND O.NUMOCP<='.(($last??0)+10000) : '';
            $batch=$read($sql.' AND O.NUMOCP>'.($last??0).$window.' ORDER BY O.NUMOCP',$params);
            if (!$batch && $window && count($result)<$count) {
                $min=$read("SELECT MIN(O.NUMOCP) AS NEXTID FROM E420OCP O WHERE $where AND O.NUMOCP>".($last??0),$params);
                if ((int)($min[0]['NEXTID']??0)>($last??0)) {
                    $last=(int)$min[0]['NEXTID']-1;
                    $batch=true;
                    continue;
                }
            }
            foreach ($batch as $r) {
                $id=(int)$r['NUMOCP'];
                if ($id<=($last??0)) throw new \RuntimeException();
                $last=$id;
                $result[$id]=$r;
            }
        } while (count($result)<$count && $batch);
        if (count($result)!==$count) throw new \RuntimeException();
        return $result;
    }

    private function enrich(\Closure $read,array &$rows): void
    {
        $positions=[];
        foreach ($rows as $i=>$r) if (!empty($r['remote'])) $positions[(int)$r['NUMOCP']]=$i;
        if (!$positions) return;
        $ids=implode(',',array_keys($positions));
        $orders="O.CODEMP=:p0 AND O.CODFIL=:p1 AND O.NUMOCP IN ($ids)";
        $headers=$read("SELECT O.* FROM E420OCP O WHERE $orders");
        if (count($headers)!==count($positions)) throw new \RuntimeException();
        foreach ($headers as $h) {
            $i=$positions[(int)$h['NUMOCP']];
            $rows[$i]=$h+$rows[$i];
            $rows[$i]['raw']=$h;
        }
        foreach ($read("SELECT O.NUMOCP,F.NOMFOR,F.CGCCPF FROM E420OCP O,E095FOR F WHERE $orders AND F.CODFOR=O.CODFOR") as $h)
            $rows[$positions[(int)$h['NUMOCP']]]+=$h;
        foreach ($read("SELECT O.NUMOCP,U.NOMUSU FROM E420OCP O,E099USU U WHERE $orders AND U.CODEMP=O.CODEMP AND U.CODUSU=O.CODUSU") as $h)
            $rows[$positions[(int)$h['NUMOCP']]]+=$h;
        foreach ([['E420IPO','E075PRO','PRO','IPO'],['E420ISO','E080SER','SER','ISO']] as [$table,$master,$suffix,$line]) {
            $condition="I.CODEMP=:p0 AND I.CODFIL=:p1 AND I.NUMOCP IN ($ids)";
            $items=$read("SELECT I.* FROM $table I WHERE $condition ORDER BY I.NUMOCP,I.SEQ$line");
            $names=[];
            if ($items) foreach ($read("SELECT I.COD$suffix,M.DES$suffix FROM $table I,$master M WHERE $condition AND M.CODEMP=I.CODEMP AND M.COD$suffix=I.COD$suffix") as $m)
                $names[$m['COD'.$suffix]]=$m['DES'.$suffix];
            foreach ($items as $item) {
                $code=$item['COD'.$suffix]??'';
                $rows[$positions[(int)$item['NUMOCP']]]['lines'][]=$item+[
                    'code'=>$code,'type'=>$suffix==='PRO'?'product':'service',
                    'description'=>$names[$code]??'','raw'=>$item,'state'=>$item['SIT'.$line]??'',
                ];
            }
        }
    }

    public function page(User $user,ErpConnection $c,array $f,int $page,bool $refresh): array
    {
        [$scope,$args]=$this->history->scope($user);
        $docs=$this->db->fetchAllAssociative("SELECT x.id,x.created_at,x.payload,x.actor_name,x.delivery_status,x.receipt
            FROM (SELECT d.*,kind AS type,'document' AS source FROM kflow_document d) x
            JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id
            WHERE x.connection_id=? AND x.kind='purchase-orders' AND $scope",[$c->getId(),...$args]);
        $this->sessions->releaseSession();
        $error='';$index=[];$rows=[];
        try {
            $read=$this->reader($c,$refresh);
            $index=$this->index($read,$f);
        } catch (\Throwable $e) {
            $error='Consulta ao ERP indisponível. Mostrando somente documentos autorizados do KFlow360.';
        }
        $match=static fn(string $value,string $term)=>$term==='' || mb_stripos($value,$term)!==false;
        $links=[];
        $origins=$this->db->fetchFirstColumn("SELECT receipt FROM kflow_document WHERE connection_id=? AND kind='purchase-orders' AND delivery_status IN ('sent','confirmed') AND receipt LIKE 'OC %'",[$c->getId()]);
        $origins=array_fill_keys($origins,true);
        foreach ($docs as $doc) {
            $data=json_decode($doc['payload'],true,512,JSON_THROW_ON_ERROR);
            $number=0;
            if (in_array($doc['delivery_status'],['sent','confirmed'],true) && preg_match('/^OC ([0-9]+)$/D',(string)$doc['receipt'],$m))
                $number=(int)$m[1];
            $local=['portal'=>$doc['id'],'approval'=>$data['_portal_approval']['decision']??'pending','status'=>in_array($doc['delivery_status'],['sent','confirmed','failed','sending','unconfirmed'],true)?$doc['delivery_status']:($data['_portal_approval']['decision']??'pending')];
            if ($number && !$error) {
                $links[$number]=$local;
                if (isset($index[$number]) || $f['item'].$f['buyer'].$f['codFor'].$f['lineType']!=='') continue;
            }
            $lines=$data['items']??[];
            $supplier=trim(($data['supplier_code']??'').' '.($data['supplier_name']??''));
            if (!$match($supplier,$f['codFor']) || !$match((string)$doc['actor_name'],$f['buyer'])) continue;
            if ($f['item'].$f['lineType']!=='' && !array_filter($lines,fn($l)=>(!$f['lineType'] || $l['type']===$f['lineType']) && $match(($l['code']??'').' '.($l['description']??''),$f['item']))) continue;
            $created=(new \DateTimeImmutable($doc['created_at']))->setTimezone(new \DateTimeZone('America/Sao_Paulo'));
            $rows[]=$local+['date'=>($data['order_date']??'')?:$created->format('Y-m-d'),'time'=>(int)$created->format('G')*60+(int)$created->format('i'),
                'NUMOCP'=>$number?:'','NOMFOR'=>$supplier,'NOMUSU'=>$doc['actor_name'],'lines'=>$lines,
                'VLRLIQ'=>$data['estimated_total']??null,'delivery'=>$doc['delivery_status']];
        }
        foreach ($index as $n=>$r) {
            $date=\DateTimeImmutable::createFromFormat('!d/m/Y',substr($r['DATEMI'],0,10));
            $rows[]=$r+($links[$n]??[])+['remote'=>true,'fromPortal'=>isset($origins['OC '.$n]),'date'=>$date?$date->format('Y-m-d'):substr($r['DATEMI'],0,10),'time'=>(int)$r['HORGER'],'lines'=>[]];
        }
        $rows=array_filter($rows,static fn($r)=>
            (!$f['numOcp'] || in_array($f['numOcp'],[(string)$r['NUMOCP'],(string)($r['portal']??'')],true)) &&
            (!$f['sitOcp'] || ($r['SITOCP']??'')===$f['sitOcp']) &&
            (!$f['origin'] || $f['origin']===((isset($r['portal']) || !empty($r['fromPortal']))?'portal':'erp')) &&
            (!$f['datEmiIni'] || $r['date']>=$f['datEmiIni']) && (!$f['datEmiFim'] || $r['date']<=$f['datEmiFim']));
        $sort=static fn($r)=>[$r['date'],$r['time'],(int)$r['NUMOCP'],$r['portal']??0];
        usort($rows,static fn($a,$b)=>$sort($b)<=>$sort($a));
        $total=count($rows);
        $pages=max(1,(int)ceil($total/20));
        $page=min($pages,max(1,$page));
        $rows=array_slice($rows,($page-1)*20,20);
        if (!$error) try {$this->enrich($read,$rows);} catch (\Throwable $e) {
            $error='Detalhes incompletos no ERP. Atualize para conferir os itens e valores.';
        }
        return compact('rows','total','pages','page','error');
    }
}
