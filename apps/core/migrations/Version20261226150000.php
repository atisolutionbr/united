<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226150000 extends AbstractMigration
{
    public function getDescription(): string { return 'Preserva chaves de serviços do recebimento eletrônico.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE kflow_inbound ALTER COLUMN access_key TYPE VARCHAR(80)');
    }
    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT COUNT(*) FROM kflow_inbound WHERE length(access_key)>44'),'Há chaves de serviço. O retorno perderia dados.');
        $this->addSql('ALTER TABLE kflow_inbound ALTER COLUMN access_key TYPE CHAR(44)');
    }
}
