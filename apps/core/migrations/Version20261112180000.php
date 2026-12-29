<?php

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261112180000 extends AbstractMigration
{
    // Client data provisioning does not apply to United.
    public function up(Schema $schema): void {}
    public function down(Schema $schema): void {}
}
