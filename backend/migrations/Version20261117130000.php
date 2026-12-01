<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add separate dataset contributor associations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE dataset_contributor (dataset_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (dataset_id, user_id))');
        $this->addSql('CREATE INDEX IDX_DATASET_CONTRIBUTOR_DATASET ON dataset_contributor (dataset_id)');
        $this->addSql('CREATE INDEX IDX_DATASET_CONTRIBUTOR_USER ON dataset_contributor (user_id)');
        $this->addSql('ALTER TABLE dataset_contributor ADD CONSTRAINT FK_DATASET_CONTRIBUTOR_DATASET FOREIGN KEY (dataset_id) REFERENCES dataset (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE dataset_contributor ADD CONSTRAINT FK_DATASET_CONTRIBUTOR_USER FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE dataset_contributor');
    }
}
