<?php
namespace App\Controller;
use App\Entity\User;
use App\Service\{MovementHistory,KFlowAccess,OperationalAudit};
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
#[IsGranted('ROLE_USER')]
final class MovementHistoryController extends AbstractController
{
 public function __construct(private readonly MovementHistory $history,private readonly Connection $db,private readonly KFlowAccess $access,private readonly OperationalAudit $audit) {}
 #[Route('/kflow/consulta',name:'kflow_movement_history',methods:['GET'])]
 public function index(Request $r,\App\Service\PurchaseDraft $drafts): Response {
  $user=$this->getUser(); if (!$user instanceof User) throw $this->createAccessDeniedException();
  $type=(string)$r->query->get('type',''); $company=$this->access->activeCompany($user)?->getId();
  if (!$company) throw $this->createAccessDeniedException('Selecione uma empresa e filial autorizadas.');
  $author=mb_substr(trim((string)$r->query->get('author','')),0,191);
  try { $filters=MovementHistory::filters($r->query->all()); }
  catch (\InvalidArgumentException $e) { throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException($e->getMessage()); }
  $personal=[];
  $erp=$this->access->activeErp($user);
  if ($erp && in_array($erp,$this->access->availableErps($user),true)) {
   $cid=(int)$this->db->fetchOne('SELECT id FROM erp_connection WHERE company_id=? AND erp_name=? AND is_active=true ORDER BY id LIMIT 1',[$company,$erp]);
   foreach(['requests'=>'solicitation','requisitions'=>'requisition','product-needs'=>'product_needs','purchase-orders'=>'orders'] as $kind=>$menu) {
    if (!$cid || ($type!=='' && $type!==$kind) || !$this->access->can($user,$menu)) continue;
    foreach ($drafts->listing([$cid,$user->getId(),$kind,0]) as $d) $personal[]=$d+['kind'=>$kind];
   }
   usort($personal,fn($a,$b)=>strcmp($b['updated_at'],$a['updated_at']));
  }
  return $this->render('kflow/history/index.html.twig',['personalDrafts'=>$personal]+$this->history->search($user,$type,$r->query->getInt('page',1),$company,$author,$filters)+['types'=>MovementHistory::TYPES,'type'=>$type,'company'=>$company,'author'=>$author,'filters'=>$filters]);
 }
 #[Route('/kflow/consulta/{source}/{id}',name:'kflow_movement_detail',requirements:['source'=>'document|registration','id'=>'\\d+'],methods:['GET'])]
 public function detail(string $source,int $id): Response {
  $user=$this->getUser(); if (!$user instanceof User) throw $this->createAccessDeniedException();
  if (!$this->access->activeCompany($user)) throw $this->createAccessDeniedException();
  $record=$this->history->detail($user,$source,$id,$this->access->activeCompany($user)?->getId() ?? -1); if (!$record) throw $this->createNotFoundException();
  return $this->render('kflow/history/detail.html.twig',['record'=>$record,'types'=>MovementHistory::TYPES]);
 }
 #[Route('/kflow/consulta-resumo/{type}',name:'kflow_movement_daily',methods:['GET'])]
 public function daily(string $type,Request $r): Response {
  $user=$this->getUser();if (!$user instanceof User || !isset(MovementHistory::TYPES[$type])) throw $this->createNotFoundException();
  $company=$this->access->activeCompany($user)?->getId();if(!$company)throw $this->createAccessDeniedException();
  $today=MovementHistory::today();
  $result=$this->history->search($user,$type,$r->query->getInt('page',1),$company,'',['date_from'=>$today,'date_to'=>$today],5);
  $response=$this->render($r->isXmlHttpRequest()?'kflow/history/_daily.html.twig':'kflow/history/daily.html.twig',['daily'=>$result,'historyType'=>$type]);
  $response->headers->set('Cache-Control','private, no-store');return $response;
 }
 #[Route('/kflow/users/company-administrators',name:'kflow_company_administrators',methods:['GET','POST'])]
 public function administrators(Request $r): Response {
  $user=$this->getUser(); if (!$user instanceof User || !$this->access->canGovern($user)) throw $this->createAccessDeniedException();
  $global=$this->access->isKAdmin($user);
  $org=$this->access->activeCompany($user)?->getOrganization()?->getId();
  $users=$global ? $this->db->fetchAllAssociative('SELECT id,username FROM app_user ORDER BY username') :
    $this->db->fetchAllAssociative("SELECT DISTINCT u.id,u.username FROM app_user u
      JOIN company_membership m ON m.user_id=u.id JOIN company c ON m.company_id=c.id
      WHERE c.organization_id=? AND m.is_active AND c.is_active AND u.id IN (?)
      AND lower(u.username) NOT IN ('kadmin','kflow360') AND u.id<>? ORDER BY u.username",
      [$org,$user->getManagedUserIds(),$user->getId()],[\Doctrine\DBAL\ParameterType::INTEGER,\Doctrine\DBAL\ArrayParameterType::INTEGER,\Doctrine\DBAL\ParameterType::INTEGER]);
  $allowed=array_map('intval',array_column($users,'id'));
  $scopes=$this->db->fetchAllAssociative("SELECT 'o:'||id AS key,name AS label FROM branch_organization UNION ALL SELECT 'c:'||id,name FROM company WHERE organization_id IS NULL ORDER BY label");
  if (!$global) $scopes=array_filter($scopes,fn($scope)=>$scope['key']==='o:'.$org);
  if ($r->isMethod('POST')) {
   if (!$this->isCsrfTokenValid('company-administrators',(string)$r->request->get('_token'))) throw $this->createAccessDeniedException();
   $id=$r->request->getInt('user_id');
   if (!in_array($id,$allowed,true) || array_diff($r->request->all('scopes'),array_column($scopes,'key'))) throw $this->createNotFoundException();
   $keys=array_values(array_intersect(array_column($scopes,'key'),$r->request->all('scopes')));
   $this->db->transactional(function() use ($id,$keys,$user,$global,$org) {
    $before=$this->db->fetchAllAssociative('SELECT organization_id,company_id FROM kflow_company_admin WHERE user_id=?',[$id]);
    if (!$global) $before=array_values(array_filter($before,fn($row)=>(int)$row['organization_id']===$org));
    $this->db->delete('kflow_company_admin',$global?['user_id'=>$id]:['user_id'=>$id,'organization_id'=>$org]);
    foreach ($keys as $key) { [$kind,$scope]=explode(':',$key); $this->db->insert('kflow_company_admin',['user_id'=>$id,'organization_id'=>$kind==='o'?(int)$scope:null,'company_id'=>$kind==='c'?(int)$scope:null,'granted_by'=>$user->getId()]); }
    $this->audit->record('company.admin.updated','user',(string)$id,null,$before,['scopes'=>$keys]);
   });
   $this->addFlash('success','Permissões de consulta da empresa salvas.');
   return $this->redirectToRoute('kflow_company_administrators',['user'=>$id]);
  }
  $selected=max(0,$r->query->getInt('user'));
  if ($selected && !in_array($selected,$allowed,true)) throw $this->createAccessDeniedException();
  $grants=$this->db->fetchFirstColumn("SELECT CASE WHEN organization_id IS NOT NULL THEN 'o:'||organization_id ELSE 'c:'||company_id END FROM kflow_company_admin WHERE user_id=?",[$selected]);
  return $this->render('kflow/history/administrators.html.twig',['users'=>$users,'scopes'=>$scopes,'selected'=>$selected,'grants'=>array_intersect($grants,array_column($scopes,'key'))]);
 }
}
