<?php
namespace App\Controller;
use App\Entity\{ErpConnection,User};
use App\Service\{KFlowAccess,ProductDerivations,ProcessGateway,OperationalAudit};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response,JsonResponse};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class DerivationController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em,private readonly KFlowAccess $access,private readonly ProductDerivations $derivations,private readonly OperationalAudit $audit){}
    private function connection(string $permission):ErpConnection
    {
        $u=$this->getUser();if(!$u instanceof User||!$this->access->can($u,$permission))throw $this->createAccessDeniedException();
        $c=$this->em->getRepository(ErpConnection::class)->findOneBy(['company'=>$this->access->activeCompany($u),'erpName'=>$this->access->activeErp($u),'isActive'=>true]);
        return $c??throw $this->createNotFoundException('Selecione uma conexão ativa.');
    }
    #[Route('/kflow/products/derivations',name:'kflow_derivations',methods:['GET'])]
    public function search(Request $request):JsonResponse
    {
        $form=(string)$request->query->get('form','products');
        $permission=match($form){'configuration'=>'connections','products'=>'products','requests'=>'solicitation','requisitions'=>'requisition','purchase-orders'=>'orders','product-needs'=>'product_needs',default=>throw $this->createNotFoundException()};
        $c=$this->connection($permission);$request->getSession()->save();
        try {$keys=$request->query->all('keys');$keys['product_code']=mb_substr(trim((string)$request->query->get('code')),0,80);return $this->json(['enabled'=>!empty($this->derivations->config($c)['enabled']),'items'=>$this->derivations->list($c,$keys)]);}
        catch(\InvalidArgumentException $e){return $this->json(['error'=>$e->getMessage()],422);}
        catch(\Throwable){return $this->json(['error'=>'Não foi possível consultar as derivações pela chave vinculada.'],502);}
    }
    #[Route('/kflow/products/derivations/settings',name:'kflow_derivation_settings',methods:['GET','POST'])]
    public function settings(Request $request):Response
    {
        $c=$this->connection('connections');$current=$c->getConnectionMethod();$profile=$c->getSettingsForMethod($current);$config=$this->derivations->config($c);$error=null;
        $method=(string)$request->query->get('method',$config['method']??$current);
        if(!in_array($method,['database','api','webservice'],true))throw $this->createNotFoundException();
        $services=$c->getSettingsForMethod($method)['webservices']??[];
        if($request->isMethod('POST')){
            if(!$this->isCsrfTokenValid('derivations-'.$c->getId(),(string)$request->request->get('_token')))throw $this->createAccessDeniedException();
            $old=$config;$config=$request->request->all('config');$config['method']=$method;$config['enabled']=$request->request->getBoolean('enabled');
            try {
                $config['keys']=array_values(array_filter($config['keys']??[],static fn($row)=>!empty($row['field'])));
                $config['fields']=array_intersect_key($config['fields']??[],array_flip(['codBar','codBa2','codRef','average_price']));
                foreach($config['fields'] as $path){if(!is_string($path))throw new \InvalidArgumentException('Campo de derivação inválido.');if($path!==''){if($method==='database')ProcessGateway::identifier($path);else ProcessGateway::readPath([],$path);}}
                if($config['enabled']){
                    if(!in_array('product_code',array_column($config['keys'],'field'),true))throw new \InvalidArgumentException('Selecione a chave Código do produto.');
                    if(!empty($profile['company_code'])&&!in_array('company',array_column($config['keys'],'field'),true))throw new \InvalidArgumentException('Inclua Empresa na chave para isolar os produtos da empresa vinculada.');
                    if(count($config['keys'])>6 || count(array_unique(array_column($config['keys'],'field')))!==count($config['keys']))throw new \InvalidArgumentException('Cada campo pode aparecer uma vez na chave, até seis campos.');
                    foreach(['value','label'] as $name)if(empty($config[$name]))throw new \InvalidArgumentException('Informe código e descrição da derivação.');
                    foreach($config['keys'] as $key){if(!preg_match('/^[a-z_]+$/D',$key['field']))throw new \InvalidArgumentException('Campo de produto inválido.');if(empty($key['column']))throw new \InvalidArgumentException('Informe a chave correspondente no retorno.');ProcessGateway::readPath([],$key['column']);if($method!=='database'){if(empty($key['parameter']))throw new \InvalidArgumentException('Informe o parâmetro de cada chave.');$probe=[];ProcessGateway::putPath($probe,$key['parameter'],'test');}}
                    if($method==='database'){foreach([$config['table']??'',$config['value'],$config['label'],...array_column($config['keys'],'column')] as $column)ProcessGateway::identifier($column);}
                    else {
                        if(empty($config['operation'])||empty($config['items_path']))throw new \InvalidArgumentException('Informe a operação e a coleção de derivações.');
                        $params=json_decode(($config['parameters']??'')?:'{}',true,32,JSON_THROW_ON_ERROR);if(!is_array($params))throw new \InvalidArgumentException('Parâmetros inválidos.');
                        if($method==='webservice'&&!array_filter($services,static fn($s)=>($s['id']??'')===($config['service_id']??'')&&($s['active']??true)))throw new \InvalidArgumentException('Selecione um WebService ativo.');
                    }
                }
                $profile['derivations']=$config;$c->setSettingsForMethod($current,$profile);$this->em->flush();
                $this->audit->record('derivations.configured','Vínculo de produto',(string)$c->getId(),$c->getCompany()->getId(),$old,$config);
                $this->addFlash('success','Derivação salva para esta empresa, filial e ERP.');return $this->redirectToRoute('kflow_derivation_settings',['method'=>$method]);
            }catch(\InvalidArgumentException|\JsonException $e){$error=$e instanceof \JsonException?'Parâmetros JSON inválidos.':$e->getMessage();}
        }
        return $this->render('kflow/derivations.html.twig',['config'=>$config,'method'=>$method,'services'=>$services,'connection'=>$c,'error'=>$error]);
    }
    #[Route('/kflow/products/derivations/toggle',name:'kflow_derivation_toggle',methods:['POST'])]
    public function toggle(Request $request):JsonResponse
    {
        $c=$this->connection('connections');
        if(!$this->isCsrfTokenValid('derivations-'.$c->getId(),(string)$request->request->get('_token')))throw $this->createAccessDeniedException();
        $method=$c->getConnectionMethod();$profile=$c->getSettingsForMethod($method);$old=$profile['derivations']??[];
        if(!$old)return $this->json(['error'=>'Configure a origem e as chaves na aba Derivação antes de habilitar.'],422);
        $config=$old;$config['enabled']=$request->request->getBoolean('enabled');$profile['derivations']=$config;
        $c->setSettingsForMethod($method,$profile);$this->em->flush();
        $this->audit->record('derivations.configured','Vínculo de produto',(string)$c->getId(),$c->getCompany()->getId(),$old,$config);
        return $this->json(['enabled'=>$config['enabled']]);
    }
}
