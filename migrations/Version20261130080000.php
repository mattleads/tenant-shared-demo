<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'When a note was indexed by the batch handler (part 3)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE note ADD indexed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE note DROP indexed_at');
    }
}
