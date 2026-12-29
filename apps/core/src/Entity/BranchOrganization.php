<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'branch_organization')]
class BranchOrganization
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(#[ORM\Column(length: 160, unique: true)] private string $name) {}

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
}
