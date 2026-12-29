<?php
declare(strict_types=1);

namespace App\Service;

use App\Entity\{CompanyMembership,ErpConnection,User};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/** A plan is frozen at submission, including its value and eligible users. */
final class ApprovalLevels
{
    public const KINDS = ['requests'=>'Solicitação','requisitions'=>'Requisição','needs'=>'Necessidade de produtos','receipts'=>'Recebimento de NF','purchase-orders'=>'Ordem de compra','finance'=>'Lançamento financeiro'];

    public function __construct(private Connection $db, private EntityManagerInterface $em, private OperationalAudit $audit, private KFlowAccess $access) {}

    public static function cents(string $value): int
    {
        $value = trim($value);
        if (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/D', $value)) $value = str_replace('.', '', $value);
        if (!preg_match('/^(\d{1,13})(?:[,.](\d{1,2}))?$/D', $value, $m)) {
            throw new InvalidArgumentException('Informe o limite em reais, com até duas casas decimais.');
        }
        return (int)$m[1]*100 + (int)str_pad($m[2] ?? '',2,'0');
    }

    public static function validate(array $rows, array $eligible): array
    {
        if (!$rows || count($rows)>20) throw new InvalidArgumentException('Configure de 1 a 20 níveis.');
        $levels = [];
        $used = [];
        $previous = 0;
        foreach (array_values($rows) as $index=>$row) {
            $limit = trim((string)($row['limit'] ?? ''));
            $cap = $limit==='' ? null : self::cents($limit);
            if (($cap===null && $index!==count($rows)-1) || ($cap!==null && $cap<=$previous)) {
                throw new InvalidArgumentException('Use valores positivos em ordem crescente. Somente o último nível pode ficar sem limite.');
            }
            $users = [];
            foreach ((array)($row['users'] ?? []) as $id) {
                if (!is_scalar($id) || !ctype_digit((string)$id) || !isset($eligible[$id])) {
                    throw new InvalidArgumentException('Selecione apenas aprovadores habilitados nesta filial.');
                }
                if (isset($used[$id])) throw new InvalidArgumentException('Use cada aprovador em um único nível da regra.');
                $used[$id]=true;
                $users[]=(int)$id;
            }
            if (!$users) throw new InvalidArgumentException('Selecione ao menos um aprovador no nível '.($index+1).'.');
            $levels[]=['cap'=>$cap,'users'=>$users];
            $previous=$cap;
        }
        return $levels;
    }

    public function people(ErpConnection $c, string $kind, ?User $editor=null): array
    {
        $authors = $eligible = [];
        $members=$this->em->createQueryBuilder()->select('m','u')->from(CompanyMembership::class,'m')
            ->join('m.user','u')->where('m.company=:company AND m.erpConnection=:erp AND m.isActive=true')
            ->setParameter('company',$c->getCompany())->setParameter('erp',$c)->getQuery()->getResult();
        foreach ($members as $member) {
            $u=$member->getUser();
            if ($editor && !$this->access->isKAdmin($editor) && in_array(strtolower($u->getUserIdentifier()),['kadmin','kflow360'],true)) continue;
            $label=$u->getFullName().' · '.$u->getUserIdentifier();
            $authors[$u->getId()]=$label;
            if ($kind==='finance' ? (in_array(User::ROLE_ADMIN,$u->getRoles(),true) || in_array('finance_approve',$member->getMenuPermissions(),true)) : PortalApproval::canApprove($u)) {
                $eligible[$u->getId()]=$label;
            }
        }
        $admin=$this->em->createQueryBuilder()->select('u')->from(User::class,'u')->where("LOWER(u.username)='kadmin'")->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ((!$editor || $this->access->isKAdmin($editor)) && $admin && in_array(User::ROLE_ADMIN,$admin->getRoles(),true)) $eligible[$admin->getId()]=$admin->getUserIdentifier();
        natcasesort($eligible);
        natcasesort($authors);
        return compact('authors','eligible');
    }

    public function rules(int $connection): array
    {
        $list=$this->db->fetchAllAssociative('SELECT * FROM kflow_approval_rule WHERE connection_id=? ORDER BY process,author_id',[$connection]);
        foreach ($list as &$rule) $rule['levels']=json_decode($rule['levels'],true,32,JSON_THROW_ON_ERROR);
        return $list;
    }

    public function configure(ErpConnection $c, string $kind, int $author, array $post, User $user): void
    {
        if (!$this->access->canGovern($user) || $this->access->activeCompany($user)?->getId()!==$c->getCompany()->getId() || !isset(self::KINDS[$kind])) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException();
        }
        ['authors'=>$authors,'eligible'=>$eligible]=$this->people($c,$kind,$user);
        if ($author!==0 && !isset($authors[$author])) throw new InvalidArgumentException('Selecione um solicitante desta filial.');
        if ($kind==='finance') unset($eligible[$author]);
        $remove=($post['action']??'')==='remove';
        $levels=$remove ? [] : self::validate((array)($post['levels']??[]),$eligible);
        $this->db->transactional(function() use($c,$kind,$author,$post,$user,$levels,$remove) {
            $key=['connection_id'=>$c->getId(),'process'=>$kind,'author_id'=>$author];
            $before=$this->db->fetchAssociative('SELECT * FROM kflow_approval_rule WHERE connection_id=? AND process=? AND author_id=? FOR UPDATE',array_values($key));
            if (($post['version']??null)!==($before['version']??'') || ($remove && !$before)) throw new InvalidArgumentException('Regra alterada. Atualize a página.');
            $values=['levels'=>json_encode($levels,JSON_THROW_ON_ERROR),'version'=>bin2hex(random_bytes(16)),'updated_by'=>$user->getId()];
            if ($remove) $this->db->delete('kflow_approval_rule',$key);
            elseif ($before) $this->db->update('kflow_approval_rule',$values,$key);
            else $this->db->insert('kflow_approval_rule',$key+$values);
            $this->audit->record($remove?'approval.rule.removed':'approval.rule.saved',$kind,(string)$author,$c->getCompany()->getId(),$before?:[],$key+['levels'=>$levels]);
        });
    }

    public static function plan(array $levels, int $cents, int $exclude=0): array
    {
        $steps=[];
        foreach ($levels as $level) {
            $level['users']=array_values(array_diff($level['users'],[$exclude]));
            if (!$level['users']) throw new InvalidArgumentException('Falta outro aprovador financeiro neste nível. Confira as alçadas.');
            $steps[]=$level;
            if ($level['cap']===null || $level['cap'] >= $cents) {
                return ['steps'=>$steps,'index'=>0,'current'=>$steps[0]['users'],'trail'=>[],'amount'=>$cents,'token'=>bin2hex(random_bytes(16))];
            }
        }
        throw new InvalidArgumentException('O valor excede a alçada máxima. Peça ao administrador para revisar os limites.');
    }

    public function start(int $connection, string $kind, int $author, array $data): ?array
    {
        $source=!empty($data['_product_need_id']) ? 'needs' : $kind;
        $raw=$this->db->fetchOne('SELECT levels FROM kflow_approval_rule WHERE connection_id=? AND process IN (?,?) AND author_id IN (0,?) ORDER BY (process=?) DESC, author_id DESC LIMIT 1',[$connection,$kind,$source,$author,$source]);
        if (!$raw) return null;
        if ($kind==='finance') $amount=self::cents($data['amount']);
        else {
            $total=(float)($data['estimated_total']??0);
            if (!is_finite($total) || $total<0 || $total>9999999999999.99) throw new InvalidArgumentException('Valor estimado inválido para aprovação.');
            $amount=(int)round($total*100);
        }
        return self::plan(json_decode($raw,true,32,JSON_THROW_ON_ERROR),$amount,$kind==='finance'?$author:0);
    }

    public static function decide(array $plan, User $user, string $token, bool $approve, string $reason): array
    {
        if (!hash_equals($plan['token'],$token) || !in_array($user->getId(),$plan['current'],true)) {
            throw new InvalidArgumentException('Esta etapa já foi decidida ou pertence a outro aprovador. Atualize a fila.');
        }
        $i=$plan['index'];
        $plan['trail'][]=['level'=>$i+1,'actor_id'=>$user->getId(),'actor'=>$user->getUserIdentifier(),'at'=>gmdate('c'),
            'decision'=>$approve?'approved':'rejected','reason'=>$reason];
        $plan['current']=$approve ? ($plan['steps'][$i+1]['users']??[]) : [];
        if ($plan['current']) ++$plan['index'];
        $plan['token']=bin2hex(random_bytes(16));
        return $plan;
    }
}
