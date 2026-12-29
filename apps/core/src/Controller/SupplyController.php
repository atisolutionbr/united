<?php
declare(strict_types=1);
namespace App\Controller;

use App\Service\{ElectronicInbox,DepartmentAllocation,InvoiceComparison};
use App\Entity\{User,ErpConnection,CompanyMembership};
use App\Service\{KFlowAccess,MovementHistory,SeniorSupply,PortalApproval,ManagementView,DocumentUpload,InboundInvoice,ApprovalLevels};
use App\Service\Finance\PayableContract;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;

#[Route('/kflow/suprimentos')]
final class SupplyController extends AbstractController
{
    public function __construct(private KFlowAccess $access, private EntityManagerInterface $em, private Connection $db, private MovementHistory $history, private SeniorSupply $senior) {}

    private function unit(string $menu): ErpConnection
    {
        $user=$this->getUser();
        if (!$user instanceof User || !$this->access->can($user,$menu)) throw $this->createAccessDeniedException();
        $name=$this->access->activeErp($user);
        $co=$this->access->activeCompany($user);
        if (!$co || !$name || !in_array($name,$this->access->availableErps($user),true)) throw $this->createAccessDeniedException();
        return $this->em->getRepository(ErpConnection::class)->findOneBy(['company'=>$co,'erpName'=>$name,'isActive'=>true]) ?: throw $this->createNotFoundException();
    }

    #[Route('/ordens',name:'kflow_order_board',methods:['GET'])]
    public function orders(Request $r,ManagementView $management,\App\Service\PurchaseOrderFeed $feed): Response
    {
        $c=$this->unit('orders');
        $states=SeniorSupply::STATES;
        $filters=[];
        foreach (['numOcp','codFor','buyer','item','lineType','origin','sitOcp','datEmiIni','datEmiFim'] as $k)
            $filters[$k]=mb_substr(trim($r->query->getString($k)),0,100);
        if ($r->query->getBoolean('remote')) {
            $data=$feed->page($this->getUser(),$c,$filters,max(1,$r->query->getInt('ocpage',1)),$r->query->getBoolean('refresh'));
            $response=$this->render('kflow/supply/_orders.html.twig',$data+compact('c','states','filters'));
            $response->headers->set('Cache-Control','private, no-store');
            return $response;
        }
        $board=$management->summary($this->getUser(),$c,$r,'purchase-orders');
        return $this->render('kflow/supply/orders.html.twig',compact('c','states','board','filters'));
    }

    #[Route('/carga',name:'kflow_workload',methods:['GET','POST'])]
    public function workload(Request $r): Response
    {
        $c=$this->unit('approval');$actor=$this->getUser();
        $admin=$this->access->isPlatformAdmin($actor);
        if (!$admin && !PortalApproval::canApprove($actor)) throw $this->createAccessDeniedException();
        $weights=[1=>'Simples / recorrente',2=>'Cotação padrão',3=>'Negociação',4=>'Serviço complexo',5=>'Estratégica / crítica'];
        $buyers=[];
        foreach ($this->em->getRepository(CompanyMembership::class)->findBy(['company'=>$c->getCompany(),'isActive'=>true]) as $m) {
            if ($m->getErpConnection() && $m->getErpConnection()!==$c) continue;
            $buyer=$m->getUser();
            if (!array_intersect(['orders','rfq','approval'],$m->getMenuPermissions()) && !$this->access->isPlatformAdmin($buyer)) continue;
            if ($admin || $buyer===$actor || in_array($buyer->getId(),$actor->getApprovalUserIds(),true)) $buyers[$buyer->getId()]=$buyer->getFullName()?:$buyer->getUserIdentifier();
        }
        $token='workload-'.$c->getId();
        [$scope,$args]=$this->history->scope($actor);
        $sql=" FROM (SELECT d.*,kind AS type,'document' AS source FROM kflow_document d) x JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id LEFT JOIN kflow_workload w ON w.document_id=x.id WHERE x.connection_id=? AND x.kind IN ('requests','requisitions','purchase-orders') AND x.delivery_status NOT IN ('sent','confirmed','unconfirmed','sending') AND COALESCE(x.payload#>>'{_portal_approval,decision}','pending')<>'rejected' AND $scope";
        $args=[$c->getId(),...$args];
        $date=$r->query->getString('period');
        if(preg_match('/^\d{4}-(0[1-9]|1[012])$/D',$date)){$sql.=" AND to_char(x.created_at AT TIME ZONE 'America/Sao_Paulo','YYYY-MM')=?";$args[]=$date;}
        if ($r->isMethod('POST')) {
            if (!$admin || !$this->isCsrfTokenValid($token,$r->request->getString('_token'))) throw $this->createAccessDeniedException();
            $id=$r->request->getInt('id');$who=$r->request->getInt('buyer');$weight=$r->request->getInt('weight');
            $due=$r->request->getString('deadline');$why=trim($r->request->getString('reason'));
            if (!isset($buyers[$who],$weights[$weight]) || !$why || (\DateTimeImmutable::createFromFormat('!Y-m-d',$due)?:null)?->format('Y-m-d')!==$due) throw $this->createAccessDeniedException();
            $this->db->transactional(function() use($sql,$args,$id,$who,$weight,$due,$why,$c,$actor) {
                $prev=$this->db->fetchAssociative("SELECT x.id,w.buyer".$sql." AND x.id=? FOR UPDATE OF x",[...$args,$id]);
                if (!$prev) throw $this->createNotFoundException();
                $this->db->executeStatement('INSERT INTO kflow_workload(document_id,buyer,complexity,deadline) VALUES(?,?,?,?) ON CONFLICT(document_id) DO UPDATE SET buyer=EXCLUDED.buyer,complexity=EXCLUDED.complexity,deadline=EXCLUDED.deadline,changed_at=NOW()',[$id,$who,$weight,$due]);
                $this->db->insert('kflow_process_audit',['connection_id'=>$c->getId(),'document_id'=>$id,'actor_id'=>$actor->getId(),'action'=>'workload.assigned','details'=>json_encode(['before'=>$prev['buyer'],'buyer'=>$who,'weight'=>$weight,'deadline'=>$due,'reason'=>mb_substr($why,0,500)],JSON_THROW_ON_ERROR)]);
            });
            $this->addFlash('success','Distribuição registrada no histórico.');
            return $this->redirectToRoute('kflow_workload',['period'=>$date],303);
        }
        $docs=$this->db->fetchAllAssociative("SELECT x.id,x.kind,x.payload->>'product' AS product,x.payload->>'priority' AS priority,x.payload->>'estimated_total' AS amount,x.created_at,w.buyer,w.deadline,w.complexity,COALESCE(x.payload#>>'{_portal_approval,decision}',x.delivery_status) AS state".$sql.' ORDER BY x.created_at,x.id',$args);
        $workloads=[];$total=0;$late=0;$points=0;
        $today=(new \DateTimeImmutable('today',new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        foreach ($docs as $doc) {
            $key=(int)$doc['buyer'];
            $workloads[$key]??=['name'=>$key?($buyers[$key]??'Responsável atribuído'):'Sem comprador','points'=>0,'amount'=>0,'late'=>0,'oldest'=>$doc['created_at'],'docs'=>[]];
            $weight=(int)($doc['complexity']?:1);$points+=$weight;$workloads[$key]['points']+=$weight;
            $lateDoc=$doc['deadline'] && $doc['deadline']<$today;
            if ($lateDoc) {++$workloads[$key]['late'];++$late;}
            $workloads[$key]['amount']+=(float)$doc['amount'];$total+=(float)$doc['amount'];
            $workloads[$key]['docs'][]=$doc+['late'=>$lateDoc];
        }
        uasort($workloads,fn($a,$b)=>$b['points']<=>$a['points']);
        $average=($points-($workloads[0]['points']??0))/max(1,count($buyers));
        return $this->render('kflow/supply/workload.html.twig',compact('workloads','c','weights','buyers','token','total','late','admin','docs','average','points','date'));
    }

    private function invoiceScope(ErpConnection $c): array
    {
        $u=$this->getUser();
        [$where,$args]=$this->history->scope($u);
        $src=" FROM (SELECT id,connection_id,actor_id,'document' AS source,'requests' AS type,detail,state,created_at,events,access_key FROM kflow_inbound) x
            JOIN erp_connection e ON e.id=x.connection_id JOIN company c ON c.id=e.company_id JOIN app_user a ON a.id=x.actor_id
            WHERE x.connection_id=? AND ($where";
        $args=[$c->getId(),...$args];
        if(PortalApproval::canApprove($u)){
            $src.=" OR (x.detail#>'{plan,current}') @> jsonb_build_array(CAST(? AS int)) OR x.detail#>'{plan,trail}' @> jsonb_build_array(jsonb_build_object('actor_id',CAST(? AS int)))";
            array_push($args,$u->getId(),$u->getId());
        }
        return [$src.')',$args];
    }

    #[Route('/recebimento/{id<\d+>}/ordens',name:'kflow_invoice_orders',methods:['GET'])]
    public function invoiceOrders(int $id,\App\Service\PurchaseOrderFeed $feed): Response
    {
        $c=$this->unit('receipts');
        if (!$this->access->can($this->getUser(),'orders')) throw $this->createAccessDeniedException();
        [$src,$args]=$this->invoiceScope($c);
        $row=$this->db->fetchAssociative("SELECT x.detail".$src." AND x.id=? AND x.actor_id=? AND x.state='physical'",[...$args,$id,$this->getUser()->getId()]);
        if (!$row) throw $this->createNotFoundException();
        $data=json_decode($row['detail'],true,64,JSON_THROW_ON_ERROR);
        if (PayableContract::context($c)['scope']!==$data['scope']) throw $this->createAccessDeniedException();
        $headers=['Cache-Control'=>'private, no-store'];
        try {return $this->json(['rows'=>$feed->openOrders($c,$data['tax_id'])],200,$headers);}
        catch (\Throwable) {return $this->json(['error'=>'Consulta de ordens indisponível.'],503,$headers);}
    }

    #[Route('/recebimento/nota',name:'kflow_electronic_note',methods:['GET','POST'])]
    public function note(Request $r,\App\Service\PurchaseOrderFeed $feed): Response
    {
        $c=$this->unit('receipts');
        if ($r->query->getInt('unit')!==$c->getId()) throw $this->createAccessDeniedException();
        $key=$r->query->getString('key');
        $token='electronic-'.$c->getId().'-'.$key;
        $save=$r->isMethod('POST');
        if ($save && (!$this->access->can($this->getUser(),'orders') || !$this->isCsrfTokenValid($token,$r->request->getString('_token')))) throw $this->createAccessDeniedException();
        [$src,$args]=$this->invoiceScope($c);
        $existing=fn()=>$this->db->fetchOne('SELECT x.id'.$src.' AND x.access_key=?',[...$args,$key]);
        if ($id=$existing()) return $this->redirectToRoute('kflow_incoming',['id'=>$id]);
        try {
            $data=$feed->electronicDetail($c,$key,$save);
            $entryError=false;
            try { $entry=$feed->entryByKey($c,$key); }
            catch (\Throwable) { $entry=null; $entryError=true; }
        } catch (\Throwable $e) {
            $this->addFlash('warning',ElectronicInbox::failure($e));
            return $this->redirectToRoute('kflow_incoming');
        }
        $preview=[];$warnings=[];$numbers=trim($r->query->getString('orders',''));
        if ($numbers!=='' && $this->access->can($this->getUser(),'orders')) {
            try {
                $orders=$feed->invoiceOrders($c,preg_split('/[\s,;]+/',$numbers,-1,PREG_SPLIT_NO_EMPTY));
                $preview=InvoiceComparison::differences($data,$orders);
                $warnings=InvoiceComparison::guidance($preview);
                if (!$preview) $preview=['Não foram encontradas diferenças nos campos comparados. Confira também o modelo e a aplicação de cada item.'];
            } catch (\Throwable) { $preview=['Não foi possível conferir as ordens desta filial.']; }
        }
        if ($save && ($entryError || $entry)) {
            $this->addFlash('warning','Registro bloqueado. Confira a entrada no ERP antes de prosseguir.');
            return $this->redirectToRoute('kflow_incoming');
        }
        $revision=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        if ($save && hash_equals($revision,$r->request->getString('revision'))) {
            $user=$this->getUser();
            $event=['action'=>'electronic','actor'=>$user->getUserIdentifier(),'at'=>gmdate('c'),'note'=>'Registro local pela chave do Senior. Sem transmissão.'];
            $id=$this->db->fetchOne("INSERT INTO kflow_inbound(connection_id,actor_id,access_key,state,detail,xml,files,events)
                VALUES(?,?,?,'physical',?,'','{}',?) ON CONFLICT DO NOTHING RETURNING id",
                [$c->getId(),$user->getId(),$key,json_encode($data,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR)])?:$existing();
            if (!$id) $this->addFlash('warning','Nota já registrada na filial. Consulte o responsável.');
            return $this->redirectToRoute('kflow_incoming',$id?['id'=>$id]:[],303);
        }
        if ($save) $this->addFlash('warning','Dados alterados no Senior. Confira a nova versão antes de registrar.');
        return $this->render('kflow/supply/electronic.html.twig',compact('data','token','revision','c','entry','entryError','numbers','preview','warnings'))->setPrivate()->setMaxAge(0);
    }

    #[Route('/recebimento/eletronico',name:'kflow_electronic_inbox',methods:['GET'])]
    public function electronicInbox(Request $r,\App\Service\PurchaseOrderFeed $feed): Response
    {
        $c=$this->unit('receipts');
        if ($r->query->getInt('unit')!==$c->getId()) throw $this->createAccessDeniedException();
        $headers=['Cache-Control'=>'private, no-store'];
        try {
            $result=$feed->electronicInvoices($c,mb_substr($r->query->getString('q'),0,80),$r->query->getString('issued'),$r->query->getInt('page',1),$r->query->getBoolean('refresh'));
        } catch (\Throwable $error) {
            return $this->json(['error'=>ElectronicInbox::failure($error)],503,$headers);
        }
        $keys=array_filter(array_column($result['rows'],'CHVNEL'));
        $matches=[];
        if ($keys) {
            [$src,$args]=$this->invoiceScope($c);
            $list=implode(',',array_fill(0,count($keys),'?'));
            foreach ($this->db->fetchAllAssociative("SELECT x.access_key,x.id,x.detail->>'source' AS origin".$src." AND x.access_key IN ($list)",[...$args,...$keys]) as $local) {
                $matches[$local['access_key']]=$local;
            }
        }
        foreach ($result['rows'] as &$row) {
            $row['detailUrl']=$this->generateUrl('kflow_electronic_note',['unit'=>$c->getId(),'key'=>$row['CHVNEL']??'']);
            if ($local=$matches[$row['CHVNEL']??'']??null) {
                $row['href']=$this->generateUrl('kflow_incoming',['id'=>$local['id']]);
                $row['origin']=$local['origin'];
            }
        }
        unset($row);
        return $this->json($result,200,$headers);
    }

    #[Route('/recebimento',name:'kflow_incoming',methods:['GET','POST'])]
    public function invoices(Request $r,\App\Service\EdocsDownload $download,ApprovalLevels $rules,DepartmentAllocation $departments,\App\Service\PurchaseOrderFeed $feed): Response
    {
        $c=$this->unit('receipts');$user=$this->getUser();$token='invoice-'.$c->getId();
        $states=['physical'=>'Conferência física','fiscal'=>'Conferência fiscal','pending'=>'Em aprovação','rejected'=>'Recusada','approved'=>'Aprovada','sending'=>'Transmitindo','received'=>'XML recebido pelo Senior','review'=>'Conferir no ERP','matched'=>'Localizada no ERP','posted'=>'Fechada no ERP'];
        [$src,$args]=$this->invoiceScope($c);
        if ($r->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($token,$r->request->getString('_token'))) throw $this->createAccessDeniedException();
            $action=$r->request->getString('action');$id=$r->request->getInt('id');
            $reason=mb_substr(trim($r->request->getString('reason')),0,500);
            $event=['at'=>gmdate('c'),'actor'=>$user->getUserIdentifier(),'action'=>$action,'note'=>$reason];
            try {
                $ctx=PayableContract::context($c);
                if ($action==='reopen') {
                    $event['note']='Devolvida à conferência física pelo autor. Exige nova validação e aprovação.';
                    $changed=$this->db->executeStatement("UPDATE kflow_inbound SET state='physical',
                        detail=detail-'plan'-'checked_orders'-'order_errors'-'choices'-'counted',
                        events=events||CAST(? AS jsonb)
                        WHERE id=? AND connection_id=? AND actor_id=? AND state='rejected' AND detail->>'scope'=?",
                        [json_encode([$event],JSON_THROW_ON_ERROR),$id,$c->getId(),$user->getId(),$ctx['scope']]);
                    if (!$changed) throw new \InvalidArgumentException('Apenas o autor pode corrigir uma nota recusada.');
                } elseif ($action==='download' || $action==='complete-xml') {
                    $row=$this->db->fetchAssociative('SELECT x.detail,x.actor_id,x.state'.$src.' AND x.id=?',[...$args,$id]);
                    if (!$row || (int)$row['actor_id']!==$user->getId() || $row['state']!=='physical') throw $this->createAccessDeniedException();
                    $data=json_decode($row['detail'],true);
                    if ($data['scope']!==$ctx['scope']) throw $this->createAccessDeniedException();
                    $op=$r->request->getString('op');
                    if ($action==='complete-xml') {
                        $file=$r->files->get('xml');
                        if (!$file || !$file->isValid() || $file->getSize()>2097152) throw new \InvalidArgumentException('Selecione o XML de até 2 MB.');
                        $body=$file->getContent();$op='XML';
                    } else {
                        if (!(($data['source']??'')==='eDocs' && $op==='BaixarPdf') && (empty($data['electronic']) || ($data['model']??'')!=='55')) throw $this->createAccessDeniedException();
                        $body=$download->fetch($c,$data['key'],$op);
                    }
                    $event['note']=$op.' · Arquivo recebido no portal.';
                    $params=[$c->getId(),$id,$row['detail']];
                    $filter=" WHERE connection_id=? AND id=? AND state='physical' AND detail=CAST(? AS jsonb)";
                    if ($op==='BaixarPdf') {
                        $pdf=DocumentUpload::bytes($body,true);
                        $data['files'][]='danfe';
                        $changed=$this->db->executeStatement("UPDATE kflow_inbound SET files=files||CAST(? AS jsonb),detail=?,events=events||CAST(? AS jsonb)".$filter." AND NOT jsonb_exists(files,'danfe')",[json_encode(['danfe'=>$pdf]),json_encode($data),json_encode([$event]),...$params]);
                    } else {
                        $parsed=InboundInvoice::parse($body,(string)$c->getCompany()->getDocument(),$ctx['environment']);
                        if ($parsed['key']!==$data['key'] || (float)$parsed['total']!==(float)$data['total']) throw new \InvalidArgumentException('Chave ou valor diferente do registro atual.');
                        if (!empty($data['pdf_only'])) {
                            if (!empty($data['order']) && $parsed['orders']) throw new \InvalidArgumentException('O XML já informa um pedido. Confira a OC vinculada antes de substituir os itens.');
                            $data=array_replace($data,$parsed,['source'=>'DANFE + XML','pdf_only'=>false]);
                            unset($data['checked_orders'],$data['choices'],$data['order_errors']);
                        }
                        $data['has_xml']=true;$data['xml_digest']=hash('sha256',$body);
                        $changed=$this->db->executeStatement("UPDATE kflow_inbound SET xml=?,detail=?,events=events||CAST(? AS jsonb)".$filter." AND xml=''",[$body,json_encode($data),json_encode([$event]),...$params]);
                    }
                    if (!$changed) throw new \InvalidArgumentException('Arquivo já existente ou etapa alterada. Reabra o registro.');
                } elseif ($action==='attach') {
                    $row=$this->db->fetchAssociative('SELECT x.detail,x.state,x.actor_id'.$src.' AND x.id=?',[...$args,$id]);
                    if (!$row || (int)$row['actor_id']!==$user->getId() || $row['state']!=='physical') throw $this->createAccessDeniedException();
                    $data=json_decode($row['detail'],true,64,JSON_THROW_ON_ERROR);
                    if ((empty($data['electronic']) && ($data['source']??'')!=='eDocs') || $data['scope']!==$ctx['scope']) throw $this->createAccessDeniedException();
                    $pdf=DocumentUpload::read($r->files->get('danfe'),true);
                    if (!$pdf || in_array('danfe',$data['files'],true)) throw new \InvalidArgumentException('Selecione um PDF para uma nota ainda sem DANFE.');
                    $data['files'][]='danfe';
                    $changed=$this->db->executeStatement("UPDATE kflow_inbound SET files=files||CAST(? AS jsonb),detail=?,events=events||CAST(? AS jsonb) WHERE connection_id=? AND id=? AND state='physical' AND detail=CAST(? AS jsonb)",[json_encode(['danfe'=>$pdf],JSON_THROW_ON_ERROR),json_encode($data,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR),$c->getId(),$id,$row['detail']]);
                    if (!$changed) throw new \InvalidArgumentException('A nota mudou. Confira novamente.');
                } elseif (in_array($action,['upload','pdf-only','edocs'],true)) {
                    if ($action==='edocs') {
                        $key=preg_replace('/\s/','',$r->request->getString('key'));
                        $xml=$download->fetch($c,$key,'BaixarXmlv2');
                        $data=InboundInvoice::parse($xml,(string)$c->getCompany()->getDocument(),$ctx['environment']);
                        $data+=['source'=>'eDocs','scope'=>$ctx['scope'],'xml_digest'=>hash('sha256',$xml),'files'=>[]];
                        $files=[];
                        $event['note']='XML obtido pela chave no eDocs.';
                    } else {
                    if ($action==='pdf-only') {
                        $pdf=DocumentUpload::read($r->files->get('danfe'),true);
                        if (!$pdf) throw new \InvalidArgumentException('Selecione o DANFE em PDF.');
                        $data=\App\Service\InvoiceOrigin::manual($r->request->all('manual'),(string)$c->getCompany()->getDocument());
                        $data+=['source'=>'DANFE manual','scope'=>$ctx['scope'],'files'=>['danfe']];
                        $xml='';$files=['danfe'=>$pdf];
                    } else {
                    $file=$r->files->get('xml');
                    if (!$file || !$file->isValid() || $file->getSize()>2097152) throw new \InvalidArgumentException('Selecione o XML de até 2 MB.');
                    $xml=$file->getContent();
                    $data=InboundInvoice::parse($xml,(string)$c->getCompany()->getDocument(),$ctx['environment']);
                    $data['xml_digest']=hash('sha256',$xml);
                    $data['source']='Upload manual';$data['scope']=$ctx['scope'];
                    $files=[];
                    foreach (['danfe','oc','req'] as $name) if ($f=DocumentUpload::read($r->files->get($name),true)) $files[$name]=$f;
                    $data['files']=array_keys($files);
                    foreach (['order'=>'purchase-orders','request'=>'requests','requisition'=>'requisitions'] as $key=>$kind) {
                        if (!($doc=$r->request->getInt($key))) continue;
                        $author=$this->db->fetchOne('SELECT actor_id FROM kflow_document WHERE id=? AND kind=? AND connection_id=?',[$doc,$kind,$c->getId()]);
                        if (!$author || !$this->history->canRead($user,$c->getId(),(int)$author)) throw new \InvalidArgumentException('Documento da compra não encontrado na filial ou sem acesso.');
                        $data[$key]=$doc;
                    }
                    }
                    }
                    $id=$this->db->fetchOne("INSERT INTO kflow_inbound(connection_id,actor_id,access_key,state,detail,xml,files,events) VALUES(?,?,?,'physical',?,?,?,?) ON CONFLICT DO NOTHING RETURNING id",[$c->getId(),$user->getId(),$data['key'],json_encode($data,JSON_THROW_ON_ERROR),$xml,json_encode($files,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR)]);
                    if (!$id) {
                    $previous=$this->db->fetchAssociative('SELECT x.id,x.detail'.$src.' AND x.access_key=?',[...$args,$data['key']]);
                    if (!$previous) throw new \InvalidArgumentException('Essa chave já foi registrada na filial.');
                    $origin=json_decode($previous['detail'],true)['source']??'';
                    $this->addFlash('warning',strcasecmp($origin,'edocs')===0?'NF já importada via eDocs.':'NF já importada. Confira o registro existente.');
                    return $this->redirectToRoute('kflow_incoming',['id'=>$previous['id']]);
                }
                } elseif ($action==='link-orders') {
                $row=$this->db->fetchAssociative('SELECT x.detail,x.state,x.actor_id'.$src.' AND x.id=?',[...$args,$id]);
                if (!$row || (int)$row['actor_id']!==$user->getId() || $row['state']!=='physical' || !$this->access->can($user,'orders')) throw $this->createAccessDeniedException();
                $data=json_decode($row['detail'],true,64,JSON_THROW_ON_ERROR);
                if ($ctx['scope']!==$data['scope']) throw new \InvalidArgumentException('Confira o ambiente ativo.');
                $numbers=preg_split('/[\s,;]+/',trim($r->request->getString('numbers')),-1,PREG_SPLIT_NO_EMPTY);
                if (!empty($data['order'])) {
                    $doc=$this->db->fetchAssociative("SELECT delivery_status,receipt,payload FROM kflow_document WHERE id=? AND kind='purchase-orders' AND connection_id=?",[$data['order'],$c->getId()]);
                    $number=$doc?\App\Service\InvoiceOrigin::confirmed($doc):null;
                    if (!$number || array_values($numbers)!==[$number]) throw new \InvalidArgumentException('Aguarde a aprovação e a confirmação da OC vinculada no ERP. Utilize o número confirmado.');
                }
                try { $orders=$feed->invoiceOrders($c,$numbers); }
                catch (\InvalidArgumentException $e) {throw $e;}
                catch (\Throwable) {throw new \InvalidArgumentException('Não foi possível localizar e conferir todas as ordens nesta filial.');}
                if (!empty($data['electronic'])) {
                    try {
                        if ($feed->entryByKey($c,$data['key'])) throw new \LogicException();
                        $fresh=$feed->electronicDetail($c,$data['key'],true);
                    } catch (\Throwable) {
                        throw new \InvalidArgumentException('A nota já tem entrada ou não foi possível confirmar os dados. Confira a chave no Senior.');
                    }
                    $data['items']=$fresh['items'];
                    $data['total']=$fresh['total'];
                }
                $data=InvoiceComparison::associate($data,$orders,$r->request->all('map'));
                $errors=InvoiceComparison::differences($data,$orders);
                $data['checked_orders']=array_column($orders,'NUMOCP');
                $data['order_errors']=$errors;
                $event['orders']=$data['checked_orders'];
                $event['note']='OC '.implode(', ',$data['checked_orders']).' · '.($errors?'revisar divergências':'itens conferidos');
                $event['result']=$errors?'divergent':'matched';
                $changed=$this->db->executeStatement("UPDATE kflow_inbound SET detail=?,events=events||CAST(? AS jsonb) WHERE id=? AND connection_id=? AND state='physical' AND detail=CAST(? AS jsonb)",[json_encode($data,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR),$id,$c->getId(),$row['detail']]);
                if (!$changed) throw new \InvalidArgumentException('A nota mudou. Confira novamente.');
                $this->addFlash($errors?'warning':'success',$errors?'Há divergências. Revise as ordens indicadas.':'Conferência de itens concluída. Confira também os valores fiscais e o total da nota.');
                return $this->redirectToRoute('kflow_incoming',['id'=>$id]);
            } elseif ($action==='lookup') {
                    $row=$this->db->fetchAssociative('SELECT x.detail,x.state'.$src.' AND x.id=?',[...$args,$id]);
                    if (!$row) throw $this->createNotFoundException();
                    $data=json_decode($row['detail'],true,64,JSON_THROW_ON_ERROR);
                    if ($ctx['scope']!==$data['scope']) throw new \InvalidArgumentException('O ambiente da filial mudou.');
                    try {
                        $found=$feed->entryByKey($c,$data['key']);
                        // F000INE is already received. Only the exact entry key confirms it.
                        if (!$found && empty($data['electronic'])) $found=$this->senior->invoice($c,$data);
                    }
                    catch (\Throwable) {throw new \InvalidArgumentException('O Senior não concluiu a consulta de NF de entrada. Confira a permissão ConsultarGeral.');}
                    if (!$found) throw new \InvalidArgumentException('Sem confirmação para esta chave na filial. A etapa foi mantida. Não repita a transmissão.');
                    $event['note']='NF '.$found['number'].' · '.$found['label'];
                    $next=$found['status']===2?'posted':'matched';
                    $updated=$this->db->executeStatement("UPDATE kflow_inbound SET state=?,detail=jsonb_set(detail,'{erp}',CAST(? AS jsonb)),events=events || CAST(? AS jsonb) WHERE id=? AND connection_id=? AND state=? AND state<>'sending'",[$next,json_encode($found,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR),$id,$c->getId(),$row['state']]);
                    if(!$updated) throw new \InvalidArgumentException('A nota mudou de etapa. Consulte novamente.');
                } else {
                    if (in_array($action,['fiscal','approve'],true)) {
                        $before=$this->db->fetchOne('SELECT x.detail'.$src.' AND x.id=?',[...$args,$id]);
                        if (!$before) throw $this->createNotFoundException();
                        $saved=json_decode($before,true,64,JSON_THROW_ON_ERROR);
                        if (!empty($saved['electronic'])) {
                            try {
                                $exists=$feed->entryByKey($c,$saved['key']);
                                $orders=$feed->invoiceOrders($c,$saved['checked_orders']??[]);
                            } catch (\Throwable) {
                                throw new \InvalidArgumentException('Não foi possível reconferir a entrada e as ordens. Decisão preservada.');
                            }
                            if ($exists || InvoiceComparison::differences($saved,$orders))
                                throw new \InvalidArgumentException('Entrada localizada ou ordens divergentes. Confira o documento antes de continuar.');
                        }
                    }
                    if ($action==='send') {
                        $pending=$this->db->fetchOne("SELECT x.detail".$src." AND x.id=? AND x.state='approved'",[...$args,$id]);
                        if (!$pending) throw $this->createAccessDeniedException();
                        $target=json_decode($pending,true,64,JSON_THROW_ON_ERROR);
                        if ($ctx['scope']!==$target['scope'] || !empty($target['pdf_only']) || !empty($target['electronic'])) throw new \InvalidArgumentException('Confira a nota já recebida pelo Senior. Não repita o envio.');
                        try {
                            $inbox=$feed->electronicInvoices($c,$target['key'],'',1,true);
                            $duplicate=$inbox['total']>0 || $feed->entryByKey($c,$target['key'])!==null || $this->senior->invoice($c,$target)!==null;
                            $orders=$feed->invoiceOrders($c,$target['checked_orders']??[]);
                            $errors=InvoiceComparison::differences($target,$orders);
                        } catch (\Throwable) {throw new \InvalidArgumentException('Não foi possível verificar a chave e as ordens no Senior. Nenhum envio realizado.');}
                        if ($duplicate || $errors) throw new \InvalidArgumentException($duplicate?'Nota já localizada no Senior. Não repita o envio.':'Ordens divergentes. Não foi realizado o envio.');
                    }
                    $xml=$this->db->transactional(function() use($c,$id,$src,$args,$action,$user,$event,$ctx,$reason,$r,$rules,$departments) {
                        $row=$this->db->fetchAssociative('SELECT x.*'.$src.' AND x.id=? FOR UPDATE OF x',[...$args,$id]);
                        if (!$row) throw $this->createNotFoundException();
                        $data=json_decode($row['detail'],true,64,JSON_THROW_ON_ERROR);
                        if ($data['scope']!==$ctx['scope']) throw new \InvalidArgumentException('O ambiente da filial mudou. Revise o vínculo.');
                        $author=(int)$row['actor_id'];$xml=null;
                        if ($row['state']==='physical' && $action==='physical') {
                            if ($author!==$user->getId()) throw $this->createAccessDeniedException();
                            $centers=$r->request->all('department');
                            $available=$departments->options($c,$user);
                            foreach ($data['items'] as $i=>$item) {
                                $choice=(string)($centers[$i]??'');
                                if (!$choice && !$available) continue;
                                $selected=array_filter($available,static fn($d)=>$choice===$d['id'].'-'.$d['revision']);
                                if (!$selected) throw new \InvalidArgumentException('Selecione um departamento autorizado para o item '.($i+1).'.');
                                $data['items'][$i]['center']=reset($selected)['cost_center'];
                            }
                            if (empty($data['checked_orders'])) throw new \InvalidArgumentException('Confira as ordens da nota antes de avançar.');
                            if (!empty($data['order_errors'])) throw new \InvalidArgumentException('Resolva a divergência das ordens antes de prosseguir.');
                    $quantities=$r->request->all('qty');
                            foreach ($data['items'] as $n=>$item) {
                                $q=str_replace(',','.',(string)($quantities[$n]??''));
                                if(!preg_match('/^\d+(\.\d{1,4})?$/D',$q) || abs((float)$q-(float)$item['qCom'])>0.00001)
                                    throw new \InvalidArgumentException('Divergência de quantidade no item '.($n+1).'. Confira antes de avançar.');
                            }
                            $data['counted']=$quantities;$next='fiscal';
                        } elseif ($row['state']==='fiscal' && $action==='fiscal') {
                            if (!$reason || !$r->request->getBoolean('checked')) throw new \InvalidArgumentException('Registre o resultado da conferência fiscal e da ordem.');
                            $data['plan']=$rules->start($c->getId(),'receipts',$author,['estimated_total'=>$data['total']]);
                            $next='pending';
                        } elseif ($row['state']==='pending' && in_array($action,['approve','reject'],true)) {
                            $plan=$data['plan']??null;
                            if (!PortalApproval::canApprove($user,$plan?null:$author)) throw $this->createAccessDeniedException();
                            if ($action==='reject' && !$reason) throw new \InvalidArgumentException('Informe o motivo da recusa.');
                            if ($plan) $data['plan']=ApprovalLevels::decide($plan,$user,$r->request->getString('step'),$action==='approve',$reason);
                            $next=$action==='reject'?'rejected':(!empty($data['plan']['current'])?'pending':'approved');
                        } elseif ($row['state']==='approved' && $action==='send' && $r->request->getBoolean('confirmed')) {
                            if ($author!==$user->getId() && !PortalApproval::canApprove($user,$author) && !in_array($user->getId(),array_column($data['plan']['trail']??[],'actor_id'),true)) throw $this->createAccessDeniedException();
                            if (!empty($data['pdf_only']) || !empty($data['electronic'])) throw new \InvalidArgumentException('Nota sem XML disponível ou já recebida pelo Senior. Use Conferir NF no ERP.');
                            SeniorSupply::wsdl($c,true);
                            $xml=$this->db->fetchOne('SELECT xml FROM kflow_inbound WHERE id=?',[$id]);
                            InboundInvoice::parse($xml,(string)$c->getCompany()->getDocument(),$ctx['environment']);
                            $next='sending';
                        } else throw new \InvalidArgumentException('Etapa já concluída ou operação inválida. Atualize a consulta.');
                        $this->db->executeStatement('UPDATE kflow_inbound SET state=?, detail=?, events=events || CAST(? AS jsonb) WHERE id=?',[$next,json_encode($data,JSON_THROW_ON_ERROR),json_encode([$event],JSON_THROW_ON_ERROR),$id]);
                        return $xml;
                    });
                    if ($xml!==null) {
                        try {$ok=$this->senior->receive($c,$xml);}catch(\Throwable){$ok=false;}
                        $state=$ok?'received':'review';
                        $event['action']=$state;$event['at']=gmdate('c');$event['note']=$ok?'Receber retornou OK. Confira a efetivação fiscal.':'Resposta inconclusiva. Envio bloqueado para evitar duplicidade.';
                        $this->db->executeStatement("UPDATE kflow_inbound SET state=?,events=events || CAST(? AS jsonb) WHERE id=? AND state='sending'",[$state,json_encode([$event],JSON_THROW_ON_ERROR),$id]);
                    }
                }
                $this->addFlash('success','Histórico atualizado. Confira a etapa da nota.');
            } catch(\InvalidArgumentException $e){$this->addFlash('warning',$e->getMessage());}
            return $this->redirectToRoute('kflow_incoming',$id?['id'=>$id]:[],303);
        }
        $id=$r->query->getInt('id');$q=mb_substr(trim($r->query->getString('q')),0,80);$state=$r->query->getString('state');
        if($id){$src.=' AND x.id=?';$args[]=$id;}
        $issued=$r->query->getString('issued');
        if ($issued!=='') { $src.=" AND left(x.detail->>'issued',10)=?";$args[]=$issued; }
        if (preg_match('~^[0-9./ -]+$~',$q) && strlen(preg_replace('~\D~','',$q))===14) $q=preg_replace('~\D~','',$q);
        if($state){$src.=' AND x.state=?';$args[]=$state;}
        if($q!==''){$src.=" AND strpos(lower(concat_ws(' ',x.access_key,x.detail->>'number',x.detail->>'supplier',x.detail->>'tax_id',x.detail->>'orders',x.detail->>'checked_orders',x.detail->>'order')),lower(?))>0";$args[]=$q;}
        $total=(int)$this->db->fetchOne('SELECT count(*)'.$src,$args);
        $page=min(max(1,(int)ceil($total/10)),max(1,$r->query->getInt('page',1)));
        $rows=$this->db->fetchAllAssociative('SELECT x.*,a.username'.$src.' ORDER BY x.id DESC LIMIT 10 OFFSET '.(($page-1)*10),$args);
        $orderIds=[];
        foreach ($rows as $record) {
            $oid=(int)(json_decode($record['detail'],true)['order']??0);
            if ($oid) $orderIds[$oid]=$oid;
        }
        $linked=$orderIds?$this->db->fetchAllAssociativeIndexed("SELECT id,delivery_status,receipt,payload FROM kflow_document WHERE connection_id=? AND kind='purchase-orders' AND id IN (".implode(',',$orderIds).")",[$c->getId()]):[];
        foreach($rows as &$row){
            $row['d']=json_decode($row['detail'],true);
            $row['createOrder']=$row['state']==='physical' && (int)$row['actor_id']===$user->getId() && \App\Service\InvoiceOrigin::eligible($row['d']);
            $row['confirmedOrder']=null;
            if (!empty($row['d']['order'])) {
                $doc=$linked[$row['d']['order']]??null;
                if ($doc) $row['confirmedOrder']=\App\Service\InvoiceOrigin::confirmed($doc);
            }
            $row['warnings']=InvoiceComparison::guidance($row['d']['order_errors']??[]);$row['trail']=json_decode($row['events'],true);
            $plan=$row['d']['plan']??null;
            $row['can']=$plan?PortalApproval::canApprove($user)&&in_array($user->getId(),$plan['current'],true):PortalApproval::canApprove($user,(int)$row['actor_id']);
        }
        unset($row);
        $options=$departments->options($c,$user);
        return $this->render('kflow/supply/receipts.html.twig',compact('options','rows','states','state','page','id','q','token','total','c'));
    }

    #[Route('/recebimento/{id}/{file}',name:'kflow_incoming_file',requirements:['id'=>'\d+','file'=>'xml|danfe|oc|req'],methods:['GET'])]
    public function download(int $id,string $file,Request $r): Response
    {
        $c=$this->unit('receipts');[$src,$args]=$this->invoiceScope($c);
        if (!$this->db->fetchOne('SELECT 1'.$src.' AND x.id=?',[...$args,$id])) throw $this->createNotFoundException();
        $row=$this->db->fetchAssociative('SELECT xml,files FROM kflow_inbound WHERE id=? AND connection_id=?',[$id,$c->getId()]);
        if ($file==='xml' && empty($row['xml'])) throw $this->createNotFoundException();
        if ($file==='xml') return new Response($row['xml'],200,['Content-Type'=>'application/xml','Content-Disposition'=>'attachment; filename="nf-'.$id.'.xml"','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
        $f=json_decode($row['files'],true)[$file]??throw $this->createNotFoundException();
        return DocumentUpload::view($f,$file.'-'.$id,$r->query->getBoolean('download'));
    }
}
