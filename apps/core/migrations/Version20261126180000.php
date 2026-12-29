<?php
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261126180000 extends AbstractMigration
{
    public function getDescription():string{return 'Necessidades de produtos com documentos vinculados e origem auditável.';}
    public function up(Schema $schema):void{
        $this->addSql('CREATE TABLE kflow_product_need (id SERIAL PRIMARY KEY,connection_id INT NOT NULL REFERENCES erp_connection(id),actor_id INT NOT NULL REFERENCES app_user(id),actor_name VARCHAR(191) NOT NULL,payload JSONB NOT NULL,request_key VARCHAR(48) NOT NULL UNIQUE,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->addSql('CREATE TABLE kflow_product_need_document (need_id INT NOT NULL REFERENCES kflow_product_need(id),document_id INT NOT NULL UNIQUE REFERENCES kflow_document(id),kind VARCHAR(40) NOT NULL,PRIMARY KEY(need_id,kind))');
        $this->addSql('CREATE INDEX kflow_product_need_history ON kflow_product_need(connection_id,created_at DESC)');
    }
    public function down(Schema $schema):void{$this->throwIrreversibleMigrationException('Preserve as necessidades e os documentos vinculados.');}
}
