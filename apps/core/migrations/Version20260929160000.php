<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260929160000 extends AbstractMigration
{
    public function getDescription(): string { return 'Grupos de empresas e vinculos de CNPJ'; }
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE kflow_company_group (id SERIAL PRIMARY KEY, name VARCHAR(160) NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->addSql('CREATE UNIQUE INDEX kflow_company_group_name ON kflow_company_group (LOWER(name))');
        $this->addSql('CREATE TABLE kflow_company_group_member (company_id INT PRIMARY KEY REFERENCES company(id), group_id INT NOT NULL REFERENCES kflow_company_group(id))');
        $this->addSql('CREATE INDEX kflow_company_group_member_group ON kflow_company_group_member(group_id)');
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kflow_company_group_member');
        $this->addSql('DROP TABLE kflow_company_group');
    }
}
