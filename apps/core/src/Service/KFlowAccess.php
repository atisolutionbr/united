<?php

namespace App\Service;

use App\Entity\Company;
use App\Entity\CompanyMembership;
use App\Entity\ErpConnection;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

final class KFlowAccess
{
    /** @var array<string, string> */
    private const MENUS = [
        'dashboard' => 'Visão Geral', 'products' => 'Produtos', 'services' => 'Serviços', 'clients' => 'Clientes',
        'suppliers' => 'Fornecedor', 'carriers' => 'Transportador', 'requisition' => 'Requisição',
        'product_needs' => 'Necessidade de Produtos', 'solicitation' => 'Solicitação', 'approval' => 'Aprovações', 'connections' => 'Conectar ERP',
        'rfq' => 'Cotações / RFQ', 'supplier_portal' => 'Portal Fornecedor', 'comparison' => 'Mapa Comparativo',
        'orders' => 'Pedidos', 'receipts' => 'Regularização da NF', 'invoices' => 'Faturas / Match', 'payments' => 'Pagamentos',
        'finance_entries' => 'Lançamentos financeiros', 'finance_approve' => 'Aprova lançamentos financeiros',
    ];

    /** @var array<int, Company|null> */ private array $activeCompanies = [];
    /** @var array<int, list<Company>> */ private array $companies = [];
    /** @var array<int, list<string>> */ private array $erpNames = [];
    /** @var array<string, CompanyMembership|null> */ private array $memberships = [];
    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly RequestStack $requestStack) {}
    /** @return array<string, string> */ public function menuOptions(): array { return self::MENUS; }
    public function isPlatformAdmin(?User $user): bool { return $user instanceof User && (in_array(User::ROLE_ADMIN, $user->getRoles(), true)); }
    public function isKAdmin(?User $user): bool
    {
        return $this->isPlatformAdmin($user)
            && 0 === strcasecmp('Kadmin', $user->getUserIdentifier());
    }
    public function canGovern(?User $user): bool
    {
        if ($this->isKAdmin($user)) return true;
        if (!$this->isPlatformAdmin($user)) return false;
        $company=$this->activeCompany($user);
        if (!$company?->getOrganization()) return false;
        return (bool)$this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM kflow_governance_grant g JOIN company c ON c.organization_id=g.organization_id
             JOIN company_membership m ON m.company_id=c.id AND m.user_id=g.user_id
             WHERE g.user_id=? AND c.id=? AND m.is_active AND c.is_active',
            [$user->getId(),$company->getId()]);
    }

    public function activeCompany(?User $user): ?Company
    {
        if (!$user instanceof User) return null;
        $userId = $user->getId() ?? 0;
        if (array_key_exists($userId, $this->activeCompanies)) return $this->activeCompanies[$userId];
        $session = $this->requestStack->getSession();
        $selectedId = $session?->get('kflow_company_id');
        $criteria = ['user' => $user, 'isActive' => true];
        if ($this->isKAdmin($user)) {
            $company = is_numeric($selectedId) ? $this->entityManager->getRepository(Company::class)->find((int) $selectedId) : null;
            if ($company instanceof Company && $company->isActive()) return $this->activeCompanies[$userId] = $company;
            return $this->activeCompanies[$userId] = $this->entityManager->getRepository(Company::class)->findOneBy(['isActive' => true], ['id' => 'ASC']);
        }
        $memberships = $this->entityManager->getRepository(CompanyMembership::class)->findBy($criteria, ['id' => 'ASC']);
        foreach ($memberships as $membership) if ($membership instanceof CompanyMembership && $membership->getCompany()->isActive() && ((string) $membership->getCompany()->getId() === (string) $selectedId || null === $selectedId)) return $this->activeCompanies[$userId] = $membership->getCompany();
        return $this->activeCompanies[$userId] = $this->companies($user)[0] ?? null;
    }
    /** @return list<Company> */
    public function companies(?User $user): array
    {
        if (!$user instanceof User) return [];
        $userId = $user->getId() ?? 0;
        if (isset($this->companies[$userId])) return $this->companies[$userId];
        if ($this->isKAdmin($user)) return $this->companies[$userId] = $this->entityManager->getRepository(Company::class)->findBy(['isActive' => true], ['name' => 'ASC']);
        $companies = [];
        foreach ($this->entityManager->getRepository(CompanyMembership::class)->findBy(['user' => $user, 'isActive' => true]) as $membership) {
            $company = $membership->getCompany();
            if ($company->isActive() && null !== $company->getId()) $companies[$company->getId()] = $company;
        }
        uasort($companies, static fn (Company $left, Company $right): int => strcasecmp($left->getName(), $right->getName()));

        return $this->companies[$userId] = array_values($companies);
    }
    public function can(?User $user, string $menu): bool
    {
        if ($this->isKAdmin($user)) return true;
        if ($this->isPlatformAdmin($user)) return $this->activeCompany($user) instanceof Company;
        // Settings are administrative even when an old membership grants them.
        if ('connections' === $menu || !array_key_exists($menu, self::MENUS)) return false;
        $company = $this->activeCompany($user);
        if (!$user instanceof User || !$company instanceof Company) return false;
        $membership = $this->membership($company, $user);
        if (!$membership instanceof CompanyMembership) return false;
        if ('erp' === $membership->getAccessOrigin() && 'connections' === $menu) return false;
        if ($menu==='product_needs') return in_array('product_needs',$membership->getMenuPermissions(),true) || in_array('requisition',$membership->getMenuPermissions(),true) || in_array('solicitation',$membership->getMenuPermissions(),true);
        return in_array($menu, $membership->getMenuPermissions(), true);
    }
    /** @return list<string> */
    public function availableErps(?User $user): array
    {
        $company = $this->activeCompany($user);
        if (!$user instanceof User || !$company instanceof Company) return [];
        $companyId = $company->getId() ?? 0;
        if (isset($this->erpNames[$companyId])) return $this->erpNames[$companyId];
        $connections = [];
        if ($this->isKAdmin($user)) {
            $connections = $this->entityManager->getRepository(ErpConnection::class)->findBy(['company' => $company, 'isActive' => true], ['erpName' => 'ASC']);
        } else {
            $legacyAccess = false;
            foreach ($this->entityManager->getRepository(CompanyMembership::class)->findBy(['company' => $company, 'user' => $user, 'isActive' => true]) as $membership) {
                $connection = $membership->getErpConnection();
                if ($connection instanceof ErpConnection && $connection->isActive()) $connections[$connection->getId() ?? spl_object_id($connection)] = $connection;
                if (null === $connection) $legacyAccess = true;
            }
            if ($legacyAccess && [] === $connections) {
                $connections = $this->entityManager->getRepository(ErpConnection::class)->findBy(['company' => $company, 'isActive' => true], ['erpName' => 'ASC']);
            }
        }
        $names = [];
        foreach ($connections as $connection) $names[$connection->getErpName()] = $connection->getErpName();
        natcasesort($names);

        return $this->erpNames[$companyId] = array_values($names);
    }
    public function activeErp(?User $user): ?string
    {
        $erps = $this->availableErps($user);
        $selected = (string) ($this->requestStack->getSession()?->get('kflow_selected_erp') ?? '');
        if (in_array($selected, $erps, true)) return $selected;
        return 1 === count($erps) ? $erps[0] : null;
    }
    public function activeMembership(?User $user): ?CompanyMembership
    {
        if (!$user instanceof User) return null;
        $company = $this->activeCompany($user);
        return $company instanceof Company ? $this->membership($company, $user) : null;
    }

    public function canAccessCompany(User $user, Company $company): bool
    {
        foreach ($this->companies($user) as $allowed) if ($allowed->getId() === $company->getId()) return true;
        return false;
    }

    public function canManageUser(User $actor, User $target): bool
    {
        if ($this->isKAdmin($actor)) return true;
        if (!$this->isPlatformAdmin($actor) || $this->isKAdmin($target) || !in_array($target->getId(), $actor->getManagedUserIds(), true)) return false;
        // Editing a shared account must not modify users belonging to another tenant.
        foreach ($this->companies($target) as $company) if (!$this->canAccessCompany($actor, $company)) return false;
        return true;
    }
    private function membership(Company $company, User $user): ?CompanyMembership
    {
        $erp = $this->activeErp($user) ?? 'default';
        $key = sprintf('%d:%d:%s', $company->getId(), $user->getId(), $erp);
        if (!array_key_exists($key, $this->memberships)) {
            $membership = null;
            if ('default' !== $erp) {
                $connection = $this->entityManager->getRepository(ErpConnection::class)->findOneBy(['company' => $company, 'erpName' => $erp, 'isActive' => true]);
                if ($connection instanceof ErpConnection) $membership = $this->entityManager->getRepository(CompanyMembership::class)->findOneBy(['company' => $company, 'user' => $user, 'erpConnection' => $connection, 'isActive' => true]);
            }
            $membership ??= $this->entityManager->getRepository(CompanyMembership::class)->findOneBy(['company' => $company, 'user' => $user, 'erpConnection' => null, 'isActive' => true]);
            $membership ??= $this->entityManager->getRepository(CompanyMembership::class)->findOneBy(['company' => $company, 'user' => $user, 'isActive' => true], ['id' => 'ASC']);
            $this->memberships[$key] = $membership instanceof CompanyMembership ? $membership : null;
        }

        return $this->memberships[$key];
    }
}
