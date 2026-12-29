<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261202090000 extends AbstractMigration
{
 public function getDescription():string{return 'Fotos locais de produtos e serviços, isoladas por empresa e ERP.';}
 public function up(Schema $schema):void{$this->addSql("CREATE TABLE kflow_item_photo (scope VARCHAR(64) NOT NULL, kind VARCHAR(10) NOT NULL CHECK(kind IN ('product','service')), code VARCHAR(80) NOT NULL, mime VARCHAR(30) NOT NULL, image_base64 TEXT NOT NULL, thumbnail_base64 TEXT NOT NULL, revision VARCHAR(64) NOT NULL, actor_id INT NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(scope,kind,code))");}
 public function down(Schema $schema):void{$this->throwIrreversibleMigrationException('As fotos devem ser preservadas.');}
}
