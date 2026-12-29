<?php
namespace App\Service;

use App\Entity\{CompanyMembership,ErpConnection,User};
use Doctrine\ORM\EntityManagerInterface;

/** Local authors keep their own allocation. Only the ERP identity is delegated. */
final class PlatformRequester
{
    public const LOGIN = 'kflow360';
    public const HOLD = 'Envio pendente. Configure a conta kflow360 e o código de usuário no ERP desta filial. Nenhum envio foi feito.';

    public function __construct(private EntityManagerInterface $em) {}

    public function membership(ErpConnection $connection, User $user): ?CompanyMembership
    {
        return $this->em->getRepository(CompanyMembership::class)->findOneBy([
            'company'=>$connection->getCompany(), 'user'=>$user, 'isActive'=>true, 'erpConnection'=>$connection,
        ]);
    }

    public static function local(?CompanyMembership $member): bool
    {
        return $member && $member->getAccessOrigin()==='platform' && trim((string)$member->getErpIdentifier())==='';
    }

    public function technicalCode(ErpConnection $c): ?string
    {
        $settings=$c->getSettingsForMethod($c->getConnectionMethod() ?? '');
        if (strcasecmp(trim((string)($settings['username']??'')), self::LOGIN)!==0) return null;
        $ids=$this->em->getConnection()->fetchFirstColumn(
            'SELECT m.erp_identifier FROM company_membership m JOIN app_user u ON u.id=m.user_id
             WHERE m.company_id=? AND m.erp_connection_id=? AND m.is_active AND lower(u.username)=?',
            [$c->getCompany()->getId(),$c->getId(),self::LOGIN]
        );
        $code=count($ids)===1 ? trim((string)$ids[0]) : '';
        if (strcasecmp($c->getErpName(),'Senior')===0 && (!ctype_digit($code) || (int)$code<1)) return null;
        return $code!=='' ? $code : null;
    }

    public static function center(?CompanyMembership $member): string
    {
        $center=trim((string)$member?->getErpCostCenterCode());
        if (!self::local($member) || $center==='') {
            throw new \InvalidArgumentException('Informe o centro de custo no cadastro do usuário do KFlow360 para esta filial.');
        }
        return $center;
    }

    public function technicalForDepartment(ErpConnection $c,int $authorId): string
    {
        $user=$this->em->find(User::class,$authorId);
        if (!$user || !self::local($this->membership($c,$user))) throw new \InvalidArgumentException('O acesso do autor mudou. Revise a autorização da filial.');
        return $this->technicalCode($c) ?? throw new \InvalidArgumentException(self::HOLD);
    }

    public function assertAuthor(ErpConnection $c,int $id,string $savedCenter): string
    {
        $author=$this->em->find(User::class,$id);
        if (!$author || self::center($this->membership($c,$author))!==$savedCenter) {
            throw new \InvalidArgumentException('O vínculo ou centro de custo do autor mudou. Revise o documento e solicite nova aprovação.');
        }
        return $this->technicalCode($c) ?? throw new \InvalidArgumentException(self::HOLD);
    }

    public static function stamp(array $data, array $context): array
    {
        if (!empty($context['department'])) {
            $data['_department']=$context['department'];
            $data['cost_center']=$context['department']['cost_center'];
        }
        if (empty($context['platform_only'])) return $data;
        if ($context['cost_center']==='') throw new \InvalidArgumentException('Preencha o centro de custo no cadastro do usuário do KFlow360 nesta filial.');
        $data['_platform_only']=true;
        $data['cost_center']=$context['cost_center'];
        $data['application_user_code']=$data['erp_requester_code']=$context['application_user_code'];
        return $data;
    }

    public function forDelivery(ErpConnection $c,int $authorId,array $data): array
    {
        $code=!empty($data['_department']) ? $this->technicalForDepartment($c,$authorId) : $this->assertAuthor($c,$authorId,(string)($data['cost_center']??''));
        $data['erp_requester_code']=$data['application_user_code']=$code;
        $data['items']=self::authorItems($data,$data['items']);
        return $data;
    }

    public static function authorItems(array $data, array $items): array
    {
        foreach ($items as &$item) {
            $item['erp_requester_code']=$item['application_user_code']=$data['application_user_code']??$data['erp_requester_code']??'';
            $item['cost_center']=$item['_line_department']['cost_center']??$data['cost_center'];
        }
        unset($item);
        return $items;
    }
}
