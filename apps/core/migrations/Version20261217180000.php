<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217180000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE kflow_governance_grant (
            user_id INT REFERENCES app_user(id) ON DELETE CASCADE,
            organization_id INT REFERENCES branch_organization(id) ON DELETE CASCADE,
            PRIMARY KEY(user_id,organization_id))');
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kflow_governance_grant');
    }
}
