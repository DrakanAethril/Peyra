<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Step 3.1b: a VAT return keeps a fingerprint of the entries it was prepared from. */
final class Version20261128235047 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TVA : empreinte des écritures de la préparation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vat_return ADD books_basis VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vat_return DROP books_basis');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
