<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260410093619 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset ADD reviewed_by VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated ADD reviewed_by VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning ADD reviewed_by VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset DROP reviewed_by');
        $this->addSql('ALTER TABLE dataset_deactivated DROP reviewed_by');
        $this->addSql('ALTER TABLE dataset_versioning DROP reviewed_by');
    }
}
