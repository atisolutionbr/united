<?php
namespace App\Controller;
use App\Entity\{ErpConnection,User};
use App\Service\{KFlowAccess,ErpConnectionProfile,IntegrationFields,ProcessGateway,RegistrationFlow,OperationalAudit,ProductSimilarityFinder};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/kflow/erp-write')]
final class ErpWriteController extends AbstractController
{
 public function __construct(private readonly EntityManagerInterface $em,private readonly KFlowAccess $access,private readonly ErpConnectionProfile $profile,private readonly ProcessGateway $gateway,private readonly OperationalAudit $audit,private readonly ProductSimilarityFinder $similarity) {}
 private function connection(): ErpConnection
 {
  $u=$this->getUser(); if (!$u instanceof User) throw $this->createAccessDeniedException();
  $c=$this->em->getRepository(ErpConnection::class)->findOneBy(['company'=>$this->access->activeCompany($u),'erpName'=>$this->access->activeErp($u),'isActive'=>true]);
  if (!$c) throw $this->createNotFoundException('Selecione o ERP ativo.'); return $c;
 }
 /** @return array{id:string,template:string,label:string,fields:array<string,array<string,mixed>>} */
 private function formContext(ErpConnection $c,string $form,string $method,bool $configure=false): array
 {
  $definitions=$this->profile->databaseForms();$settings=$c->getSettingsForMethod($method);$template=$form;$label=$definitions[$form]['label']??'';
  if (!isset($definitions[$template])) foreach ($settings['form_catalog']??[] as $item) if (($item['id']??'')===$form) {$template=(string)($item['template']??'');$label=(string)($item['label']??'');break;}
  if (!isset($definitions[$template])) throw $this->createNotFoundException('Formulário não encontrado nesta conexão.');
  $menu=['products'=>'products','services'=>'services','customers'=>'clients','suppliers'=>'suppliers','carriers'=>'carriers','requests'=>'solicitation','requisitions'=>'requisition'][$template]??'dashboard';
  $u=$this->getUser();if(!$u instanceof User||!$this->access->can($u,$configure?'connections':$menu)) throw $this->createAccessDeniedException();
  return ['id'=>$form,'template'=>$template,'label'=>$label?:$definitions[$template]['label'],'fields'=>IntegrationFields::forForm($settings,$form,$definitions[$template]['fields'])];
 }
 /** @return array<string,mixed> */
 private function proposedWrite(ErpConnection $c,string $form,string $method,string $action): array
 {
  $settings=$c->getSettingsForMethod($method);
  if ('Senior' === $c->getErpName() && 'products' === $form && 'webservice' === $method) {
   $preset=\App\Service\SeniorProductWritePreset::propose($settings,$action);
   if ($preset) return $preset;
  }
  $mapping='database'===$method?($settings['bindings'][$form]['mapping']??[]):($settings['form_mappings'][$form]??[]);
  $config=['method'=>$method,'action'=>$action,'mapping'=>array_filter(is_array($mapping)?$mapping:[])];
  if ('database'===$method) $config['table']=$settings['bindings'][$form]['table']??'';
  if ('webservice'===$method) $config['service_id']=$settings['form_services'][$form]??'';
  return $config;
 }
 private function check(Request $r,string $id): void { if (!$this->isCsrfTokenValid($id,(string)$r->request->get('_token'))) throw $this->createAccessDeniedException('Atualize a página.'); }
 #[Route('/{form}/configure',name:'kflow_write_configure',methods:['GET','POST'])]
 public function configure(string $form,Request $r): Response
 {
  $c=$this->connection();$action=(string)$r->query->get('action','update');
  if (!in_array($action,['insert','update','delete'],true)) throw $this->createNotFoundException();
  $method=(string)$r->query->get('method',$c->getConnectionMethod() ?? 'database');
  if (!in_array($method,['database','api','webservice'],true)) throw $this->createNotFoundException();
  $context=$this->formContext($c,$form,$method,true);$settings=$c->getSettingsForMethod($method);$config=$settings['write_bindings'][$form][$action] ?? $this->proposedWrite($c,$form,$method,$action);$error=null;
  if ($r->isMethod('POST')) {
   $this->check($r,'write-config-'.$form.'-'.$method.'-'.$action);
   try {
    $config=$r->request->all('config');$config['method']=$method;$config['action']=$action;
    $config['mapping']=array_intersect_key($config['mapping'] ?? [],$context['fields']);
    $config=$this->gateway->validateWrite($config);
    $settings['write_bindings'][$form][$action]=$config;$c->setSettingsForMethod($method,$settings);$this->em->flush();
    $this->addFlash('success','Vínculo de gravação salvo. Nenhum registro foi alterado no ERP.');
    return $this->redirectToRoute('kflow_write_configure',['form'=>$form,'method'=>$method,'action'=>$action]);
   } catch (\InvalidArgumentException $e) {$error=$e->getMessage();}
  }
  return $this->render('kflow/write/configure.html.twig',['form'=>$form,'title'=>$context['label'],'config'=>$config,'method'=>$method,'action'=>$action,'fields'=>$context['fields'],'error'=>$error,'isProduct'=>$context['template']==='products','derivationConnection'=>$c,'derivationConfig'=>$c->getSettingsForMethod($c->getConnectionMethod())['derivations']??[]]);
 }
 #[Route('/{form}',name:'kflow_write',methods:['GET','POST'])]
 public function edit(string $form,Request $r): Response
 {
  $c=$this->connection();$method=(string)$r->query->get('method',$c->getConnectionMethod() ?? 'database');$action=(string)$r->query->get('action','update');
  if (!in_array($method,['database','api','webservice'],true)||!in_array($action,['insert','update','delete'],true)) throw $this->createNotFoundException();
  $context=$this->formContext($c,$form,$method);$savedConfig=$c->getSettingsForMethod($method)['write_bindings'][$form][$action] ?? null;$config=$savedConfig??$this->proposedWrite($c,$form,$method,$action);$error=null;$input=$r->query->all('data');$keys=$r->query->all('keys');$similarityReview=null;$sourceDocument=max(0,$r->query->getInt('source_document'));
  if ($r->isMethod('POST')) {
   $this->check($r,'write-'.$form);$input=$r->request->all('data');$keys=$r->request->all('keys');$sourceDocument=max(0,$r->request->getInt('source_document'));
   try {
    if (!$savedConfig) throw new \InvalidArgumentException('Defina e salve os campos autorizados para esta operação antes de enviar ao ERP.');
    $config=$this->gateway->validateWrite($config);$data=[];
    foreach ($r->request->all('selected') as $field) {
     if (!is_string($field)||!isset($config['mapping'][$field])||!is_scalar($input[$field] ?? null)) throw new \InvalidArgumentException('Seleção de campo inválida.');
     $data[$field]=mb_substr((string)$input[$field],0,4000);
    }
    if ($c->getErpName()==='Senior' && isset($data['status']) && !in_array($data['status'],['A','I'],true)) throw new \InvalidArgumentException('Selecione Ativo ou Inativo para a situação do cadastro.');
    if ($action!=='delete'&&!$data) throw new \InvalidArgumentException('Selecione os campos que serão gravados.');
    if ($action==='delete') $data=[];
    $expected=$action==='insert'?[]:ProcessGateway::keys($config);
    if (array_diff($expected,array_keys($keys))||array_diff(array_keys($keys),$expected)) throw new \InvalidArgumentException('Preencha a chave completa.');
    foreach ($keys as $v) if (!is_scalar($v)||trim((string)$v)==='') throw new \InvalidArgumentException('Chave vazia.');
    [$data,$keys]=\App\Service\CatalogWriteScope::enforce($config,$c->getSettingsForMethod($method),$data,$keys);
    $data=ProcessGateway::protectRecordKeys($config,$data,$keys);
    if(($config['preset']??'')===\App\Service\SeniorServiceWrite::PRESET)\App\Service\SeniorServiceWrite::payload($c,$config,$data,$keys);
    if($action==='update'&&!$data)throw new \InvalidArgumentException('Escolha pelo menos um campo que possa ser alterado. Os códigos de identificação são protegidos.');
    $db=$this->em->getConnection();$workflow=RegistrationFlow::initial();
    if ($form==='products'&&$action==='insert') {
     $description=trim((string)($data['product_name']??''));if(mb_strlen($description)<3)throw new \InvalidArgumentException('Informe o nome do produto para verificar cadastros semelhantes.');
     $signature=hash('sha256',json_encode([$c->getId(),$method,$config,$data,$sourceDocument],JSON_THROW_ON_ERROR));$token=(string)$r->request->get('similarity_token');$reviews=$r->getSession()->get('kflow_similarity_reviews',[]);$confirmed=$token!==''&&isset($reviews[$token])&&hash_equals((string)$reviews[$token]['signature'],$signature)&&($reviews[$token]['expires']??0)>=time();
     if($confirmed){$similarityReview=$reviews[$token]['result'];unset($reviews[$token]);$r->getSession()->set('kflow_similarity_reviews',$reviews);}
     else {
      $similarityReview=$this->similarity->inspect($c,$description);
      if(!$similarityReview['checked']||$similarityReview['candidates']){
       $token=bin2hex(random_bytes(24));$reviews=array_filter($reviews,static fn($review)=>($review['expires']??0)>=time());$reviews[$token]=['signature'=>$signature,'result'=>$similarityReview,'expires'=>time()+900];$r->getSession()->set('kflow_similarity_reviews',array_slice($reviews,-30,null,true));$similarityReview['token']=$token;throw new \InvalidArgumentException($similarityReview['message']);
      }
     }
     $workflow['similarity']=['checked'=>(bool)$similarityReview['checked'],'partial'=>(bool)$similarityReview['partial'],'scanned'=>(int)$similarityReview['scanned'],'candidates'=>$similarityReview['candidates'],'confirmed'=>true,'at'=>date(DATE_ATOM)];
     if($sourceDocument>0){$doc=$db->fetchAssociative('SELECT id,payload,actor_id FROM kflow_document WHERE id=? AND connection_id=?',[$sourceDocument,$c->getId()]);if(!$doc||((int)$doc['actor_id']!==$this->getUser()->getId()&&!$this->access->can($this->getUser(),'approval')))throw new \InvalidArgumentException('A solicitação de origem não foi encontrada.');$workflow['source_document']=$sourceDocument;}
    }
    $id=$db->fetchOne('INSERT INTO kflow_erp_write(connection_id,actor_id,form,config,payload,record_keys,request_key,workflow) VALUES (?,?,?,?,?,?,?,?::jsonb) RETURNING id',[$c->getId(),$this->getUser()->getId(),$form,json_encode($config,JSON_THROW_ON_ERROR),json_encode($data,JSON_THROW_ON_ERROR),json_encode($keys,JSON_THROW_ON_ERROR),bin2hex(random_bytes(24)),json_encode($workflow,JSON_THROW_ON_ERROR)]);
    $this->audit->record('registration.created','platform.registration',(string)$id,$c->getCompany()->getId(),[],['form'=>$form,'status'=>'review']);
    if($sourceDocument>0&&isset($doc)){
        $this->registrationStatus((int)$sourceDocument,(int)$c->getId(),(int)$id,'review');
        $this->audit->record('registration.linked','Cadastro de produto',(string)$id,$c->getCompany()?->getId(),[],['document'=>$sourceDocument]);}
    return $this->redirectToRoute('kflow_write_review',['form'=>$form,'id'=>$id]);
   } catch (\InvalidArgumentException $e) {$error=$e->getMessage();}
  }
  $history=$this->em->getConnection()->fetchAllAssociative('SELECT id,status,created_at FROM kflow_erp_write WHERE connection_id=? AND form=? AND actor_id=? ORDER BY id DESC LIMIT 15',[$c->getId(),$form,$this->getUser()->getId()]);
  $selected=$r->isMethod('POST')?$r->request->all('selected'):$r->query->all('selected');if(!$r->isMethod('POST')&&!$selected&&'delete'!==$action)$selected=array_keys($config['mapping']??[]);
  if(!$r->isMethod('POST')&&$context['template']==='services'&&$action==='update')$selected=array_values(array_intersect($selected,array_keys($input)));
  if(isset($config['mapping']['company']))$input['company']=(string)($c->getSettingsForMethod($method)['company_code']??'');
  return $this->render('kflow/write/edit.html.twig',['form'=>$form,'title'=>$context['label'],'method'=>$method,'action'=>$action,'config'=>$config,'configured'=>(bool)$savedConfig,'fields'=>$context['fields'],'input'=>$input,'selected'=>$selected,'keys'=>$keys,'keyFields'=>$savedConfig&&$action!=='insert'?ProcessGateway::keys($config):[],'error'=>$error,'history'=>$history,'similarityReview'=>$similarityReview,'sourceDocument'=>$sourceDocument,'statusOptions'=>$c->getErpName()==='Senior'?['A'=>'Ativo','I'=>'Inativo']:[]]);
 }
 #[Route('/{form}/review/{id}',name:'kflow_write_review',requirements:['id'=>'\d+'],methods:['GET','POST'])]
 public function review(string $form,int $id,Request $r): Response
 {
  $c=$this->connection();$db=$this->em->getConnection();$row=$db->fetchAssociative('SELECT * FROM kflow_erp_write WHERE id=? AND connection_id=? AND form=?',[$id,$c->getId(),$form]);
  if (!$row || ((int) $row['actor_id'] !== $this->getUser()->getId() && !$this->access->can($this->getUser(), 'approval'))) throw $this->createNotFoundException();
  foreach (['config','payload','record_keys'] as $key) $row[$key]=json_decode($row[$key],true,512,JSON_THROW_ON_ERROR);
  $context=$this->formContext($c,$form,$row['config']['method']??($c->getConnectionMethod()??'database'));
  $registration = $form === 'products' && $row['config']['action'] === 'insert';
  $storedWorkflow = $row['workflow'];
  $row['workflow'] = json_decode($storedWorkflow, true, 512, JSON_THROW_ON_ERROR) ?: RegistrationFlow::initial();
  if ($r->isMethod('POST')) {
   $this->check($r,'write-review-'.$id);
   if ($registration && $r->request->get('operation') === 'advance') {
    if (!$this->access->can($this->getUser(), 'approval')) throw $this->createAccessDeniedException();
    try {
     if ($r->request->getInt('stage', -1) !== $row['workflow']['stage']) throw new \InvalidArgumentException('A etapa mudou. Recarregue antes de aprovar.');
     $next = RegistrationFlow::advance($row['workflow'], $this->getUser()->getUserIdentifier(), (string) $r->request->get('note'));
     $db->transactional(function () use ($db, $id, $storedWorkflow, $next, $c, $row): void {
      if (1 !== $db->executeStatement("UPDATE kflow_erp_write SET workflow = ?::jsonb WHERE id = ? AND status = 'review' AND workflow = ?::jsonb", [json_encode($next, JSON_THROW_ON_ERROR), $id, $storedWorkflow])) throw new \InvalidArgumentException('O cadastro foi atualizado. Recarregue antes de aprovar.');
      $this->audit->record('registration.stage', 'Cadastro de produto', (string) $id, $c->getCompany()?->getId(), $row['workflow'], $next);
     });
     $this->addFlash('success', 'Etapa aprovada e registrada.');
    } catch (\InvalidArgumentException $e) { $this->addFlash('warning', $e->getMessage()); }
    return $this->redirectToRoute('kflow_write_review', ['form'=>$form,'id'=>$id]);
   }
   if ($registration && !RegistrationFlow::ready($row['workflow'])) {
    $this->addFlash('warning', 'Conclua as etapas de validação antes de integrar o cadastro ao ERP.');
    return $this->redirectToRoute('kflow_write_review', ['form'=>$form,'id'=>$id]);
   }
   $current=$c->getSettingsForMethod($row['config']['method'])['write_bindings'][$form][$row['config']['action']] ?? [];
   if ($current!==$row['config']) { $this->addFlash('warning','O vínculo mudou. Prepare uma nova revisão antes de enviar.'); return $this->redirectToRoute('kflow_write',['form'=>$form]); }
   try {
    [$row['payload'],$row['record_keys']]=\App\Service\CatalogWriteScope::enforce($row['config'],$c->getSettingsForMethod($row['config']['method']),$row['payload'],$row['record_keys']);
    $row['payload']=ProcessGateway::protectRecordKeys($row['config'],$row['payload'],$row['record_keys']);
   } catch (\InvalidArgumentException $e) {
    $this->addFlash('warning',$e->getMessage());return $this->redirectToRoute('kflow_write_review',['form'=>$form,'id'=>$id]);
   }
   if (1!==$db->executeStatement("UPDATE kflow_erp_write SET status='sending' WHERE id=? AND status='review'",[$id])) { $this->addFlash('warning','Esta operação já foi enviada. Confira seu status.');return $this->redirectToRoute('kflow_write_review',['form'=>$form,'id'=>$id]); }
   try {
    $receipt=$this->gateway->write($c,$row['config'],$row['payload'],$row['record_keys'],$row['request_key']);
    $db->update('kflow_erp_write',['status'=>'confirmed','receipt'=>$receipt],['id'=>$id]);
    if($registration&&!empty($row['workflow']['source_document'])) $this->registrationStatus((int)$row['workflow']['source_document'],(int)$c->getId(),$id,'confirmed');
    $this->audit->record('registration.confirmed','platform.registration',(string)$id,$c->getCompany()->getId(),[],['form'=>$form,'status'=>'confirmed']);
    $c->updateTimestamp();$this->em->flush();
    $this->addFlash('success',$receipt);
   } catch (\Throwable $e) {
    if(($row['config']['preset']??'')===\App\Service\SeniorServiceWrite::PRESET&&$e instanceof \App\Service\ServiceWriteNotSent){
     $db->update('kflow_erp_write',['status'=>'review','receipt'=>$e->getMessage()],['id'=>$id]);
     $this->audit->record('registration.validation_failed','platform.registration',(string)$id,$c->getCompany()->getId(),[],['form'=>$form,'status'=>'review']);
     $this->addFlash('warning',$e->getMessage());return $this->redirectToRoute('kflow_write_review',['form'=>$form,'id'=>$id]);
    }
    $db->update('kflow_erp_write',['status'=>'unconfirmed','receipt'=>'Sem confirmação. Confira no ERP antes de preparar uma nova operação.'],['id'=>$id]);
    if($registration&&!empty($row['workflow']['source_document'])) $this->registrationStatus((int)$row['workflow']['source_document'],(int)$c->getId(),$id,'unconfirmed');
    $this->audit->record('registration.unconfirmed','platform.registration',(string)$id,$c->getCompany()->getId(),[],['form'=>$form,'status'=>'unconfirmed']);
    $this->addFlash('warning','Não houve confirmação. A operação não será repetida automaticamente. Confira o ERP.');
   }
   return $this->redirectToRoute('kflow_write_review',['form'=>$form,'id'=>$id]);
  }
  return $this->render('kflow/write/review.html.twig',['form'=>$form,'row'=>$row,'fields'=>$context['fields'],'erp'=>$c->getErpName(),'registration'=>$registration,'stages'=>RegistrationFlow::STAGES,'ready'=>!$registration || RegistrationFlow::ready($row['workflow'])]);
 }

 private function registrationStatus(int $document, int $connection, int $write, string $status): void
 {
     $db=$this->em->getConnection();
     $db->transactional(function () use ($db,$document,$connection,$write,$status): void {
         $raw=$db->fetchOne('SELECT payload FROM kflow_document WHERE id=? AND connection_id=? FOR UPDATE',[$document,$connection]);
         if (!$raw) return;
         $payload=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
         if ($status!=='review' && (int)($payload['_registration_write_id']??0)!==$write) return;
         $payload['_registration_write_id']=$write;
         $payload['_registration_status']=$status;
         $db->update('kflow_document',['payload'=>json_encode($payload,JSON_THROW_ON_ERROR)],['id'=>$document,'connection_id'=>$connection]);
     });
 }
}
