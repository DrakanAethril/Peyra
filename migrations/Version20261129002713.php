<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Step 3.2: the VAT returns filed on the simulated tax portal, their acknowledgement and télépaiement. */
final class Version20261129002713 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Portail fiscal simulé : dépôts de TVA';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE vat_filing (id INT AUTO_INCREMENT NOT NULL, number VARCHAR(20) NOT NULL, filed_on DATE NOT NULL, due_on DATE NOT NULL, declared JSON NOT NULL, amount_due INT NOT NULL, paid_on DATE DEFAULT NULL, vat_return_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_vat_filing_return (vat_return_id), UNIQUE INDEX uniq_vat_filing_number (dossier_id, number), INDEX IDX_FA93FDC7611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE vat_filing ADD CONSTRAINT FK_FA93FDC7640B3B73 FOREIGN KEY (vat_return_id) REFERENCES vat_return (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE vat_filing ADD CONSTRAINT FK_FA93FDC7611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vat_filing DROP FOREIGN KEY FK_FA93FDC7640B3B73');
        $this->addSql('ALTER TABLE vat_filing DROP FOREIGN KEY FK_FA93FDC7611C0C56');
        $this->addSql('DROP TABLE vat_filing');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
