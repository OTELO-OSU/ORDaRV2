<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260421125040 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset ADD access_list JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated ADD access_list JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning ADD access_list JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset DROP access_list');
        $this->addSql('ALTER TABLE dataset_deactivated DROP access_list');
        $this->addSql('ALTER TABLE dataset_versioning DROP access_list');
    }
}
