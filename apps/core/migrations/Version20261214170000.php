<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Títulos de fornecedores, tipos de título e departamentos por filial e ambiente.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kflow_finance_category ADD title_label VARCHAR(200)');
        $this->addSql(<<<'SQL'
            CREATE TABLE kflow_finance_department (
                id BIGSERIAL PRIMARY KEY,
                scope VARCHAR(64) NOT NULL,
                name VARCHAR(90) NOT NULL,
                cost_center VARCHAR(40) NOT NULL,
                center_label VARCHAR(200) NOT NULL,
                active SMALLINT NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
                revision INTEGER NOT NULL DEFAULT 1
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX finance_department_name ON kflow_finance_department (scope,lower(name))');
        $this->addSql('ALTER TABLE kflow_payable ADD department_id BIGINT REFERENCES kflow_finance_department(id), ADD document VARCHAR(100)');
        $this->addSql('CREATE INDEX finance_pending_department ON kflow_payable (scope,department_id) WHERE department_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preservar os documentos e os departamentos dos títulos financeiros.');
    }
}
