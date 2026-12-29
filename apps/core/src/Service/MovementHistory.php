<?php
namespace App\Service;
use App\Entity\User;
use Doctrine\DBAL\Connection;

/** Read-only platform history. Never invokes an ERP connector. */
final class MovementHistory
{
 public const TYPES=['requests'=>'Solicitações','requisitions'=>'Requisições','purchase-orders'=>'Ordens de compra','products'=>'Produtos','services'=>'Serviços','customers'=>'Clientes','suppliers'=>'Fornecedores','carriers'=>'Transportadoras'];
 public function __construct(private readonly Connection $db, private readonly KFlowAccess $access) {}
 public function scope(User $user): array {
  if ($this->access->isKAdmin($user)) return ['TRUE',[]];
  $where="(EXISTS (SELECT 1 FROM kflow_company_admin g WHERE g.user_id=? AND (g.organization_id=c.organization_id OR g.company_id=c.id)) OR (x.actor_id=? AND EXISTS (SELECT 1 FROM company_membership m JOIN company mc ON mc.id=m.company_id WHERE m.user_id=? AND m.is_active=TRUE AND ((m.company_id=c.id AND (m.erp_connection_id IS NULL OR m.erp_connection_id=e.id)) OR (x.source='registration' AND c.organization_id IS NOT NULL AND mc.organization_id=c.organization_id)))))";
  $params=[$user->getId(),$user->getId(),$user->getId()];
  if (PortalApproval::canApprove($user)) {
   $authors='TRUE';
   if (!PortalApproval::canApprove($user,0)) { $ids=array_values(array_unique([...$user->getApprovalUserIds(),$user->getId()]));$authors='x.actor_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';array_push($params,...$ids); }
   $where='('.$where." OR (x.source='document' AND x.type IN ('requests','requisitions','product-needs','purchase-orders') AND ".$authors.' AND EXISTS (SELECT 1 FROM company_membership am WHERE am.user_id=? AND am.is_active=TRUE AND am.company_id=c.id AND (am.erp_connection_id IS NULL OR am.erp_connection_id=e.id))))';
   $params[]=$user->getId();
  }
  return [$where,$params];
 }
 public function canRead(User $user,int $connection,int $actor): bool {
  [$where,$params]=$this->scope($user);
  return (bool)$this->db->fetchOne("SELECT 1 FROM (SELECT ?::int AS actor_id, 'document' AS source, 'requests' AS type) x JOIN erp_connection e ON e.id=? JOIN company c ON c.id=e.company_id WHERE ".$where,[$actor,$connection,...$params]);
 }
 private function source(): string { return "(SELECT 'document' AS source,id,connection_id,actor_id,actor_name,kind AS type,delivery_status AS status,created_at,payload::jsonb AS payload FROM kflow_document UNION ALL SELECT 'registration',id,connection_id,actor_id,actor_name,form,status,created_at,payload::jsonb FROM kflow_erp_write) x JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id LEFT JOIN branch_organization o ON o.id=c.organization_id"; }
 public static function filters(array $input): array {
  $out=[];
  foreach (['date_from','date_to','time_from','time_to','item','requester'] as $key) $out[$key]=mb_substr(trim((string)($input[$key]??'')),0,180);
  foreach (['date_from','date_to'] as $key) if ($out[$key]!=='' && (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D',$out[$key]) || !($date=\DateTimeImmutable::createFromFormat('!Y-m-d',$out[$key])) || $date->format('Y-m-d')!==$out[$key])) throw new \InvalidArgumentException('Informe uma data válida.');
  foreach (['time_from','time_to'] as $key) if ($out[$key]!=='' && !preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d$/D',$out[$key])) throw new \InvalidArgumentException('Informe um horário válido.');
  if ($out['date_from']!=='' && $out['date_to']!=='' && $out['date_from']>$out['date_to']) throw new \InvalidArgumentException('A data inicial deve ser anterior ou igual à final.');
  if ($out['time_from']!=='' && $out['time_to']!=='' && $out['time_from']>$out['time_to']) throw new \InvalidArgumentException('O horário inicial deve ser anterior ou igual ao final.');
  return $out;
 }
 private static function pattern(string $value): string { return '%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$value).'%'; }
 public static function today(): string { return (new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d'); }
 /** Context is always selected on the server, never from query-string company IDs. */
 public function search(User $user,string $type,int $page,int $company=0,string $author='',array $filters=[],int $perPage=20): array {
  [$where,$params]=$this->scope($user);$filters=self::filters($filters);$perPage=$perPage===5?5:20;
  $where.=" AND x.type IN ('requests','requisitions','purchase-orders','products','services','customers','suppliers','carriers')";
  if (isset(self::TYPES[$type])) { $where.=' AND x.type=?'; $params[]=$type; }
  if ($company>0) {
   $where.=" AND (c.id=? OR (x.source='registration' AND c.organization_id=(SELECT organization_id FROM company WHERE id=?)))";
   array_push($params,$company,$company);
  }
  if ($author!=='') { $where.=' AND x.actor_name ILIKE ?'; $params[]=self::pattern($author); }
  foreach (['date_from','date_to'] as $key) if ($filters[$key]!=='') {
   $date=new \DateTimeImmutable($filters[$key],new \DateTimeZone('America/Sao_Paulo'));
   if ($key==='date_to') $date=$date->modify('+1 day');
   $where.=$key==='date_from'?' AND x.created_at >= ?':' AND x.created_at < ?';
   $params[]=$date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }
  foreach (['time_from','time_to'] as $key) if ($filters[$key]!=='') {
   $where.=" AND ((x.created_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Sao_Paulo')::time ".($key==='time_from'?'>=':'<=')." ?::time";
   $params[]=$filters[$key].($key==='time_from'?':00':':59.999999');
  }
  if ($filters['requester']!=='') {
   $where.=" AND concat_ws(' ',x.payload->>'requester',x.payload->>'erp_requester_code',x.payload#>>'{_labels,requester}') ILIKE ?";
   $params[]=self::pattern($filters['requester']);
  }
  if ($filters['item']!=='') {
   $where.=" AND (concat_ws(' ',x.payload->>'product',x.payload->>'product_code',x.payload->>'product_name',x.payload->>'service_code',x.payload->>'service_name',x.payload->>'code',x.payload->>'name',x.payload->>'description',x.payload->>'customer_code',x.payload->>'supplier_code',x.payload->>'carrier_code',x.payload#>>'{_labels,product}') ILIKE ? OR EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(x.payload->'items')='array' THEN x.payload->'items' ELSE '[]'::jsonb END) item WHERE concat_ws(' ',item->>'product',item->>'product_code',item->>'service_code',item->>'product_name',item->>'description',item#>>'{_labels,product}') ILIKE ?))";
   array_push($params,self::pattern($filters['item']),self::pattern($filters['item']));
  }
  $from=$this->source().' WHERE '.$where;
  $total=(int)$this->db->fetchOne('SELECT COUNT(*) FROM '.$from,$params);
  $page=max(1,min($page,max(1,(int)ceil($total/$perPage))));
  $rows=$this->db->fetchAllAssociative("SELECT x.*,c.name AS branch,c.branch_code,COALESCE(o.name,c.name) AS company,e.erp_name,(SELECT string_agg(r->>'number',', ') FROM kflow_document_verification v CROSS JOIN LATERAL jsonb_array_elements(v.response_refs) r WHERE x.source='document' AND v.document_id=x.id) AS erp_number FROM ".$from.' ORDER BY x.created_at DESC,x.source,x.id DESC LIMIT '.$perPage.' OFFSET '.(($page-1)*$perPage),$params);
  foreach ($rows as &$row) {
   $data=json_decode((string)$row['payload'],true)?:[];unset($row['payload']);
   $items=[];foreach (is_array($data['items']??null)?$data['items']:[] as $item) if(is_array($item))$items[]=trim(($item['code']??$item['product']??$item['product_code']??$item['service_code']??'').' · '.($item['description']??$item['product_name']??''),' ·');
   $row['item_label']=$items?implode('; ',$items):(string)($data['_labels']['product']??$data['product_name']??$data['service_name']??$data['service_code']??$data['name']??$data['description']??$data['product']??$data['product_code']??$data['customer_code']??$data['supplier_code']??$data['carrier_code']??$data['code']??'');
   $row['erp_number']=$data['_erp_number']??$row['erp_number'];
            $row['requester']=(string)($data['_labels']['requester']??$data['requester']??$data['erp_requester_code']??'');
   if ($row['source']==='document' && $row['status']==='draft') $row['status']=match($data['_portal_approval']['decision']??'pending'){'approved'=>'Aprovado','rejected'=>'Recusado',default=>'Em aprovação'};
            $row['can_approve']=$row['source']==='document' && in_array($row['type'],['requests','requisitions','purchase-orders'],true) && PortalApproval::canApprove($user,(int)$row['actor_id']);
  }
  return compact('rows','total','page','perPage');
 }
 public function companies(User $user): array {
  [$where,$params]=$this->scope($user);
  return $this->db->fetchAllAssociative('SELECT DISTINCT c.id,COALESCE(o.name,c.name) AS company,c.name AS branch,c.branch_code FROM '.$this->source().' WHERE '.$where.' ORDER BY company,branch',$params);
 }
 public function detail(User $user,string $source,int $id,int $company=0): ?array {
  if (!in_array($source,['document','registration'],true)) return null;
  [$where,$params]=$this->scope($user); $params[]=$source; $params[]=$id;
  $row=$this->db->fetchAssociative('SELECT x.*,c.name AS branch,c.branch_code,COALESCE(o.name,c.name) AS company,e.erp_name FROM '.$this->source().' WHERE '.$where.' AND x.source=? AND x.id=?',$params);
  if (!$row || !isset(self::TYPES[$row['type']])) return null;
  if ($company>0 && !$this->db->fetchOne("SELECT 1 FROM erp_connection e JOIN company c ON c.id=e.company_id WHERE e.id=? AND (c.id=? OR (?='registration' AND c.organization_id=(SELECT organization_id FROM company WHERE id=?)))",[$row['connection_id'],$company,$source,$company])) return null;
  $table=$source==='document'?'kflow_document':'kflow_erp_write';
  $row['payload']=OperationalAudit::redact(json_decode((string)$this->db->fetchOne("SELECT payload FROM $table WHERE id=?",[$id]),true) ?: []);
  foreach (array_keys($row['payload']) as $key) if (str_starts_with((string)$key,'_')) unset($row['payload'][$key]);
  $row['events']=$source==='document'?$this->db->fetchAllAssociative('SELECT action,actor_name,actor_id,created_at FROM kflow_process_audit WHERE document_id=? ORDER BY id DESC',[$id]):[];
  if ($source==='registration') {
   $row['events']=$this->db->fetchAllAssociative("SELECT action,user_identifier AS actor_name,0 AS actor_id,created_at FROM audit_logs WHERE entity_type='platform.registration' AND entity_id=? ORDER BY created_at",[(string)$id]);
   $workflow=json_decode((string)$this->db->fetchOne('SELECT workflow FROM kflow_erp_write WHERE id=?',[$id]),true) ?: [];
   foreach ($workflow['history'] ?? [] as $event) $row['events'][]=['action'=>'Etapa: '.(RegistrationFlow::STAGES[$event['stage'] ?? -1] ?? 'Validação').' · '.($event['note'] ?? ''),'actor_name'=>$event['actor'] ?? null,'actor_id'=>$row['actor_id'],'created_at'=>$event['at'] ?? $row['created_at']];
  }
  $row['erp_number']=$source==='document'?$this->db->fetchOne("SELECT string_agg(r->>'number', ', ') FROM kflow_document_verification v CROSS JOIN LATERAL jsonb_array_elements(v.response_refs) r WHERE v.document_id=?",[$id]):null;
  return $row;
 }
}
