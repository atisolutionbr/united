<?php

namespace App\Twig;

use App\Entity\User;
use App\Service\KFlowAccess;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class KFlowContextExtension extends AbstractExtension
{
    public function __construct(private readonly KFlowAccess $access, private readonly Security $security) {}
    public function getFunctions(): array { return [new TwigFunction('kflow_simple', function(): bool {
        $user=$this->user();
        return $user !== null && !\App\Service\PortalApproval::canApprove($user)
            && !$this->access->can($user,'finance_approve') && !$this->access->can($user,'approval');
    }), new TwigFunction('kflow_govern', fn()=> $this->access->canGovern($this->user())), new TwigFunction('kflow_can', $this->can(...)), new TwigFunction('kflow_is_kadmin', $this->isKAdmin(...)), new TwigFunction('kflow_is_admin', $this->isAdmin(...)), new TwigFunction('kflow_active_company', $this->activeCompany(...)), new TwigFunction('kflow_companies', $this->companies(...)), new TwigFunction('kflow_active_erp', $this->activeErp(...)), new TwigFunction('kflow_available_erps', $this->availableErps(...))]; }
    public function can(string $menu): bool { return $this->access->can($this->user(), $menu); }
    public function isKAdmin(): bool { return $this->access->isKAdmin($this->user()); }
    public function isAdmin(): bool { return $this->access->isPlatformAdmin($this->user()); }
    public function activeCompany(): ?\App\Entity\Company { return $this->access->activeCompany($this->user()); }
    /** @return list<\App\Entity\Company> */
    public function companies(): array { return $this->access->companies($this->user()); }
    public function activeErp(): ?string { return $this->access->activeErp($this->user()); }
    /** @return list<string> */ public function availableErps(): array { return $this->access->availableErps($this->user()); }
    private function user(): ?User { $user = $this->security->getUser(); return $user instanceof User ? $user : null; }
}
