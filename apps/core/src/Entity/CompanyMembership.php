<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'company_membership')]
#[ORM\UniqueConstraint(name: 'UNIQ_COMPANY_MEMBERSHIP_CONNECTION', columns: ['company_id', 'user_id', 'erp_connection_id'])]
#[ORM\HasLifecycleCallbacks]
class CompanyMembership
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'erp_connection_id', nullable: true, onDelete: 'SET NULL')]
    private ?ErpConnection $erpConnection = null;

    #[ORM\Column(name: 'erp_identifier', length: 160, nullable: true)]
    private ?string $erpIdentifier = null;

    #[ORM\Column(name: 'erp_display_name', length: 220, nullable: true)]
    private ?string $erpDisplayName = null;

    #[ORM\Column(name: 'erp_email', length: 180, nullable: true)]
    private ?string $erpEmail = null;

    #[ORM\Column(name: 'erp_cost_center_code', length: 80, nullable: true)]
    private ?string $erpCostCenterCode = null;

    #[ORM\Column(name: 'erp_cost_center_name', length: 180, nullable: true)]
    private ?string $erpCostCenterName = null;

    /** @var array<string, scalar|null> */
    #[ORM\Column(name: 'erp_profile', type: Types::JSON)]
    private array $erpProfile = [];

    #[ORM\Column(name: 'access_origin', length: 24)]
    private string $accessOrigin = 'platform';

    /** @var list<string> */
    #[ORM\Column(name: 'menu_permissions', type: Types::JSON)]
    private array $menuPermissions = [];

    #[ORM\Column(name: 'is_active')]
    private bool $isActive = true;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(Company $company, User $user)
    {
        $this->company = $company;
        $this->user = $user;
        $this->createdAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function updateTimestamp(): void { $this->updatedAt = new \DateTimeImmutable(); }
    public function getCompany(): Company { return $this->company; }
    public function getUser(): User { return $this->user; }
    public function getErpConnection(): ?ErpConnection { return $this->erpConnection; }
    public function setErpConnection(?ErpConnection $erpConnection): static { $this->erpConnection = $erpConnection; return $this; }
    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $isActive): static { $this->isActive = $isActive; return $this; }
    /** @return list<string> */ public function getMenuPermissions(): array { return $this->menuPermissions; }
    /** @param list<string> $permissions */ public function setMenuPermissions(array $permissions): static { $this->menuPermissions = array_values(array_unique($permissions)); return $this; }
    /** @param array<string, scalar|null>|null $profile */
    public function setErpIdentity(?string $identifier, ?string $name, ?string $email, ?string $costCenterCode = null, ?string $costCenterName = null, ?array $profile = null): static
    {
        $this->erpIdentifier = $identifier;
        $this->erpDisplayName = $name;
        $this->erpEmail = $email;
        $this->erpCostCenterCode = $costCenterCode;
        $this->erpCostCenterName = $costCenterName;
        if (null !== $profile) $this->erpProfile = $profile;

        return $this;
    }
    public function getErpIdentifier(): ?string { return $this->erpIdentifier; }
    public function getErpDisplayName(): ?string { return $this->erpDisplayName; }
    public function getErpEmail(): ?string { return $this->erpEmail; }
    public function getErpCostCenterCode(): ?string { return $this->erpCostCenterCode; }
    public function getErpCostCenterName(): ?string { return $this->erpCostCenterName; }
    /** @return array<string, scalar|null> */ public function getErpProfile(): array { return $this->erpProfile; }
    public function getAccessOrigin(): string { return $this->accessOrigin; }
    public function setAccessOrigin(string $accessOrigin): static { $this->accessOrigin = in_array($accessOrigin, ['platform', 'erp'], true) ? $accessOrigin : 'platform'; return $this; }
}
