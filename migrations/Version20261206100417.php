<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Facture électronique : réglages du dossier, catégorie de l'opération, adresse de livraison et option pour les débits des documents de vente (étape 6.3a). */
final class Version20261206100417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Facture électronique : réglages du dossier et mentions nouvelles des documents de vente';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE einvoicing_settings (id INT AUTO_INCREMENT NOT NULL, company_size VARCHAR(8) NOT NULL, issuing_from DATE DEFAULT NULL, e_reporting_from DATE DEFAULT NULL, platform_name VARCHAR(60) NOT NULL, platform_number VARCHAR(4) NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_einvoicing_settings_dossier (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE einvoicing_settings ADD CONSTRAINT FK_1A3E13611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sales_document ADD operation_category VARCHAR(12) DEFAULT NULL, ADD delivery_address JSON DEFAULT NULL, ADD debits_option TINYINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE einvoicing_settings DROP FOREIGN KEY FK_1A3E13611C0C56');
        $this->addSql('DROP TABLE einvoicing_settings');
        $this->addSql('ALTER TABLE sales_document DROP operation_category, DROP delivery_address, DROP debits_option');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
