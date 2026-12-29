<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Usuários atribuídos a cada aprovador da plataforma.'; }
    public function up(Schema $schema): void { $this->addSql("ALTER TABLE app_user ADD approval_user_ids JSON NOT NULL DEFAULT '[]'"); }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preservar vínculos de aprovação.'); }
}
