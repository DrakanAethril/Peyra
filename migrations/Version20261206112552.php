<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Facture électronique : la plateforme agréée simulée, les factures déposées et leurs statuts (étape 6.3d). */
final class Version20261206112552 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Plateforme agréée simulée : factures électroniques et statuts du cycle de vie';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE einvoice (id INT AUTO_INCREMENT NOT NULL, direction VARCHAR(8) NOT NULL, number VARCHAR(35) NOT NULL, issue_date DATE NOT NULL, issue_year SMALLINT NOT NULL, seller_siren VARCHAR(9) NOT NULL, buyer_siren VARCHAR(9) DEFAULT NULL, xml LONGTEXT NOT NULL, pdf_key VARCHAR(255) NOT NULL, flow_number VARCHAR(16) NOT NULL, deposited_on DATE NOT NULL, sales_document_id INT DEFAULT NULL, document_id INT DEFAULT NULL, deposited_by_id INT DEFAULT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_einvoice_invoice (dossier_id, seller_siren, number, issue_year), UNIQUE INDEX uniq_einvoice_flow (dossier_id, flow_number), UNIQUE INDEX uniq_einvoice_sales_document (sales_document_id), INDEX IDX_F020B98CC33F7837 (document_id), INDEX IDX_F020B98C664F6F5D (deposited_by_id), INDEX IDX_F020B98C611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE einvoice_status (id INT AUTO_INCREMENT NOT NULL, code SMALLINT NOT NULL, posted_on DATE NOT NULL, emitter VARCHAR(8) NOT NULL, reason_code VARCHAR(20) DEFAULT NULL, reason_text LONGTEXT DEFAULT NULL, collected JSON DEFAULT NULL, transmitted TINYINT NOT NULL, einvoice_id INT NOT NULL, dossier_id INT NOT NULL, INDEX IDX_B7E779078007121D (einvoice_id), INDEX IDX_B7E77907611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE einvoice ADD CONSTRAINT FK_F020B98C873469F3 FOREIGN KEY (sales_document_id) REFERENCES sales_document (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE einvoice ADD CONSTRAINT FK_F020B98CC33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE einvoice ADD CONSTRAINT FK_F020B98C664F6F5D FOREIGN KEY (deposited_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE einvoice ADD CONSTRAINT FK_F020B98C611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE einvoice_status ADD CONSTRAINT FK_B7E779078007121D FOREIGN KEY (einvoice_id) REFERENCES einvoice (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE einvoice_status ADD CONSTRAINT FK_B7E77907611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE einvoice DROP FOREIGN KEY FK_F020B98C873469F3');
        $this->addSql('ALTER TABLE einvoice DROP FOREIGN KEY FK_F020B98CC33F7837');
        $this->addSql('ALTER TABLE einvoice DROP FOREIGN KEY FK_F020B98C664F6F5D');
        $this->addSql('ALTER TABLE einvoice DROP FOREIGN KEY FK_F020B98C611C0C56');
        $this->addSql('ALTER TABLE einvoice_status DROP FOREIGN KEY FK_B7E779078007121D');
        $this->addSql('ALTER TABLE einvoice_status DROP FOREIGN KEY FK_B7E77907611C0C56');
        $this->addSql('DROP TABLE einvoice');
        $this->addSql('DROP TABLE einvoice_status');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
