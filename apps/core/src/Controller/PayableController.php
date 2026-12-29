<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{CompanyMembership, ErpConnection, User};
use App\Service\Finance\{FinanceDirectory, PayableContract, PayableWorkflow};
use App\Service\KFlowAccess;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class PayableController extends AbstractController
{
    public function __construct(
        private KFlowAccess $access,
        private EntityManagerInterface $em,
        private Connection $db,
        private PayableWorkflow $workflow,
        private FinanceDirectory $directory,
    ) {}

    /** Selection is local to Finanças. Never change the user's global session or infer access from a company name. */
    private function units(User $user, bool $queue): array
    {
        $qb=$this->em->createQueryBuilder()->select('c','b','o')->from(ErpConnection::class,'c')
            ->join('c.company','b')->leftJoin('b.organization','o')
            ->where('c.isActive = true AND b.isActive = true')->orderBy('b.name','ASC');
        $allowed=[];
        if (!$this->access->isKAdmin($user)) {
            foreach ($this->em->getRepository(CompanyMembership::class)->findBy(['user'=>$user,'isActive'=>true]) as $m) {
                if ($m->getErpConnection() && ($this->access->isPlatformAdmin($user) || in_array($queue?'finance_approve':'finance_entries',$m->getMenuPermissions(),true))) {
                    $allowed[$m->getErpConnection()->getId()]=$m->getCompany()->getId();
                }
            }
        }
        if (!$this->access->isKAdmin($user)) {
            if (!$allowed) return [];
            $qb->andWhere('c.id IN (:ids)')->setParameter('ids',array_keys($allowed));
        }
        $results=$qb->getQuery()->getResult();
        $units=[];
        foreach ($results as $item) {
            if (!$item instanceof ErpConnection || (!$this->access->isKAdmin($user) && ($allowed[$item->getId()]??null)!==$item->getCompany()->getId())) continue;
            try { $ctx=PayableContract::context($item); } catch (\InvalidArgumentException) { continue; }
            $b=$item->getCompany();
            $name=$b->getOrganization()?->getName() ?: ($b->getHoldingName() ?: $b->getName());
            $units[$item->getId()]=[
                'id'=>$item->getId(),'connection'=>$item,'ctx'=>$ctx,
                'group'=>($b->getOrganization()?->getId() ?? $name).'|'.$ctx['company'],
                'name'=>$name.' · '.$ctx['company'],
                'branch'=>$ctx['branch'].' · '.$b->getName().' · '.$item->getErpName().' · '.$ctx['environment'],
            ];
        }
        return $units;
    }

    #[Route('/kflow/finance/listas/{kind}', name: 'kflow_finance_list', requirements: ['kind'=>'supplier|type|center'], methods: ['GET'])]
    public function choices(Request $request,string $kind): Response
    {
        $user=$this->getUser();
        if (!$user instanceof User || !$this->access->can($user,'finance_entries')) {
            throw $this->createAccessDeniedException();
        }
        $unit=$this->units($user,false)[$request->query->getInt('unit')]??null;
        if (!$unit || !hash_equals($unit['ctx']['scope'],$request->query->getString('scope'))) throw $this->createAccessDeniedException();
        try {
            $c=$unit['connection'];
            $membership=$this->em->getRepository(CompanyMembership::class)->findOneBy(['user'=>$user,'company'=>$c->getCompany(),'erpConnection'=>$c,'isActive'=>true]);
            if ($kind==='center' && !$this->access->isKAdmin($user) && !empty($membership?->getErpProfile()['departments'])) {
                return $this->json(['items'=>[], 'more'=>false, 'page'=>1]);
            }
            $data=$this->directory->search($unit['connection'],$user,$kind,$request->query->getString('q'),$request->query->getInt('page',1));
            return $this->json($data,200,['Cache-Control'=>'private, no-store']);
        } catch (\Throwable $e) {
            return $this->json(['error'=>'Não foi possível consultar esta lista. Confira o vínculo e a liberação do serviço para esta filial.'],502);
        }
    }

    #[Route('/kflow/finance/anexo/{id}',name:'kflow_finance_file',requirements:['id'=>'\d+'],methods:['GET'])]
    public function attachment(int $id,Request $request): Response
    {
        $user=$this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        $queue=$request->query->getBoolean('queue');
        if (!$this->access->can($user,$queue?'finance_approve':'finance_entries')) throw $this->createAccessDeniedException();
        $where=$queue?"(p.approver_id=? OR p.snapshot#>'{plan,current}' @> jsonb_build_array(CAST(? AS int)) OR p.snapshot#>'{plan,trail}' @> jsonb_build_array(jsonb_build_object('actor_id',CAST(? AS int))))":'p.author_id=?';
        $args=$queue?array_fill(0,3,$user->getId()):[$user->getId()];
        $file=$this->db->fetchAssociative("SELECT a.*,p.scope,p.connection_id FROM kflow_attachment a JOIN kflow_payable p ON p.id=a.payable_id WHERE p.id=? AND $where",[$id,...$args]);
        if (!$file || ($this->units($user,$queue)[$file['connection_id']]['ctx']['scope']??null)!==$file['scope']) throw $this->createNotFoundException();
        return \App\Service\DocumentUpload::view($file,'comprovante-'.$id,$request->query->getBoolean('download'));
    }

    #[Route('/kflow/finance/lancamentos', name: 'kflow_payables', methods: ['GET','POST'])]
    #[Route('/kflow/finance/aprovacoes', name: 'kflow_payable_approvals', methods: ['GET','POST'])]
    public function index(Request $request): Response
    {
        $user = $this->getUser();
        $route = $request->attributes->get('_route');
        $queue = $route === 'kflow_payable_approvals';
        if (!$user instanceof User || !$this->access->can($user,$queue ? 'finance_approve' : 'finance_entries')) {
            throw $this->createAccessDeniedException();
        }
        $company = $this->access->activeCompany($user);
        $erp = $this->access->activeErp($user);
        $admin=$this->access->isKAdmin($user);
        $units=$this->units($user,$queue);
        $selected=$request->query->getInt('unit');
        if ($selected && !isset($units[$selected])) throw $this->createAccessDeniedException();
        $companies=[];
        foreach($units as $id=>$option) {
            $companies[$option['group']]=$option['name'];
            if (!$selected && $option['connection']->getCompany()===$company && $option['connection']->getErpName()===$erp) $selected=$id;
        }
        if (!$selected) {
            return $this->render('kflow/finance/index.html.twig',['queue'=>$queue,'problem'=>'Selecione no topo uma filial com ERP ativo e acesso financeiro.']);
        }
        $unit=$units[$selected];
        $c=$unit['connection'];
        $ctx=$unit['ctx'];
        $membership=$this->em->getRepository(CompanyMembership::class)->findOneBy(['user'=>$user,'company'=>$c->getCompany(),'erpConnection'=>$c,'isActive'=>true]);
        $scope = $ctx['scope'];
        $tab = $request->query->getString('tab', $queue ? 'pending' : 'titles');
        $tabs = $queue ? ['pending','history'] : ($admin ? ['new','titles','categories','departments','history','settings'] : ['new','titles','history']);
        if (!in_array($tab,$tabs,true)) {
            throw $this->createAccessDeniedException();
        }
        $error = null;
        $post = $request->request->all();
        if ($request->isMethod('POST')) {
            $action = $request->request->getString('action');
            if (!$this->isCsrfTokenValid($route.'-'.$scope.'-'.$tab, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('A sessão ou a filial mudou. Reabra a tela financeira.');
            }
            try {
                $level = 'success';
                if ($tab === 'settings' && $admin && $action === 'test_senior' && $ctx['senior']) {
                    $this->workflow->checkSenior($c,$user);
                    $message = 'O contrato da Senior contém '.PayableContract::OPERATION.'. Nenhum título foi enviado. A permissão de gravação depende da homologação no ERP.';
                } elseif ($admin && (($tab==='categories' && $action==='category') || ($tab==='departments' && $action==='department'))) {
                    $this->workflow->configure($c,$user,$action,$post);
                    $message='Cadastro salvo nesta filial.';
                } elseif ($tab === 'settings' && $admin && in_array($action,['employee','unlink','binding'],true)) {
                    $this->workflow->configure($c,$user,$action,$post);
                    $message = 'Parâmetros financeiros salvos para esta filial e ambiente.';
                } elseif (!$queue && in_array($tab,['titles','new'],true) && $action === 'submit') {
                    $post['previous_id']=$request->query->getInt('revise');
                    unset($post['_file']);
                $attachment=\App\Service\DocumentUpload::read($request->files->get('attachment'));
                if ($attachment) $post['_file']=$attachment;
                $id = $this->workflow->submit($c,$user,$post,$tab==='titles');
                    $message = "Lançamento #$id encaminhado para aprovação financeira.";
                    $tab = 'history';
                } elseif ($queue && (($tab === 'pending' && in_array($action,['approve','reject'],true)) || ($tab === 'history' && $action === 'release_held'))) {
                    $state = $action === 'release_held'
                        ? $this->workflow->releaseHeld($c,$user,$request->request->getInt('id'))
                        : $this->workflow->decide($c,$user,$request->request->getInt('id'),$action === 'approve',$request->request->getString('reason'),$request->request->getString('step'));
                    $level = in_array($state,['failed','review','held'],true) ? 'warning' : 'success';
                    $message = match ($state) {
                        'held'=>'Aprovação registrada. '.\App\Service\PlatformRequester::HOLD,
                        'pending'=>'Nível aprovado. Despesa encaminhada para a próxima alçada.',
                        'confirmed'=>'Título confirmado no ERP. Confira o número no histórico.',
                        'rejected'=>'Lançamento recusado sem envio ao ERP.',
                        'failed'=>'O ERP recusou o lançamento. Consulte o motivo no histórico.',
                        default=>'Aprovação registrada. Confira o título com o financeiro antes de prosseguir.',
                    };
                    // Keep the queue open. Completed steps can only be seen through Consulta.
                } else {
                    throw $this->createAccessDeniedException();
                }
                $this->addFlash($level,$message);
                $params=['tab'=>$tab,'unit'=>$selected];
                if ($queue) $params+=['page'=>max(1,$request->query->getInt('page',1)),'q'=>$request->query->getString('q')];
                return $this->redirectToRoute($route,$params,303);
            } catch (UniqueConstraintViolationException) {
                $error = in_array($tab,['categories','departments','settings'],true) ? 'Já existe um cadastro com esse nome ou vínculo nesta filial.' : 'Lançamento já registrado. Consulte o histórico antes de prosseguir.';
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        $previous=null;
        if (in_array($tab,['titles','new'],true) && !$queue && ($id=$request->query->getInt('revise'))>0) {
            $previous=$this->db->fetchAssociative("SELECT id,category_id,department_id,reason,snapshot FROM kflow_payable p
                WHERE p.id=? AND p.scope=? AND p.author_id=? AND p.state='rejected'
                AND NOT EXISTS (SELECT 1 FROM kflow_payable n WHERE n.snapshot->>'previous_id'=CAST(p.id AS text))",
                [$id,$scope,$user->getId()]);
            if (!$previous || ($tab==='titles')!==($previous['department_id']!==null)) {
                $this->addFlash('warning','Este lançamento não está disponível para revisão. Consulte o histórico.');
                return $this->redirectToRoute($route,['tab'=>'history','unit'=>$selected],303);
            }
            if ($request->isMethod('GET')) {
                $saved=json_decode($previous['snapshot'],true,32,JSON_THROW_ON_ERROR);
                $post=$saved['data'];
                $post['category']=$previous['category_id'].'-'.$saved['revision'];
                if ($tab==='titles') {
                    $post+=$this->workflow->payment($saved);
                    $post['selection']=$this->directory->choice($scope,$user->getId(),'supplier',$saved['data']['supplier'],$saved['supplier_name']);
                    $post['department']=$previous['department_id'].'-'.$saved['department']['revision'];
                }
                $post['amount']=str_replace('.',',',(string)$post['amount']);
            }
        }

        $page = max(1,min(1000000,$request->query->getInt('page',1)));
        $list = [];
        $q=trim(mb_substr($request->query->getString('q'),0,90));
        $total=0;
        if (in_array($tab,['pending','history','titles'],true)) {
            $uid=(int)$user->getId();
            $params=[$scope,$uid];
            $where='p.author_id=?';
            if ($queue) {
                $params[]=$uid;
                $where=$tab==='pending'
                    ? "p.state='pending' AND ((p.snapshot->>'plan' IS NULL AND p.approver_id=?) OR p.snapshot#>'{plan,current}' @> jsonb_build_array(CAST(? AS int)))"
                    : "((p.state<>'pending' AND p.approver_id=?) OR p.snapshot#>'{plan,trail}' @> jsonb_build_array(jsonb_build_object('actor_id',CAST(? AS int))))";
            }
            if ($tab==='titles') $where.=' AND p.department_id IS NOT NULL AND p.state=\'pending\'';
            if ($q!=='') {
                $where.=" AND strpos(lower(concat_ws(' ',p.reference,p.id,p.document,p.supplier,p.snapshot->>'supplier_name',p.snapshot#>>'{department,name}',p.snapshot->>'author',p.snapshot->>'name',p.snapshot->>'category',p.snapshot#>>'{data,description}')),lower(?))>0";
                $params[]=ltrim($q,'#');
            }
            $from=" FROM kflow_payable p LEFT JOIN app_user u ON u.id=p.approver_id WHERE p.scope=? AND $where";
            $total=(int)$this->db->fetchOne('SELECT count(*)'.$from,$params);
            $page=min($page,max(1,(int)ceil($total/20)));
            $list=$this->db->fetchAllAssociative("SELECT p.*,u.username AS approver_name,EXISTS(SELECT 1 FROM kflow_attachment a WHERE a.payable_id=p.id) AS attached,
                    (SELECT n.id FROM kflow_payable n WHERE n.scope=p.scope AND n.snapshot->>'previous_id'=CAST(p.id AS text)) AS successor".$from
                .($tab==='pending'?' ORDER BY p.due_date,p.id':' ORDER BY p.id DESC').' LIMIT 20 OFFSET '.(($page-1)*20),$params);
            $more=$page*20<$total;
            $waiting=[];
            foreach ($list as &$row) {
                $row['snapshot'] = json_decode($row['snapshot'],true,32,JSON_THROW_ON_ERROR);
                if ($row['state']==='pending') {
                    $row['waitingIds']=$row['snapshot']['plan']['current']??[$row['approver_id']];
                    foreach ($row['waitingIds'] as $uid) $waiting[(int)$uid]=true;
                }
                if ($tab!=='titles') $row['payment']=$this->workflow->payment($row['snapshot']);
                if ($row['state']==='review' && !empty($row['snapshot']['awaiting_technical'])) $row['state']='held';
                // A worker can be interrupted after transmitting. Never release the document for a second send.
                if ($row['state'] === 'sending' && $row['decided_at'] && strtotime($row['decided_at']) < time() - 300) {
                    [$row['state'], , $row['reason']] = PayableContract::uncertain();
                }
            }
            unset($row);
            if ($waiting) {
                $names=$this->db->fetchAllKeyValue('SELECT id,username FROM app_user WHERE id IN ('.implode(',',array_keys($waiting)).')');
                foreach ($list as &$row) $row['waiting']=array_values(array_intersect_key($names,array_flip($row['waitingIds']??[])));
                unset($row);
            }
        }
        $settings = $tab === 'settings';
        $employee = $this->workflow->employee($scope,$user->getId());
        $categories = $this->db->fetchAllAssociative('SELECT * FROM kflow_finance_category WHERE scope=?'.($tab==='categories' ? '' : ' AND active=1').' ORDER BY name',[$scope]);
        $departments=$this->db->fetchAllAssociative('SELECT * FROM kflow_finance_department WHERE scope=?'.($tab==='departments'?'':' AND active=1').' ORDER BY name',[$scope]);
        $editing=[];
        if ($tab!=='departments' && ($permitted=$membership?->getErpProfile()['departments']??[]))
            $departments=array_filter($departments,fn($row)=>in_array((string)$row['id'],$permitted,true));
        $kind=match ($tab) {'titles'=>'supplier','categories'=>'type','departments'=>'center',default=>null};
        if (in_array($tab,['categories','departments'],true) && ($edit=$request->query->getInt('edit'))) {
            foreach (($tab==='categories'?$categories:$departments) as $row) if ((int)$row['id']===$edit) $editing=$row;
            if (!$editing) throw $this->createAccessDeniedException();
            if ($request->isMethod('GET')) {
                $post=$editing;
                $post['selection']=$this->directory->choice($scope,$user->getId(),$kind,
                    $editing['title_type']??$editing['cost_center'],$editing['title_label']??$editing['center_label']??'');
            }
        }
        if ($admin && $tab==='categories' && !$editing && $request->isMethod('GET') && $request->query->has('typeChoice')) {
            $post['selection']=$request->query->getString('typeChoice');
        }
        $chosen='';
        if ($kind && !empty($post['selection'])) {
            try {
                [$code,$name]=$this->directory->resolve($ctx,$user,$kind,$post['selection']);
                $chosen=trim($code.' · '.$name);
                if ($kind==='type' && !isset($post['name'])) $post['name']=mb_substr($name,0,90);
            } catch (\InvalidArgumentException) { unset($post['selection']); }
        }
        $services = [];
        if ($settings && !$ctx['senior'] && $ctx['method'] === 'webservice') {
            foreach ($c->getSettingsForMethod('webservice')['webservices'] ?? [] as $s) {
                if (!empty($s['id']) && ($s['active'] ?? true)) {
                    $services[$s['id']] = $s['name'] ?? $s['id'];
                }
            }
        }
        return $this->render('kflow/finance/index.html.twig',[
            'units'=>$units,'unit'=>$unit,'financeCompanies'=>$companies,'selected'=>$selected,'departments'=>$departments,
            'paymentMethods'=>\App\Service\Finance\PayableInput::PAYMENT_METHODS,'editing'=>$editing,'chosen'=>$chosen,'kind'=>$kind,
            'previous'=>$previous, 'queue'=>$queue, 'admin'=>$admin, 'tab'=>$tab, 'route'=>$route, 'error'=>$error,
            'token'=> $route.'-'.$scope.'-'.$tab,
            'ctx'=>$ctx, 'categories'=>$categories, 'employee'=>$employee,
            'accounts'=>$settings ? $this->workflow->accounts($c) : [],
            'links'=>$settings ? $this->db->fetchAllAssociative('SELECT * FROM kflow_finance_employee WHERE scope=? ORDER BY user_id',[$scope]) : [],
            'center'=>$tab === 'new' ? $this->workflow->costCenter($c,$membership,false) : '',
            'approver'=> $employee ? $this->em->find(User::class,$employee['approver_id'])?->getUserIdentifier() : null,
            'list'=>$list, 'states'=>PayableWorkflow::STATES, 'more'=>$more, 'page'=>$page,
            'q'=>$q,'total'=>$total,
            'dueDays'=>$c->getCompany()->getPayableDays(),'projectedDue'=>PayableWorkflow::due($c),'today'=>PayableWorkflow::today(), 'nonce'=>isset($post['nonce']) && is_string($post['nonce']) && preg_match('/^[a-f0-9]{32}$/D',$post['nonce']) ? $post['nonce'] : bin2hex(random_bytes(16)), 'old'=>array_filter($post,'is_string'),
            'fields'=>PayableContract::FIELDS, 'services'=>$services, 'binding'=>$this->workflow->binding($ctx),
        ]);
    }
}
