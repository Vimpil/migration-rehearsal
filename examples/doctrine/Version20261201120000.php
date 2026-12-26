<?php

declare(strict_types=1);

namespace Examples\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE members DROP phone, ADD verified TINYINT(1) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE members ADD phone VARCHAR(40) DEFAULT NULL, DROP verified');
    }
}
