<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260409112513 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset ADD reviewed BOOLEAN NOT NULL DEFAULT false');
        $this->addSql('ALTER TABLE dataset_deactivated ADD reviewed BOOLEAN NOT NULL DEFAULT false');
        $this->addSql('ALTER TABLE dataset_versioning ADD reviewed BOOLEAN NOT NULL DEFAULT false');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset DROP reviewed');
        $this->addSql('ALTER TABLE dataset_deactivated DROP reviewed');
        $this->addSql('ALTER TABLE dataset_versioning DROP reviewed');
    }
}
