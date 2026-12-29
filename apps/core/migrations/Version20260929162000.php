<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20260929162000 extends AbstractMigration
{
    public function getDescription(): string { return 'Convites externos de cotacao, anexos e avaliacoes de fornecedor'; }
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kflow_procurement_supplier ADD email VARCHAR(180) DEFAULT NULL');
        $this->addSql('CREATE TABLE kflow_quote_invitation (id SERIAL PRIMARY KEY, procurement_id INT NOT NULL REFERENCES kflow_procurement(id) ON DELETE CASCADE, supplier_id INT NOT NULL REFERENCES kflow_procurement_supplier(id), token_hash CHAR(64) NOT NULL UNIQUE, token_encrypted TEXT NOT NULL, expires_at TIMESTAMP NOT NULL, sent_at TIMESTAMP DEFAULT NULL, submitted_at TIMESTAMP DEFAULT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(procurement_id, supplier_id))');
        $this->addSql('CREATE INDEX kflow_quote_invitation_procurement ON kflow_quote_invitation(procurement_id)');
        $this->addSql('ALTER TABLE kflow_procurement_file ADD supplier_id INT DEFAULT NULL REFERENCES kflow_procurement_supplier(id)');
        $this->addSql('CREATE TABLE kflow_supplier_review (id SERIAL PRIMARY KEY, connection_id INT NOT NULL REFERENCES erp_connection(id), supplier_id INT NOT NULL REFERENCES kflow_procurement_supplier(id), actor_id INT NOT NULL REFERENCES app_user(id), rating NUMERIC(2,1) NOT NULL, comment TEXT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->addSql('CREATE INDEX kflow_supplier_review_supplier ON kflow_supplier_review(connection_id, supplier_id)');
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kflow_supplier_review');
        $this->addSql('ALTER TABLE kflow_procurement_file DROP COLUMN supplier_id');
        $this->addSql('DROP TABLE kflow_quote_invitation');
        $this->addSql('ALTER TABLE kflow_procurement_supplier DROP COLUMN email');
    }
}
