<?php
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261125150000 extends AbstractMigration
{
 public function getDescription(): string { return 'Consulta de movimentos e administradores por empresa, com autoria preservada.'; }
 public function up(Schema $schema): void {
  $this->addSql('CREATE TABLE kflow_company_admin (id SERIAL PRIMARY KEY,user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,organization_id INT REFERENCES branch_organization(id) ON DELETE CASCADE,company_id INT REFERENCES company(id) ON DELETE CASCADE,granted_by INT NOT NULL,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,CHECK ((organization_id IS NULL) <> (company_id IS NULL)))');
  $this->addSql('CREATE UNIQUE INDEX company_admin_organization ON kflow_company_admin(user_id,organization_id) WHERE organization_id IS NOT NULL');
  $this->addSql('CREATE UNIQUE INDEX company_admin_company ON kflow_company_admin(user_id,company_id) WHERE company_id IS NOT NULL');
  foreach (['kflow_document','kflow_erp_write','kflow_process_audit'] as $table) {
   $this->addSql("ALTER TABLE $table ADD actor_name VARCHAR(191)");
   $this->addSql("UPDATE $table t SET actor_name=u.username FROM app_user u WHERE u.id=t.actor_id");
   $this->addSql("CREATE INDEX {$table}_actor_history ON $table(actor_id,created_at DESC)");
  }
  $this->addSql(<<<'SQL'
CREATE FUNCTION kflow_capture_actor() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
 NEW.actor_name := COALESCE(NEW.actor_name,(SELECT username FROM app_user WHERE id=NEW.actor_id)); RETURN NEW;
END $$
SQL);
  foreach (['kflow_document','kflow_erp_write','kflow_process_audit'] as $table) $this->addSql("CREATE TRIGGER capture_actor BEFORE INSERT ON $table FOR EACH ROW EXECUTE FUNCTION kflow_capture_actor()");
 }
 public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve a autoria e os direitos de consulta.'); }
}
