<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261211130000 extends AbstractMigration
{
    public function getDescription(): string { return 'Delegação explícita de administração de usuários, sem acesso global implícito.'; }
    public function up(Schema $schema): void { $this->addSql("ALTER TABLE app_user ADD managed_user_ids JSON NOT NULL DEFAULT '[]'"); }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preservar delegações de administração.'); }
}
