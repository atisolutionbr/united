<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261006120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Alinha as etapas de cadastro, requisicao e solicitacao e adiciona indices operacionais.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE kflow_document SET stage = CASE stage
                WHEN 'stock' THEN 'technical-validation'
                WHEN 'request-approval' THEN 'technical-validation'
                WHEN 'request-check' THEN 'fiscal'
                WHEN 'quotation' THEN 'fiscal'
                WHEN 'quotation-approval' THEN 'technical-registration'
                WHEN 'quotation-check' THEN 'technical-registration'
                WHEN 'purchase-order' THEN 'logistics'
                WHEN 'cash-flow' THEN 'logistics'
                WHEN 'order-approval' THEN 'compliance'
                WHEN 'supplier' THEN 'final-result'
                WHEN 'invoice' THEN 'final-result'
                WHEN 'complete' THEN 'erp-integration'
                ELSE stage
            END
            WHERE stage IN ('stock','request-approval','request-check','quotation','quotation-approval','quotation-check','purchase-order','cash-flow','order-approval','supplier','invoice','complete')
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS kflow_document_stage_scope ON kflow_document(connection_id, kind, stage, id DESC)');
        $this->addSql('CREATE INDEX IF NOT EXISTS kflow_erp_write_status_scope ON kflow_erp_write(connection_id, form, status, id DESC)');
        $this->addSql('CREATE INDEX IF NOT EXISTS kflow_quote_invitation_status ON kflow_quote_invitation(procurement_id, submitted_at, sent_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS kflow_quote_invitation_status');
        $this->addSql('DROP INDEX IF EXISTS kflow_erp_write_status_scope');
        $this->addSql('DROP INDEX IF EXISTS kflow_document_stage_scope');
    }
}
