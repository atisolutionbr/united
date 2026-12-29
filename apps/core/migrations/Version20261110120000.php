<?php

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110120000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE branch_organization (id SERIAL PRIMARY KEY, name VARCHAR(160) NOT NULL UNIQUE)');
        $this->addSql('ALTER TABLE company ADD organization_id INT REFERENCES branch_organization(id), ADD branch_code VARCHAR(40), ADD UNIQUE (organization_id, branch_code)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company DROP COLUMN organization_id, DROP COLUMN branch_code');
        $this->addSql('DROP TABLE branch_organization');
    }
}
