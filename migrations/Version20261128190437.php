<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128190437 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Revue 2.12a : effet revenu impayé (jour et écriture sur le règlement)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD dishonoured_on DATE DEFAULT NULL, ADD dishonour_entry_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840D999E2097 FOREIGN KEY (dishonour_entry_id) REFERENCES entry (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_6D28840D999E2097 ON payment (dishonour_entry_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment DROP FOREIGN KEY FK_6D28840D999E2097');
        $this->addSql('DROP INDEX IDX_6D28840D999E2097 ON payment');
        $this->addSql('ALTER TABLE payment DROP dishonoured_on, DROP dishonour_entry_id');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
