<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Facture électronique : la réception - le XML d'une pièce Factur-X, une facture reçue par pièce (étape 6.3f). */
final class Version20261206151837 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Facture électronique : le XML d’une pièce Factur-X et la facture reçue qu’elle porte';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document ADD einvoice_xml LONGTEXT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_einvoice_document ON einvoice (document_id)');
        $this->addSql('DROP INDEX IDX_F020B98CC33F7837 ON einvoice');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IDX_F020B98CC33F7837 ON einvoice (document_id)');
        $this->addSql('DROP INDEX uniq_einvoice_document ON einvoice');
        $this->addSql('ALTER TABLE document DROP einvoice_xml');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
