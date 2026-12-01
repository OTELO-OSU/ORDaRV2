<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260218130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create doi_sequence table for DOI generation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE doi_sequence (
            id SERIAL PRIMARY KEY,
            last_value BIGINT NOT NULL DEFAULT 0
        )');
        $this->addSql('INSERT INTO doi_sequence (last_value) VALUES (0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE doi_sequence');
    }
}
