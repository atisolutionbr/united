<?php

declare(strict_types=1);

namespace App\Service\Finance;

use App\Entity\{CompanyMembership, ErpConnection, User};
use App\Service\{ErpRequesterProfile, KFlowAccess, OperationalAudit, PlatformRequester};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PayableWorkflow
{
    public const STATES = [
        'pending'=>'Aguardando aprovação', 'rejected'=>'Recusado', 'sending'=>'Aprovado · enviando',
        'confirmed'=>'No ERP', 'review'=>'Aprovado · conferir no ERP', 'failed'=>'Recusado pelo ERP',
        'held'=>'Aprovado · aguardando configuração de envio',
    ];

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private KFlowAccess $access,
        private ErpRequesterProfile $profiles,
        private OperationalAudit $audit,
        private PayableGateway $gateway,
        private \App\Service\ApprovalLevels $rules,
        private PlatformRequester $platform,
        private FinanceDirectory $directory,
        private \App\Service\ConnectionSecretCipher $cipher,
    ) {}

    public function payment(array $saved): array
    {
        if (empty($saved['payment'])) return [];
        return json_decode($this->cipher->decrypt($saved['payment']),true,8,JSON_THROW_ON_ERROR);
    }

    public static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    }

    private function member(ErpConnection $c, int $id, string $permission): array
    {
        $user = $this->em->find(User::class, $id);
        $membership = $user ? $this->em->getRepository(CompanyMembership::class)->findOneBy([
            'company'=>$c->getCompany(), 'erpConnection'=>$c, 'user'=>$user, 'isActive'=>true,
        ]) : null;
        if (!$user || (!$this->access->isKAdmin($user) && (!$membership ||
            (!$this->access->isPlatformAdmin($user) && !in_array($permission, $membership->getMenuPermissions(), true))))) {
            throw new InvalidArgumentException('Confira os usuários, as permissões financeiras e o vínculo desta filial.');
        }
        return [$user, $membership];
    }

    public function accounts(ErpConnection $c): array
    {
        $accounts = ['authors'=>[], 'approvers'=>[]];
        $members = $this->em->createQueryBuilder()->select('m','u')->from(CompanyMembership::class,'m')
            ->join('m.user','u')->where('m.company = :company AND m.erpConnection = :erp AND m.isActive = true')
            ->setParameter('erp',$c)->setParameter('company',$c->getCompany())->getQuery()->getResult();
        foreach ($members as $m) {
            $u = $m->getUser();
            foreach (['authors'=>'finance_entries','approvers'=>'finance_approve'] as $group=>$permission) {
                if ($this->access->isPlatformAdmin($u) || in_array($permission,$m->getMenuPermissions(), true)) {
                    $accounts[$group][$u->getId()] = $u->getUserIdentifier().' · '.$u->getFullName();
                }
            }
        }
        $admin = $this->em->createQueryBuilder()->select('u')->from(User::class,'u')
            ->where("LOWER(u.username) = 'kadmin'")->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($this->access->isKAdmin($admin)) {
            $accounts['approvers'][$admin->getId()] = $admin->getUserIdentifier();
        }
        foreach ($accounts as &$list) {
            natcasesort($list);
        }
        return $accounts;
    }

    public function binding(array $ctx): array
    {
        if ($ctx['senior']) {
            return PayableContract::senior();
        }
        $json = $this->db->fetchOne('SELECT config FROM kflow_finance_binding WHERE scope=?', [$ctx['scope']]);
        return $json ? json_decode($json,true,32,JSON_THROW_ON_ERROR) : [];
    }

    public function checkSenior(ErpConnection $c, User $actor): void
    {
        if (!$this->access->isKAdmin($actor)) {
            throw new AccessDeniedException();
        }
        $this->gateway->checkSenior($c);
    }

    public function configure(ErpConnection $c, User $actor, string $action, array $post): void
    {
        if (!$this->access->isKAdmin($actor)) {
            throw new AccessDeniedException();
        }
        $ctx = PayableContract::context($c);
        $scope = $ctx['scope'];
        $this->db->transactional(function () use ($action,$post,$scope,$c,$ctx,$actor): void {
            if ($action === 'department') {
                [$code,$label]=$this->directory->resolve($ctx,$actor,'center',$post['selection']??null);
                $values=['name'=>PayableInput::field($post,'name','nome do departamento',90),'cost_center'=>$code,'center_label'=>$label];
                $id=(int)($post['id']??0);
                $before=[];
                if ($id) {
                    $before=$this->db->fetchAssociative('SELECT * FROM kflow_finance_department WHERE scope=? AND id=? FOR UPDATE',[$scope,$id]);
                    if (!$before || (int)$before['revision']!==(int)($post['revision']??0)) throw new InvalidArgumentException('O departamento foi alterado. Atualize a lista.');
                    $values['active']=isset($post['active'])?1:0;
                    $values['revision']=(int)$before['revision']+1;
                    $this->db->update('kflow_finance_department',$values,['id'=>$id,'scope'=>$scope]);
                } else {
                    $id=$this->db->fetchOne('INSERT INTO kflow_finance_department (scope,name,cost_center,center_label) VALUES (?,?,?,?) RETURNING id',[$scope,...array_values($values)]);
                }
            } elseif ($action === 'category') {
                [$post['title_type'],$titleLabel]=$this->directory->resolve($ctx,$actor,'type',$post['selection']??null);
                $values = PayableInput::category($post, $ctx['senior']) + ['title_label'=>$titleLabel];
                $id = (int) ($post['id'] ?? 0);
                $before = [];
                if ($id) {
                    $before = $this->db->fetchAssociative('SELECT * FROM kflow_finance_category WHERE id=? AND scope=? FOR UPDATE',[$id,$scope]);
                    if (!$before || (int) $before['revision'] !== (int) ($post['revision'] ?? 0)) {
                        throw new InvalidArgumentException('A categoria foi alterada. Atualize a tela.');
                    }
                    $values['active'] = isset($post['active']) ? 1 : 0;
                    $values['revision'] = 1 + (int) $before['revision'];
                    $this->db->update('kflow_finance_category',$values,['id'=>$id,'scope'=>$scope]);
                } else {
                    $id = $this->db->fetchOne('INSERT INTO kflow_finance_category (scope,name,account,title_type,transaction_code,title_label) VALUES (?,?,?,?,?,?) RETURNING id',[$scope,...array_values($values)]);
                }
            } elseif ($action === 'employee' || $action === 'unlink') {
                $id = (int) ($post['user_id'] ?? 0);
                $key = ['scope'=>$scope,'user_id'=>$id];
                $before = $this->db->fetchAssociative('SELECT * FROM kflow_finance_employee WHERE scope=? AND user_id=? FOR UPDATE',[$scope,$id]) ?: [];
                $values = [];
                if ($action === 'unlink') {
                    if ($this->db->fetchOne("SELECT 1 FROM kflow_payable WHERE scope=? AND author_id=? AND state='pending'",[$scope,$id])) {
                        throw new InvalidArgumentException('Há títulos em aprovação. Troque o aprovador ou conclua as decisões antes de desvincular.');
                    }
                    $this->db->delete('kflow_finance_employee',$key);
                } else {
                    $approver = (int) ($post['approver_id'] ?? 0);
                    $this->member($c,$id,'finance_entries');
                    $this->member($c,$approver,'finance_approve');
                    if ($approver === $id) {
                        throw new InvalidArgumentException('Selecione outra pessoa para aprovar as despesas deste colaborador.');
                    }
                    $supplier = PayableInput::code($post,'supplier','fornecedor do colaborador',$ctx['senior'] ? 9 : 40,$ctx['senior']);
                    $values = ['supplier'=>$supplier,'approver_id'=>$approver];
                    if ($before) {
                        $this->db->update('kflow_finance_employee',$values,$key);
                    } else {
                        $this->db->insert('kflow_finance_employee',$key + $values);
                    }
                    $this->db->executeStatement("UPDATE kflow_payable SET approver_id=? WHERE scope=? AND author_id=? AND state='pending' AND snapshot->>'plan' IS NULL",[$approver,$scope,$id]);
                }
            } elseif ($action === 'binding' && !$ctx['senior']) {
                $id = $c->getId();
                $before = $this->binding($ctx);
                $values = $this->gateway->validate($c,PayableContract::custom($ctx['method'],$post));
                $this->db->executeStatement('INSERT INTO kflow_finance_binding (scope,config) VALUES (?,?) ON CONFLICT (scope) DO UPDATE SET config=EXCLUDED.config',[$scope,json_encode($values,JSON_THROW_ON_ERROR)]);
            } else {
                throw new InvalidArgumentException('Parâmetro financeiro desconhecido.');
            }
            $this->audit->record('finance.'.$action,'finance_'.$action,(string) $id,$c->getCompany()->getId(),$before,$values);
        });
    }

    public function employee(string $scope, int $id, bool $lock = false): array
    {
        return $this->db->fetchAssociative('SELECT * FROM kflow_finance_employee WHERE scope=? AND user_id=?'.($lock ? ' FOR UPDATE' : ''),[$scope,$id]) ?: [];
    }

    public function costCenter(ErpConnection $c, ?CompanyMembership $m, bool $fetch): string
    {
        $center = trim((string) $m?->getErpCostCenterCode());
        if ($center === '' && $m?->getErpIdentifier()) {
            try {
                $profile = $fetch ? $this->profiles->read($c,$m->getErpIdentifier()) : $this->profiles->preview($c,$m->getErpIdentifier());
                $center = trim((string) ($profile['cost_center'] ?? ''));
            } catch (\Throwable) {
                throw new InvalidArgumentException('O ERP não confirmou o centro de custo do colaborador. Confira o vínculo e tente de novo.');
            }
        }
        return $center;
    }

    private static function signature(array $config): string
    {
        // PostgreSQL JSONB may reorder the top-level keys after the configuration is saved.
        ksort($config);
        return hash('sha256',json_encode($config, JSON_THROW_ON_ERROR));
    }

    public static function due(ErpConnection $c): string
    {
        return (new \DateTimeImmutable(self::today()))->modify('+'.$c->getCompany()->getPayableDays().' days')->format('Y-m-d');
    }

    public function submit(ErpConnection $c, User $actor, array $post, bool $direct = false): int
    {
        $ctx = PayableContract::context($c);
        $scope = $ctx['scope'];
        $id = $actor->getId();
        [, $membership] = $this->member($c,$id,'finance_entries');
        $post['due']=self::due($c);
        $payment=$direct ? PayableInput::payment($post) : [];
        $expense = $direct ? PayableInput::title($post,$ctx['senior'],self::today()) : PayableInput::expense($post,$ctx['senior'],self::today());
        $vendor=$direct ? $this->directory->resolve($ctx,$actor,'supplier',$post['selection']??null) : null;
        $nonce = (string) ($post['nonce'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) {
            throw new InvalidArgumentException('Reabra o formulário para criar um lançamento.');
        }
        $center = $direct ? null : $this->costCenter($c,$membership,true);
        if (!$direct && ($center === '' || ($ctx['senior'] && mb_strlen($center) > 9))) {
            throw new InvalidArgumentException('Preencha o centro de custo no cadastro do usuário desta filial. No Senior, use até 9 caracteres.');
        }
        $config = $this->gateway->validate($c,$this->binding($ctx));
        $local=PlatformRequester::local($membership);
        return $this->db->transactional(function () use ($c,$actor,$post,$ctx,$scope,$id,$expense,$nonce,$center,$config,$local,$direct,$vendor,$membership,$payment): int {
            $employee = $this->employee($scope,$id,true);
            $plan=$this->rules->start((int)$c->getId(),'finance',$id,$expense);
            if (!$employee && (!$direct || !$plan)) {
                throw new InvalidArgumentException($direct ? 'Configure um aprovador financeiro ou uma alçada para este usuário e filial.' : 'Cadastre o fornecedor do colaborador e o aprovador financeiro desta filial.');
            }
            $department=null;
            if ($direct) {
                if (str_starts_with((string)($post['department']??''),'erp:')) {
                    if (!empty($membership?->getErpProfile()['departments'])) throw new InvalidArgumentException('Departamento não autorizado.');
                    [$cc,$label]=$this->directory->resolve($ctx,$actor,'center',substr($post['department'],4));
                    $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?))',[$scope.'|'.$cc]);
                    $row=$this->db->fetchAssociative('SELECT id,revision,active FROM kflow_finance_department WHERE scope=? AND cost_center=? ORDER BY active DESC,id LIMIT 1',[$scope,$cc]);
                    if (!$row) {
                        $row=$this->db->fetchAssociative('INSERT INTO kflow_finance_department(scope,name,cost_center,center_label) VALUES (?,?,?,?) RETURNING id,revision,active',
                            [$scope,mb_substr(($label?:'Centro').' ('.$cc.')',0,90),$cc,$label]);
                    }
                    if (!$row['active']) throw new InvalidArgumentException('Departamento inativo nesta filial.');
                    $post['department']=$row['id'].'-'.$row['revision'];
                }
                $department=$this->db->fetchAssociative('SELECT * FROM kflow_finance_department WHERE scope=? AND id=? AND active=1 FOR SHARE',[$scope,(int)($post['department']??0)]);
                if (!$department || $department['id'].'-'.$department['revision']!==($post['department']??'')) {
                    throw new InvalidArgumentException('Selecione um departamento ativo e atualizado desta filial.');
                }
                $allowed=$membership?->getErpProfile()['departments']??[];
                if ($allowed && !in_array((string)$department['id'],$allowed,true)) throw new InvalidArgumentException('Departamento não autorizado.');
                $center=$department['cost_center'];
            }
            $assigned=$plan['current'][0]??(int)$employee['approver_id'];
            $this->member($c,$assigned,'finance_approve');
            $category = $this->db->fetchAssociative('SELECT * FROM kflow_finance_category WHERE scope=? AND id=? AND active=1 FOR SHARE',[$scope,(int) ($post['category'] ?? 0)]);
            if (!$category || ($category['id'].'-'.$category['revision']) !== ($post['category'] ?? '')) {
                throw new InvalidArgumentException('Selecione uma categoria ativa e atualizada.');
            }
            $data = $expense + [
                'company'=>$ctx['company'], 'branch'=>$ctx['branch'], 'account'=>$category['account'],
                'title_type'=>$category['title_type'], 'transaction_code'=>$category['transaction_code'],
                'supplier'=>$vendor[0]??$employee['supplier'], 'cost_center'=>$center,
            ];
            $snapshot = [
                'plan'=>$plan,
                'platform_only'=>$local,
                'data'=>$data, 'author'=>$actor->getUserIdentifier(), 'name'=>$actor->getFullName(),
                'category'=>$category['name'], 'revision'=>$category['revision'], 'contract'=>self::signature($config),
            ];
            if ($direct) {
                $snapshot['department']=['id'=>$department['id'],'revision'=>$department['revision'],'name'=>$department['name'],'label'=>$department['center_label']];
                $snapshot['supplier_name']=$vendor[1];
                $snapshot['title_label']=$category['title_label'];
                $snapshot['payment_method']=$payment['payment_method'];
                $snapshot['payment']=$this->cipher->encrypt(json_encode($payment,JSON_THROW_ON_ERROR));
                $snapshot['author_center']=$membership?->getErpCostCenterCode();
            }
            // Keep the original decision immutable. Only a refused expense can start a linked revision.
            $previous=(int)($post['previous_id']??0);
            if ($previous) {
                $refused=$this->db->fetchOne("SELECT id FROM kflow_payable
                    WHERE id=? AND author_id=? AND scope=? AND state='rejected' AND (department_id IS NOT NULL)=CAST(? AS boolean) FOR UPDATE",[$previous,$id,$scope,(int)$direct]);
                if (!$refused) throw new InvalidArgumentException('O lançamento de origem não está disponível para revisão.');
                $snapshot['previous_id']=$previous;
            }
            $number = (int) $this->db->fetchOne(
                'INSERT INTO kflow_payable (scope,connection_id,company_id,author_id,approver_id,category_id,supplier,title_type,reference,amount,due_date,snapshot,request_key,department_id,document)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',
                [$scope,$c->getId(),$c->getCompany()->getId(),$id,$assigned,$category['id'],$data['supplier'],
                    $category['title_type'],$expense['reference'],$expense['amount'],$expense['due'],json_encode($snapshot,JSON_THROW_ON_ERROR),
                    hash('sha256',$scope.'|'.$id.'|'.$nonce),$department['id']??null,$expense['document']??null]
            );
            if (isset($post['_file'])) $this->db->insert('kflow_attachment',['payable_id'=>$number]+$post['_file']);
            $this->audit->record('finance.submitted','payable',(string) $number,$c->getCompany()->getId(),[],['approver'=>$assigned,'reference'=>$expense['reference'],'previous_id'=>$previous?:null]);
            return $number;
        });
    }

    private function allocationValid(string $scope,array $row,array $snapshot,array $link): bool
    {
        if (empty($snapshot['department'])) return ($link['supplier']??null)===$row['supplier'];
        $department=$snapshot['department'];
        return (bool)$this->db->fetchOne('SELECT 1 FROM kflow_finance_department WHERE scope=? AND id=? AND active=1 AND revision=? AND cost_center=? FOR SHARE',
            [$scope,$row['department_id'],$department['revision'],$snapshot['data']['cost_center']]);
    }

    public function decide(ErpConnection $c, User $actor, int $id, bool $approve, string $reason, string $step=''): string
    {
        $ctx = PayableContract::context($c);
        $scope = $ctx['scope'];
        $this->member($c,$actor->getId(),'finance_approve');
        if (!$approve) {
            $reason = PayableInput::field(['reason'=>$reason],'reason','motivo da recusa',500);
        }
        $row = $this->db->fetchAssociative("SELECT * FROM kflow_payable WHERE scope=? AND id=? AND state='pending'",[$scope,$id]);
        if (!$row || (int) $row['author_id'] === $actor->getId()) {
            throw new InvalidArgumentException('Decisão indisponível. Confira a fila de aprovações.');
        }
        $snapshot = json_decode($row['snapshot'],true,32,JSON_THROW_ON_ERROR);
        $plan=$snapshot['plan']??null;
        if ($plan) {
            $plan=\App\Service\ApprovalLevels::decide($plan,$actor,$step,$approve,$approve?'':$reason);
            $snapshot['plan']=$plan;
        } elseif ((int)$row['approver_id']!==$actor->getId() || $step!=='') {
            throw new AccessDeniedException();
        }
        $intermediate=$approve && !empty($plan['current']);
        $snapshot['decisions'][]=['actor'=>$actor->getUserIdentifier(),'level'=>count($snapshot['decisions']??[])+1,'at'=>gmdate('c'),'decision'=>$approve?'Aprovado':'Recusado','reason'=>$reason];
        if ($approve && !$intermediate) {
            $snapshot['data']['due']=self::due($c);
            $snapshot['due_days']=$c->getCompany()->getPayableDays();
        }
        $data = $snapshot['data'];
        $send = null;
        $held=false;
        if ($approve) {
            $config = $this->gateway->validate($c,$this->binding($ctx));
            [, $m] = $this->member($c,(int) $row['author_id'],'finance_entries');
            if ((empty($snapshot['department']) && $this->costCenter($c,$m,true) !== $data['cost_center']) || self::signature($config) !== $snapshot['contract']) {
                throw new InvalidArgumentException('O centro de custo ou a integração mudou. Recuse e solicite novo lançamento.');
            }
            $data['entered'] = self::today();
            if (!$intermediate) {
                if (!empty($snapshot['platform_only'])) {
                    if (!PlatformRequester::local($m)) throw new InvalidArgumentException('O acesso do autor mudou. Solicite nova aprovação.');
                    $held=$this->platform->technicalCode($c)===null;
                    if ($held) $snapshot['awaiting_technical']=true;
                }
                if (!$held) $send=$this->gateway->prepare($c,$config,$data,$row['request_key']);
            }
        }

        // Claim and commit BEFORE calling the ERP. Never repeat the call after an ambiguous response.
        $this->db->transactional(function () use ($scope,$id,$row,$actor,$approve,$reason,$snapshot,$c,$plan,$intermediate,$held): void {
            $link = $this->employee($scope,(int) $row['author_id'],true);
            $current=$this->db->fetchAssociative("SELECT snapshot,approver_id FROM kflow_payable WHERE id=? AND scope=? AND state='pending' FOR UPDATE",[$id,$scope]);
            if (!$current || $current['snapshot']!==$row['snapshot'] || $current['approver_id']!==$row['approver_id']) {
                throw new InvalidArgumentException('A etapa já foi decidida ou o lançamento mudou. Atualize a fila.');
            }
            if (!$plan && (!$link || (int)$link['approver_id']!==$actor->getId())) throw new AccessDeniedException();
            if ($approve && (!$this->allocationValid($scope,$row,$snapshot,$link) || !$this->db->fetchOne(
                'SELECT 1 FROM kflow_finance_category WHERE scope=? AND id=? AND active=1 AND revision=? FOR SHARE',
                [$scope,$row['category_id'],$snapshot['revision']]
            ))) {
                throw new InvalidArgumentException('O fornecedor, a categoria ou o departamento mudou. Recuse e solicite novo lançamento.');
            }
            $claimed = $this->db->executeStatement(
                "UPDATE kflow_payable SET state=?,decided_at=CASE WHEN CAST(? AS int)=1 THEN NULL ELSE now() END,
                 reason=?,snapshot=?,due_date=?,approver_id=? WHERE id=? AND scope=? AND state='pending'",
                [$intermediate?'pending':($approve?($held?'review':'sending'):'rejected'),(int)$intermediate,$held?PlatformRequester::HOLD:($approve?null:$reason),
                 json_encode($snapshot,JSON_THROW_ON_ERROR),$snapshot['data']['due'],$intermediate?$plan['current'][0]:$actor->getId(),$id,$scope]
            );
            if ($claimed !== 1) {
                throw new InvalidArgumentException('Este lançamento já foi analisado. Consulte o histórico.');
            }
            $this->audit->record($intermediate?'finance.level.approved':($approve?'finance.approved':'finance.rejected'),
                'payable',(string)$id,$c->getCompany()->getId(),[],['author'=>$row['author_id'],'level'=>count($plan['trail']??[1])]);
        });
        if ($intermediate) return 'pending';
        if ($held) return 'held';
        if (!$approve) {
            return 'rejected';
        }
        return $this->deliver($c,$scope,$id,$send);
    }

    // Only a final approval explicitly held BEFORE any network I/O can be released.
    public function releaseHeld(ErpConnection $c,User $actor,int $id): string
    {
        $ctx=PayableContract::context($c);
        $scope=$ctx['scope'];
        $this->member($c,$actor->getId(),'finance_approve');
        $row=$this->db->fetchAssociative("SELECT * FROM kflow_payable WHERE scope=? AND id=? AND approver_id=?
            AND state='review' AND erp_number IS NULL AND finished_at IS NULL AND decided_at IS NOT NULL
            AND snapshot->>'awaiting_technical'='true'",[$scope,$id,$actor->getId()]);
        if (!$row) throw new InvalidArgumentException('Este lançamento não aguarda configuração.');
        $snapshot=json_decode($row['snapshot'],true,32,JSON_THROW_ON_ERROR);
        $data=$snapshot['data'];
        $author=(int)$row['author_id'];
        $this->member($c,$author,'finance_entries');
        if (!empty($snapshot['department'])) $this->platform->technicalForDepartment($c,$author);
        else $this->platform->assertAuthor($c,$author,(string)$data['cost_center']);
        $config=$this->gateway->validate($c,$this->binding($ctx));
        if (self::signature($config)!==$snapshot['contract']) throw new InvalidArgumentException('A integração financeira mudou. Confira a configuração.');
        $data['entered']=self::today();
        $send=$this->gateway->prepare($c,$config,$data,$row['request_key']);
        $this->db->transactional(function() use($scope,$row,$author,$id,$snapshot,$c) {
            $link=$this->employee($scope,$author,true);
            if (!$this->allocationValid($scope,$row,$snapshot,$link) ||
                !$this->db->fetchOne('SELECT 1 FROM kflow_finance_category WHERE scope=? AND id=? AND active=1 AND revision=? FOR SHARE',[$scope,$row['category_id'],$snapshot['revision']])) {
                throw new InvalidArgumentException('O fornecedor, a categoria ou o departamento mudou. Confira o lançamento.');
            }
            $changed=$this->db->executeStatement("UPDATE kflow_payable SET state='sending',reason=NULL,snapshot=snapshot-'awaiting_technical'
                WHERE scope=? AND id=? AND state='review' AND finished_at IS NULL AND snapshot=CAST(? AS jsonb)",[$scope,$id,$row['snapshot']]);
            if ($changed!==1) throw new InvalidArgumentException('Este lançamento já foi liberado.');
            $this->audit->record('finance.released','payable',(string)$id,$c->getCompany()->getId(),[],['author'=>$author]);
        });
        return $this->deliver($c,$scope,$id,$send);
    }

    private function deliver(ErpConnection $c,string $scope,int $id,callable $send): string
    {
        try {
            [$state,$number,$message] = $send();
        } catch (\Throwable) {
            [$state,$number,$message] = PayableContract::uncertain();
        }
        $this->db->executeStatement("UPDATE kflow_payable SET state=?,erp_number=?,reason=?,finished_at=now() WHERE id=? AND scope=? AND state='sending'",[$state,$number,$message,$id,$scope]);
        $this->audit->record('finance.'.$state,'payable',(string) $id,$c->getCompany()->getId(),[],['erp_number'=>$number]);
        return $state;
    }
}
