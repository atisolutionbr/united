<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260930100000 extends AbstractMigration
{
    public function getDescription(): string { return 'Snapshots ERP desacoplados e indices operacionais medidos.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE kflow_erp_snapshot (connection_id INT NOT NULL REFERENCES erp_connection(id) ON DELETE CASCADE, dataset VARCHAR(32) NOT NULL, page INT NOT NULL, payload JSONB NOT NULL, fetched_at TIMESTAMP NOT NULL, last_attempt_at TIMESTAMP NOT NULL, last_error VARCHAR(500) DEFAULT NULL, latency_ms INT NOT NULL DEFAULT 0, PRIMARY KEY(connection_id, dataset, page))');
        $this->addSql("CREATE INDEX kflow_procurement_status_scope ON kflow_procurement(connection_id, (state->>'status'), id DESC)");
        $this->addSql('CREATE INDEX kflow_audit_tenant_id_desc ON audit_logs(tenant_id, id DESC)');
        $this->addSql('CREATE INDEX kflow_supplier_active_name ON kflow_procurement_supplier(connection_id, active, name)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX kflow_supplier_active_name');
        $this->addSql('DROP INDEX kflow_audit_tenant_id_desc');
        $this->addSql('DROP INDEX kflow_procurement_status_scope');
        $this->addSql('DROP TABLE kflow_erp_snapshot');
    }
}
