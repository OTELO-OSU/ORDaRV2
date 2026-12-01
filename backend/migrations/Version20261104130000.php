<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261104130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop user.director: restricted-admin scope is now derived from research_field';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP director');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD director VARCHAR(255) NOT NULL DEFAULT \'[]\'');
        $this->addSql('ALTER TABLE "user" ALTER director DROP DEFAULT');
    }
}
