<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260420141703 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset ADD views JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset ADD downloads JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated ADD views JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated ADD downloads JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning ADD views JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning ADD downloads JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset DROP views');
        $this->addSql('ALTER TABLE dataset DROP downloads');
        $this->addSql('ALTER TABLE dataset_deactivated DROP views');
        $this->addSql('ALTER TABLE dataset_deactivated DROP downloads');
        $this->addSql('ALTER TABLE dataset_versioning DROP views');
        $this->addSql('ALTER TABLE dataset_versioning DROP downloads');
    }
}
