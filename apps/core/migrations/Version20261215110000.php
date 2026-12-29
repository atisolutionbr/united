<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215110000 extends AbstractMigration
{
    public function getDescription(): string {return 'Rascunhos privados de compras e consulta por filial.';}
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE kflow_purchase_draft (
            connection_id INT NOT NULL REFERENCES erp_connection(id) ON DELETE CASCADE,
            actor_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
            kind VARCHAR(40) NOT NULL, document_id INT NOT NULL DEFAULT 0,
            revision VARCHAR(32) NOT NULL, content JSONB NOT NULL,
            updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            PRIMARY KEY(connection_id, actor_id, kind, document_id))");
        $this->addSql('CREATE INDEX kflow_document_management ON kflow_document(connection_id, actor_id, id DESC)');
    }
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Os rascunhos devem ser preservados.');
    }
}
