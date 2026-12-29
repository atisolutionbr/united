<?php
namespace App\Controller;
use App\Entity\{User,ErpConnection};
use App\Service\{KFlowAccess,ItemPhotoImage,OperationalAudit};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response,JsonResponse};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
#[IsGranted('ROLE_USER')]
#[Route('/kflow/item-photos')]
final class ItemPhotoController extends AbstractController
{
 public function __construct(private readonly KFlowAccess $access,private readonly EntityManagerInterface $em,private readonly Connection $db,private readonly OperationalAudit $audit,private readonly CsrfTokenManagerInterface $csrf){}
 private function context(string $kind,bool $write=false):array{
  $user=$this->getUser();if(!$user instanceof User||!in_array($kind,['product','service'],true))throw $this->createAccessDeniedException();
  $menus=$write?[$kind==='product'?'products':'services']:[$kind==='product'?'products':'services','solicitation','requisition','orders','product_needs','approval'];
  if(!array_filter($menus,fn($menu)=>$this->access->can($user,$menu)))throw $this->createAccessDeniedException();
  $company=$this->access->activeCompany($user);$erp=$this->access->activeErp($user);
  $c=$this->em->getRepository(ErpConnection::class)->findOneBy(['company'=>$company,'erpName'=>$erp,'isActive'=>true]);
  if(!$company||!$c)throw $this->createNotFoundException('Selecione a empresa e o ERP.');
  $code=trim((string)($c->getSettingsForMethod($c->getConnectionMethod())['company_code']??''));
  $owner=$company->getOrganization()?->getId()?'organization:'.$company->getOrganization()->getId():'company:'.$company->getId();
  return [hash('sha256',json_encode([$owner,$erp,$code?:'local:'.$company->getId()])),$company->getId(),$user->getId()];
 }
 private function code(Request $r):string{$code=trim((string)$r->get('code'));if($code===''||mb_strlen($code)>80||preg_match('/[\x00-\x1f]/',$code))throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Código de item inválido.');return $code;}
 #[Route('/{kind}/manifest',methods:['GET'])]
 public function manifest(string $kind,Request $r):JsonResponse{
  [$scope]=$this->context($kind);$codes=array_values(array_unique(array_filter($r->query->all('codes'),fn($code)=>is_string($code)&&mb_strlen($code)<=80)));
  if(count($codes)>100)throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Consulte até 100 fotos por lote.');
  $token=$this->csrf->getToken('item-photo-'.$kind)->getValue();$canUpload=$this->access->can($this->getUser(),$kind==='product'?'products':'services');$r->getSession()->save();$photos=[];
  if($codes){$rows=$this->db->fetchAllAssociative('SELECT code,revision FROM kflow_item_photo WHERE scope=? AND kind=? AND code IN ('.implode(',',array_fill(0,count($codes),'?')).')',[$scope,$kind,...$codes]);foreach($rows as $row)$photos[$row['code']]=$row['revision'];}
  return $this->json(['photos'=>$photos,'token'=>$token,'canUpload'=>$canUpload],200,['Cache-Control'=>'private, no-store']);
 }
 #[Route('/{kind}/image',methods:['GET'])]
 public function image(string $kind,Request $r):Response{
  [$scope]=$this->context($kind);$code=$this->code($r);$r->getSession()->save();$thumb=$r->query->getBoolean('thumb');
  $row=$this->db->fetchAssociative('SELECT mime,revision,'.($thumb?'thumbnail_base64':'image_base64').' AS content FROM kflow_item_photo WHERE scope=? AND kind=? AND code=?',[$scope,$kind,$code]);
  if(!$row)throw $this->createNotFoundException();
  $response=new Response('',200,['Content-Type'=>$thumb?'image/jpeg':$row['mime'],'Cache-Control'=>'private, max-age=300','X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'inline']);
  $response->setEtag($row['revision'].($thumb?'-thumb':''));if(!$response->isNotModified($r))$response->setContent(base64_decode($row['content'],true));return $response;
 }
 #[Route('/{kind}/upload',methods:['POST'])]
 public function upload(string $kind,Request $r):JsonResponse{
  [$scope,$company,$actor]=$this->context($kind,true);$code=$this->code($r);
  if(!$this->isCsrfTokenValid('item-photo-'.$kind,(string)$r->request->get('_token')))throw $this->createAccessDeniedException('Atualize a página.');
  $file=$r->files->get('photo');if(!$file||!$file->isValid())return $this->json(['error'=>'Selecione uma foto válida de até 5 MB.'],422);
  try{$photo=ItemPhotoImage::prepare(file_get_contents($file->getPathname()));}catch(\InvalidArgumentException $e){return $this->json(['error'=>$e->getMessage()],422);}
  $this->db->transactional(function()use($scope,$kind,$code,$photo,$actor,$company){
   $this->db->executeStatement('INSERT INTO kflow_item_photo(scope,kind,code,mime,image_base64,thumbnail_base64,revision,actor_id) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(scope,kind,code) DO UPDATE SET mime=EXCLUDED.mime,image_base64=EXCLUDED.image_base64,thumbnail_base64=EXCLUDED.thumbnail_base64,revision=EXCLUDED.revision,actor_id=EXCLUDED.actor_id,updated_at=CURRENT_TIMESTAMP',[$scope,$kind,$code,$photo['mime'],$photo['image_base64'],$photo['thumbnail_base64'],$photo['revision'],$actor]);
   $this->audit->record('item.photo.saved','item.photo',$kind.':'.$code,$company,[],['revision'=>$photo['revision']]);
  });
  return $this->json(['revision'=>$photo['revision'],'message'=>'Foto salva somente no Kflow360. Nenhum dado foi enviado ao ERP.']);
 }
}
