<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260826090559 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset ADD view_stat_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset ALTER reviewed DROP DEFAULT');
        $this->addSql('ALTER TABLE dataset ADD CONSTRAINT FK_B7A041D0200D3AF1 FOREIGN KEY (view_stat_id) REFERENCES dataset_view_stat (id) NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B7A041D0200D3AF1 ON dataset (view_stat_id)');
        $this->addSql('ALTER TABLE dataset_deactivated ADD view_stat_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated DROP views');
        $this->addSql('ALTER TABLE dataset_deactivated DROP downloads');
        $this->addSql('ALTER TABLE dataset_deactivated ADD CONSTRAINT FK_FADB9AE9200D3AF1 FOREIGN KEY (view_stat_id) REFERENCES dataset_view_stat (id) NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FADB9AE9200D3AF1 ON dataset_deactivated (view_stat_id)');
        $this->addSql('ALTER TABLE dataset_token_access ALTER name DROP DEFAULT');
        $this->addSql('ALTER TABLE dataset_versioning ADD view_stat_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning DROP views');
        $this->addSql('ALTER TABLE dataset_versioning DROP downloads');
        $this->addSql('ALTER TABLE dataset_versioning ALTER reviewed DROP DEFAULT');
        $this->addSql('ALTER TABLE dataset_versioning ADD CONSTRAINT FK_98E95055200D3AF1 FOREIGN KEY (view_stat_id) REFERENCES dataset_view_stat (id) NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_98E95055200D3AF1 ON dataset_versioning (view_stat_id)');
        $this->addSql('ALTER TABLE dataset_view_stat RENAME COLUMN token_list TO download_count');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset DROP CONSTRAINT FK_B7A041D0200D3AF1');
        $this->addSql('DROP INDEX UNIQ_B7A041D0200D3AF1');
        $this->addSql('ALTER TABLE dataset DROP view_stat_id');
        $this->addSql('ALTER TABLE dataset ALTER reviewed SET DEFAULT false');
        $this->addSql('ALTER TABLE dataset_deactivated DROP CONSTRAINT FK_FADB9AE9200D3AF1');
        $this->addSql('DROP INDEX UNIQ_FADB9AE9200D3AF1');
        $this->addSql('ALTER TABLE dataset_deactivated ADD views JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated ADD downloads JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_deactivated DROP view_stat_id');
        $this->addSql('ALTER TABLE dataset_deactivated ALTER reviewed SET DEFAULT false');
        $this->addSql('ALTER TABLE dataset_deactivated ALTER reviewed_at DROP NOT NULL');
        $this->addSql('ALTER TABLE dataset_token_access ALTER name SET DEFAULT \'\'');
        $this->addSql('ALTER TABLE dataset_versioning DROP CONSTRAINT FK_98E95055200D3AF1');
        $this->addSql('DROP INDEX UNIQ_98E95055200D3AF1');
        $this->addSql('ALTER TABLE dataset_versioning ADD views JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning ADD downloads JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE dataset_versioning DROP view_stat_id');
        $this->addSql('ALTER TABLE dataset_versioning ALTER reviewed SET DEFAULT false');
        $this->addSql('ALTER TABLE dataset_versioning ALTER reviewed_at DROP NOT NULL');
        $this->addSql('ALTER TABLE dataset_view_stat RENAME COLUMN download_count TO token_list');
        $this->addSql('ALTER TABLE "user" ALTER institution DROP NOT NULL');
    }
}
