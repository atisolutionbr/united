<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{ErpConnection,User};
use App\Service\Finance\{FinanceDirectory,PayableContract};
use Doctrine\DBAL\Connection;

/** One branch and one chart of accounts per decision. Never infer a link from a similar name. */
final class DepartmentAllocation
{
    public function __construct(private Connection $db, private FinanceDirectory $directory) {}

    private function links(ErpConnection $c, User $user): array
    {
        $membership=$this->db->fetchOne('SELECT erp_profile FROM company_membership WHERE is_active AND company_id=? AND user_id=? AND erp_connection_id=?',[$c->getCompany()->getId(),$user->getId(),$c->getId()]);
        return json_decode($membership ?: '{}',true)['departments']??[];
    }

    public function restricted(ErpConnection $c, User $user): bool {return (bool)$this->links($c,$user);}

    public function options(ErpConnection $c, ?User $user=null): array
    {
        try { $ctx=PayableContract::context($c); }
        catch (\InvalidArgumentException) { return []; }
        $links=$user?$this->links($c,$user):[];
        $rows=$this->db->fetchAllAssociative(
            'SELECT id, revision, name, cost_center, center_label FROM kflow_finance_department WHERE scope=? AND active=1 ORDER BY name',
            [$ctx['scope']]
        );
        return $links ? array_values(array_filter($rows,fn($row)=>in_array((string)$row['id'],$links,true))) : $rows;
    }

    public function choose(ErpConnection $c, User $user, string $value, array $context): array
    {
        if ($this->restricted($c,$user) && ($value==='' || str_starts_with($value,'erp:'))) throw new \InvalidArgumentException('Selecione um departamento autorizado.');
        if ($value==='') {
            if ($context['platform_only'] && $context['cost_center']==='') throw new \InvalidArgumentException('Selecione o departamento que receberá esta compra.');
            return $context;
        }
        $ctx=PayableContract::context($c);
        if (str_starts_with($value,'erp:')) {
            [$code,$name]=$this->directory->resolve($ctx,$user,'center',substr($value,4));
            $dept=['id'=>0,'revision'=>0,'name'=>$name ?: $code,'cost_center'=>$code];
        } else {
            $dept=null;
            foreach ($this->options($c,$user) as $row) {
                if ($value===$row['id'].'-'.$row['revision']) $dept=$row;
            }
            if (!$dept) throw new \InvalidArgumentException('Departamento alterado ou indisponível nesta filial. Selecione novamente.');
        }
        $context['department']=$dept+['scope'=>$ctx['scope']];
        $context['cost_center']=$dept['cost_center'];
        return $context;
    }

    public function verify(ErpConnection $c,array $data): void
    {
        $dept=$data['_department']??null;
        if (!$dept) return;
        if ($dept['scope']===PayableContract::context($c)['scope'] && $dept['cost_center']===$data['cost_center']) {
            if (!$dept['id']) return;
            foreach ($this->options($c) as $row) {
                if ($row['id']===$dept['id'] && $row['revision']===$dept['revision'] && $row['cost_center']===$data['cost_center']) return;
            }
        }
        throw new \InvalidArgumentException('O vínculo do departamento mudou. Revise o documento antes de enviá-lo.');
    }
}
