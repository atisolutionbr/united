<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261106124500 extends AbstractMigration
{
    public function getDescription(): string { return 'Stores whether a company uses project controls in procurement documents.'; }
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE company ADD projects_enabled BOOLEAN NOT NULL DEFAULT FALSE'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE company DROP projects_enabled'); }
}
