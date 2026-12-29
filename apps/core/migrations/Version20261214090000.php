<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214090000 extends AbstractMigration
{
    public function getDescription(): string { return 'Alçadas cumulativas por conexão, processo e solicitante.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE kflow_approval_rule (
            connection_id INT NOT NULL REFERENCES erp_connection(id) ON DELETE CASCADE,
            process VARCHAR(24) NOT NULL CHECK(process IN ('needs','requests','requisitions','finance')),
            author_id INT NOT NULL CHECK (author_id>=0),
            levels JSONB NOT NULL CHECK(jsonb_array_length(levels)>0),
            version VARCHAR(32) NOT NULL, updated_by INT NOT NULL,
            PRIMARY KEY(connection_id,process,author_id))");
        $this->addSql('CREATE INDEX kflow_approval_documents ON kflow_document(connection_id,kind,delivery_status,id)');
        $this->addSql("CREATE INDEX kflow_approval_log ON kflow_process_audit(connection_id,actor_id,id) WHERE action IN ('document.portal.approved','document.portal.rejected')");
        $this->addSql("CREATE UNIQUE INDEX finance_resubmitted_once ON kflow_payable ((snapshot->>'previous_id')) WHERE snapshot->>'previous_id' IS NOT NULL");
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preservar alçadas existentes.'); }
}
