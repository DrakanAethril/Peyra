<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Facture électronique : le cycle de vie d'une facture émise - réponses programmées des clients, statuts du fournisseur, avoir d'annulation (étape 6.3e). */
final class Version20261206132417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Facture électronique : réponses programmées des clients, statuts du fournisseur et avoir d’annulation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE einvoice_response_delivery (id INT AUTO_INCREMENT NOT NULL, response_key VARCHAR(12) NOT NULL, due_on DATE NOT NULL, handled_on DATE NOT NULL, skipped_because LONGTEXT DEFAULT NULL, einvoice_id INT NOT NULL, status_id INT DEFAULT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_einvoice_response_delivery (einvoice_id, response_key), INDEX IDX_438C96DE8007121D (einvoice_id), INDEX IDX_438C96DE6BF700BD (status_id), INDEX IDX_438C96DE611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE einvoice_response_delivery ADD CONSTRAINT FK_438C96DE8007121D FOREIGN KEY (einvoice_id) REFERENCES einvoice (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE einvoice_response_delivery ADD CONSTRAINT FK_438C96DE6BF700BD FOREIGN KEY (status_id) REFERENCES einvoice_status (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE einvoice_response_delivery ADD CONSTRAINT FK_438C96DE611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        // A required column in two steps: the flows already deposited take their dossier's day as their real time.
        $this->addSql('ALTER TABLE einvoice ADD deposited_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE einvoice SET deposited_at = deposited_on');
        $this->addSql('ALTER TABLE einvoice MODIFY deposited_at DATETIME NOT NULL');
        $this->addSql('ALTER TABLE einvoice_status ADD paid_on DATE DEFAULT NULL, ADD posted_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE einvoice_status ADD CONSTRAINT FK_B7E779075A6D2235 FOREIGN KEY (posted_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_B7E779075A6D2235 ON einvoice_status (posted_by_id)');
        $this->addSql('ALTER TABLE mission ADD customer_responses JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE sales_document ADD internal_cancellation TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE einvoice_response_delivery DROP FOREIGN KEY FK_438C96DE8007121D');
        $this->addSql('ALTER TABLE einvoice_response_delivery DROP FOREIGN KEY FK_438C96DE6BF700BD');
        $this->addSql('ALTER TABLE einvoice_response_delivery DROP FOREIGN KEY FK_438C96DE611C0C56');
        $this->addSql('DROP TABLE einvoice_response_delivery');
        $this->addSql('ALTER TABLE einvoice DROP deposited_at');
        $this->addSql('ALTER TABLE einvoice_status DROP FOREIGN KEY FK_B7E779075A6D2235');
        $this->addSql('DROP INDEX IDX_B7E779075A6D2235 ON einvoice_status');
        $this->addSql('ALTER TABLE einvoice_status DROP paid_on, DROP posted_by_id');
        $this->addSql('ALTER TABLE mission DROP customer_responses');
        $this->addSql('ALTER TABLE sales_document DROP internal_cancellation');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
