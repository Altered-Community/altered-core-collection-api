<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Include is_foil in uq_user_card unique index so users can own both foil and non-foil copies of the same card';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX uq_user_card');
        $this->addSql('CREATE UNIQUE INDEX uq_user_card ON collection_card (user_id, card_reference, is_foil)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uq_user_card');
        $this->addSql('CREATE UNIQUE INDEX uq_user_card ON collection_card (user_id, card_reference)');
    }
}
