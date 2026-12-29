<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261105120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Scopes platform memberships to the ERP connection and preserves ERP identity and cost-center context.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE company_membership ADD erp_connection_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE company_membership ADD erp_cost_center_code VARCHAR(80) DEFAULT NULL');
        $this->addSql('ALTER TABLE company_membership ADD erp_cost_center_name VARCHAR(180) DEFAULT NULL');
        $this->addSql("ALTER TABLE company_membership ADD erp_profile JSON NOT NULL DEFAULT '{}'");
        $this->addSql('DROP INDEX UNIQ_COMPANY_MEMBERSHIP');

        // Existing access was company-scoped. Copy it to every active ERP
        // connection in the company before retiring the legacy null row.
        $this->addSql(<<<'SQL'
INSERT INTO company_membership
    (company_id, user_id, erp_connection_id, erp_identifier, erp_display_name, erp_email, erp_cost_center_code, erp_cost_center_name, erp_profile, access_origin, menu_permissions, is_active, created_at, updated_at)
SELECT
    membership.company_id, membership.user_id, connection.id, membership.erp_identifier, membership.erp_display_name, membership.erp_email, membership.erp_cost_center_code, membership.erp_cost_center_name, membership.erp_profile, membership.access_origin, membership.menu_permissions, membership.is_active, membership.created_at, membership.updated_at
FROM company_membership membership
JOIN erp_connection connection ON connection.company_id = membership.company_id AND connection.is_active = TRUE
WHERE membership.erp_connection_id IS NULL
SQL);
        $this->addSql(<<<'SQL'
DELETE FROM company_membership membership
WHERE membership.erp_connection_id IS NULL
  AND EXISTS (SELECT 1 FROM erp_connection connection WHERE connection.company_id = membership.company_id AND connection.is_active = TRUE)
SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_COMPANY_MEMBERSHIP_CONNECTION ON company_membership (company_id, user_id, erp_connection_id)');
        $this->addSql('CREATE INDEX IDX_COMPANY_MEMBERSHIP_CONNECTION ON company_membership (erp_connection_id)');
        $this->addSql('ALTER TABLE company_membership ADD CONSTRAINT FK_COMPANY_MEMBERSHIP_CONNECTION FOREIGN KEY (erp_connection_id) REFERENCES erp_connection (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Memberships are duplicated intentionally to preserve access for every active ERP connection.');
    }
}
