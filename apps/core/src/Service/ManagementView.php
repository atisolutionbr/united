<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{ErpConnection,User};
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

/** Reads the local ledger only. Same authorization predicate as Consulta. */
final class ManagementView
{
    private const KINDS=['requests'=>['Solicitação','solicitation'],'requisitions'=>['Requisição','requisition'],'purchase-orders'=>['Ordem de compra','orders'],'product-needs'=>['Necessidade','product_needs']];
    private const STATES=['pending'=>'Em aprovação','approved'=>'Aprovados','rejected'=>'Recusados','processing'=>'Em andamento','confirmed'=>'No ERP','failed'=>'Com erro'];
    public function __construct(private Connection $db,private MovementHistory $history,private KFlowAccess $access) {}

    public function summary(User $user,?ErpConnection $erp, Request $r,?string $only=null): array
    {
        $kinds=array_filter(self::KINDS,fn($p)=>$this->access->can($user,$p[1]));
        $kind=$only??$r->query->getString('kind');
        $q=mb_substr(trim($r->query->getString('q')),0,90);
        $state=$r->query->getString('status');
        $page=max(1,$r->query->getInt($only?'flowpage':'page',1));
        $rows=[];$trend=[];$scale=1;$total=0;$counts=array_fill_keys(array_keys(self::STATES),0);
        if ($erp && $kinds) {
            [$scope,$params]=$this->history->scope($user);
            $allowed=array_keys($kinds);
            $filter='x.connection_id=? AND x.type IN ('.implode(',',array_fill(0,count($allowed),'?')).') AND '.$scope;
            $params=[$erp->getId(),...$allowed,...$params];
            if ($kind==='product-needs' && isset($kinds[$kind])) $filter.=" AND x.payload->>'_product_need_id' IS NOT NULL";
            elseif (isset($kinds[$kind])) { $filter.=' AND x.type=?';$params[]=$kind; }
            if ($q!=='') {
                $filter.=" AND strpos(lower(concat_ws(' ',x.id,x.payload->>'product',x.payload#>>'{items,0,code}',x.payload->>'order_number',x.payload->>'_erp_number',v.response_refs::text,x.payload->>'requester',x.payload#>>'{_department,name}',x.payload->>'_product_need_id',u.username)),lower(?))>0";
                $params[]=ltrim($q,'#');
            }
            $source=" FROM (SELECT x.id,x.type,x.created_at,coalesce(o.name,c.name) AS company,c.name AS branch,c.branch_code,x.payload->>'company_code' AS company_code,
            coalesce(x.payload#>>'{items,0,code}',x.payload->>'product_code') AS code, x.payload->>'supplier_name' AS supplier,x.payload->>'estimated_total' AS amount,
            x.payload->>'item_count' AS items,x.payload#>>'{items,0,delivery_date}' AS expected,
            coalesce(x.payload->>'_erp_number',(SELECT string_agg(ref->>'number',', ') FROM jsonb_array_elements(v.response_refs) ref)) AS erp_number,
            x.payload->>'product' AS product,x.payload->>'requester' AS requester,
                x.payload->>'_product_need_id' AS origin,CASE
                WHEN x.delivery_status IN ('failed','rejected') THEN 'failed'
                WHEN x.delivery_status IN ('confirmed','sent') THEN 'confirmed'
                WHEN x.delivery_status<>'draft' THEN 'processing'
                ELSE COALESCE(x.payload#>>'{_portal_approval,decision}','pending') END AS status
                FROM (SELECT d.*,d.kind AS type,'document' AS source FROM kflow_document d) x
                JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id
                LEFT JOIN branch_organization o ON o.id=c.organization_id LEFT JOIN kflow_document_verification v ON v.document_id=x.id LEFT JOIN app_user u ON u.id=x.actor_id WHERE $filter) s";
            foreach($this->db->fetchAllKeyValue('SELECT status,count(*)'.$source.' GROUP BY status',$params) as $key=>$count) {
                if (isset($counts[$key])) $counts[$key]=(int)$count;
            }
            if (isset($counts[$state])) { $source.=' WHERE s.status=?';$params[]=$state;$total=$counts[$state]; }
            else $total=array_sum($counts);
            if (!$only) {
                $trend=$this->db->fetchAllAssociative("SELECT to_char(z.created_at AT TIME ZONE 'America/Sao_Paulo','YYYY-MM') AS period,
                 count(*) AS qty, count(*) FILTER (WHERE z.status='confirmed') AS confirmed,
                 count(*) FILTER (WHERE z.status='pending') AS pending,
                 SUM(CASE WHEN z.amount ~ '^[0-9]+([.][0-9]+)?$' THEN z.amount::numeric END) AS amount
                 FROM (SELECT s.created_at,s.status,s.amount".$source.") z GROUP BY 1 ORDER BY 1 DESC LIMIT 6",$params);
                $scale=max([1,...array_column($trend,'qty')]);
            }
            $page=min($page,max(1,(int)ceil($total/10)));
            $rows=$this->db->fetchAllAssociative('SELECT s.*'.$source.' ORDER BY s.id DESC LIMIT 10 OFFSET '.(($page-1)*10),$params);
        }
        return ['embedded'=>$only]+compact('trend','scale','counts','kinds','kind','state','q','rows','total','page')+['states'=>self::STATES];
    }
}
