<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260320145629 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset_versioning ALTER newer_version_id DROP DEFAULT');
        // Normalize empty/blank values to an empty JSON array, and wrap non-empty strings
        $this->addSql("UPDATE \"user\" SET research_field = '[]' WHERE research_field IS NULL OR trim(research_field) = ''");
        $this->addSql("UPDATE \"user\" SET research_field = json_build_array(research_field) WHERE research_field IS NOT NULL AND trim(research_field) <> ''");
        $this->addSql("UPDATE \"user\" SET director = '[]' WHERE director IS NULL OR trim(director) = ''");
        $this->addSql("UPDATE \"user\" SET director = json_build_array(director) WHERE director IS NOT NULL AND trim(director) <> ''");
        // Now safely change the column types to JSON
        $this->addSql('ALTER TABLE "user" ALTER research_field TYPE JSON USING research_field::json');
        $this->addSql('ALTER TABLE "user" ALTER director TYPE JSON USING director::json');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE dataset_versioning ALTER newer_version_id SET DEFAULT 0');
        // Collapse JSON arrays back to their first element (the original value)
        $this->addSql('UPDATE "user" SET research_field = research_field->>0 WHERE research_field IS NOT NULL');
        $this->addSql('UPDATE "user" SET director = director->>0 WHERE director IS NOT NULL');
        // Change the column types back to VARCHAR
        $this->addSql('ALTER TABLE "user" ALTER research_field TYPE VARCHAR(255) USING research_field');
        $this->addSql('ALTER TABLE "user" ALTER director TYPE VARCHAR(255) USING director');
    }
}
