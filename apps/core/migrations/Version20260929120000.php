<?php

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260929120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Compras operacionais locais, fornecedores convidados e anexos privados.'; }
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE kflow_procurement (id SERIAL PRIMARY KEY, connection_id INT NOT NULL REFERENCES erp_connection(id), document_id INT NOT NULL UNIQUE REFERENCES kflow_document(id), revision INT NOT NULL DEFAULT 1, state JSONB NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->addSql('CREATE INDEX kflow_procurement_scope ON kflow_procurement(connection_id, id)');
        $this->addSql('CREATE TABLE kflow_procurement_supplier (id SERIAL PRIMARY KEY, connection_id INT NOT NULL REFERENCES erp_connection(id), name VARCHAR(180) NOT NULL, document VARCHAR(30) NOT NULL, category VARCHAR(120) NOT NULL, score INT NOT NULL CHECK(score BETWEEN 0 AND 100), active BOOLEAN NOT NULL DEFAULT TRUE, UNIQUE(connection_id, document))');
        $this->addSql('CREATE TABLE kflow_procurement_file (id SERIAL PRIMARY KEY, procurement_id INT NOT NULL REFERENCES kflow_procurement(id), filename VARCHAR(180) NOT NULL, storage_key VARCHAR(64) NOT NULL UNIQUE, mime VARCHAR(80) NOT NULL, actor_id INT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->addSql('CREATE INDEX IF NOT EXISTS kflow_audit_tenant_time ON audit_logs(tenant_id, created_at)');
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kflow_procurement_file');
        $this->addSql('DROP TABLE kflow_procurement_supplier');
        $this->addSql('DROP TABLE kflow_procurement');
    }
}
