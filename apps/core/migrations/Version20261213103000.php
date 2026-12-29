<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213103000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Finanças: categorias, colaboradores, alçadas e títulos a pagar isolados por conexão e ambiente.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE kflow_finance_category (
                id BIGSERIAL PRIMARY KEY,
                scope VARCHAR(64) NOT NULL,
                name VARCHAR(90) NOT NULL,
                account VARCHAR(40) NOT NULL,
                title_type VARCHAR(30) NOT NULL,
                transaction_code VARCHAR(30) NOT NULL,
                active SMALLINT NOT NULL DEFAULT 1,
                revision INTEGER NOT NULL DEFAULT 1
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX finance_category_name ON kflow_finance_category (scope, lower(name))');
        $this->addSql(<<<'SQL'
            CREATE TABLE kflow_finance_employee (
                scope VARCHAR(64) NOT NULL,
                user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
                supplier VARCHAR(40) NOT NULL,
                approver_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
                PRIMARY KEY (scope, user_id),
                CHECK (user_id <> approver_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE kflow_finance_binding (
                scope VARCHAR(64) PRIMARY KEY,
                config JSONB NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE kflow_payable (
                id BIGSERIAL PRIMARY KEY,
                scope VARCHAR(64) NOT NULL,
                connection_id INT NOT NULL,
                company_id INT NOT NULL,
                author_id INT NOT NULL,
                approver_id INT NOT NULL,
                category_id BIGINT NOT NULL REFERENCES kflow_finance_category(id),
                supplier VARCHAR(40) NOT NULL,
                title_type VARCHAR(30) NOT NULL,
                reference VARCHAR(40) NOT NULL,
                amount NUMERIC(15,2) NOT NULL CHECK (amount > 0),
                due_date DATE NOT NULL,
                snapshot JSONB NOT NULL,
                request_key VARCHAR(64) NOT NULL UNIQUE,
                state VARCHAR(16) NOT NULL DEFAULT 'pending',
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                decided_at TIMESTAMPTZ,
                finished_at TIMESTAMPTZ,
                reason VARCHAR(500),
                erp_number VARCHAR(100),
                CHECK (author_id <> approver_id),
                CHECK (state IN ('pending','rejected','sending','confirmed','review','failed')),
                CHECK (state <> 'confirmed' OR (erp_number IS NOT NULL AND decided_at IS NOT NULL))
            )
            SQL);
        $this->addSql("CREATE UNIQUE INDEX finance_title_key ON kflow_payable (scope, supplier, title_type, reference) WHERE state NOT IN ('rejected','failed')");
        $this->addSql('CREATE INDEX finance_by_author ON kflow_payable (scope, author_id, id DESC)');
        $this->addSql('CREATE INDEX finance_by_approver ON kflow_payable (scope, approver_id, state, id DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preservar títulos e decisões financeiras.');
    }
}
