<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string {return 'Rascunhos, prazos, anexos, compras e recebimento por conexão.';}
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE kflow_approval_rule DROP CONSTRAINT kflow_approval_rule_process_check, ADD CONSTRAINT kflow_approval_rule_process_check CHECK(process IN ('needs','requests','requisitions','finance','receipts','purchase-orders'))");
        $this->addSql('CREATE SEQUENCE kflow_new_draft_id AS INTEGER');
        $this->addSql("ALTER TABLE company ADD payable_days SMALLINT NOT NULL DEFAULT 1 CHECK(payable_days>=1)");
        $this->addSql("CREATE TABLE kflow_attachment (payable_id INT PRIMARY KEY REFERENCES kflow_payable(id), mime TEXT NOT NULL, body TEXT NOT NULL, digest TEXT NOT NULL)");
        $this->addSql("CREATE TABLE kflow_workload (document_id INT PRIMARY KEY REFERENCES kflow_document(id), buyer INT REFERENCES app_user(id), complexity SMALLINT NOT NULL, deadline DATE NOT NULL, changed_at TIMESTAMPTZ DEFAULT NOW())");
        $this->addSql("CREATE TABLE kflow_inbound (id SERIAL PRIMARY KEY, connection_id INT NOT NULL REFERENCES erp_connection(id), actor_id INT NOT NULL REFERENCES app_user(id), access_key CHAR(44) NOT NULL, state TEXT NOT NULL, detail JSONB NOT NULL, xml TEXT NOT NULL, files JSONB NOT NULL, events JSONB NOT NULL DEFAULT '[]', created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), UNIQUE(connection_id,access_key))");
        $this->addSql("CREATE INDEX kflow_inbound_queue ON kflow_inbound(connection_id,state,id DESC)");
        $this->addSql("CREATE INDEX kflow_portal_trail ON kflow_process_audit(document_id,connection_id,id)");
    }
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Os rascunhos devem ser preservados.');
    }
}
