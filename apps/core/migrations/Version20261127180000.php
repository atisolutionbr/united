<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261127180000 extends AbstractMigration
{
    public function getDescription():string{return 'Disponibiliza Serviços aos usuários que já possuem acesso ao cadastro de Produtos.';}
    public function up(Schema $schema):void
    {
        $this->addSql("UPDATE company_membership SET menu_permissions=(menu_permissions::jsonb || '[\"services\"]'::jsonb)::json WHERE menu_permissions::jsonb @> '[\"products\"]'::jsonb AND NOT menu_permissions::jsonb @> '[\"services\"]'::jsonb");
    }
    public function down(Schema $schema):void{$this->throwIrreversibleMigrationException('Preserva permissões alteradas pelos administradores após a publicação.');}
}
