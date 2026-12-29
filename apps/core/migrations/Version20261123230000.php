<?php
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123230000 extends AbstractMigration
{
    public function getDescription(): string { return 'Conferência persistente e somente leitura dos documentos enviados ao ERP.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE kflow_document_verification (
            document_id INT PRIMARY KEY REFERENCES kflow_document(id) ON DELETE CASCADE,
            binding_id INT NOT NULL, config JSONB NOT NULL, response_refs JSONB NOT NULL DEFAULT '[]',
            acknowledged BOOLEAN, state VARCHAR(40) NOT NULL DEFAULT 'pending', message TEXT NOT NULL DEFAULT '',
            attempts INT NOT NULL DEFAULT 0, cursor JSONB NOT NULL DEFAULT '{}', evidence JSONB NOT NULL DEFAULT '[]',
            started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, checked_at TIMESTAMP, verified_at TIMESTAMP, next_check_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            lease_until TIMESTAMP, lease_token VARCHAR(48))");
        $this->addSql('CREATE INDEX kflow_document_verification_due ON kflow_document_verification(next_check_at) WHERE verified_at IS NULL');
        $this->addSql("INSERT INTO kflow_document_verification(document_id,binding_id,config,acknowledged)
            SELECT d.id,b.id,b.config::jsonb,CASE WHEN d.delivery_status='sent' THEN TRUE ELSE NULL END
            FROM kflow_document d JOIN LATERAL (SELECT id,config FROM kflow_process_binding
                WHERE connection_id=d.connection_id AND process=d.kind AND config->>'purpose'='create'
                AND (id=(SELECT (details->>'binding')::INT FROM kflow_process_audit WHERE document_id=d.id AND action='document.send.started' ORDER BY id DESC LIMIT 1)
                    OR 1=(SELECT COUNT(*) FROM kflow_process_binding p WHERE p.connection_id=d.connection_id AND p.process=d.kind AND p.config->>'purpose'='create')) ORDER BY id LIMIT 1) b ON TRUE
            WHERE d.delivery_status IN ('sent','submitted','unconfirmed','sending') AND d.kind IN ('requests','requisitions')");
        $this->addSql("UPDATE kflow_document SET delivery_status='submitted' WHERE delivery_status='sent' AND kind IN ('requests','requisitions')");
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kflow_document_verification');
        // Keep unverified documents unconfirmed when rolling back; never invent ERP evidence.
        $this->addSql("UPDATE kflow_document SET delivery_status='unconfirmed' WHERE delivery_status='submitted'");
    }
}
