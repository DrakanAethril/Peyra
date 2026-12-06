<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206163417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E-reporting : les transmissions des transactions et leurs préparations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ereporting_filing (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, number VARCHAR(16) NOT NULL, content JSON NOT NULL, filed_on DATE NOT NULL, due_on DATE NOT NULL, status SMALLINT NOT NULL, faults JSON NOT NULL, filed_by_id INT DEFAULT NULL, dossier_id INT NOT NULL, INDEX idx_ereporting_filing_period (dossier_id, kind, period_start), UNIQUE INDEX uniq_ereporting_filing_number (dossier_id, number), INDEX IDX_C08C13D432AC1B8F (filed_by_id), INDEX IDX_C08C13D4611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE ereporting_preparation (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, period_start DATE NOT NULL, categories JSON NOT NULL, saved_on DATE NOT NULL, saved_by_id INT DEFAULT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_ereporting_preparation_period (dossier_id, kind, period_start), INDEX IDX_67414AFCC734FB1D (saved_by_id), INDEX IDX_67414AFC611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE ereporting_filing ADD CONSTRAINT FK_C08C13D432AC1B8F FOREIGN KEY (filed_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE ereporting_filing ADD CONSTRAINT FK_C08C13D4611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE ereporting_preparation ADD CONSTRAINT FK_67414AFCC734FB1D FOREIGN KEY (saved_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE ereporting_preparation ADD CONSTRAINT FK_67414AFC611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ereporting_filing DROP FOREIGN KEY FK_C08C13D432AC1B8F');
        $this->addSql('ALTER TABLE ereporting_filing DROP FOREIGN KEY FK_C08C13D4611C0C56');
        $this->addSql('ALTER TABLE ereporting_preparation DROP FOREIGN KEY FK_67414AFCC734FB1D');
        $this->addSql('ALTER TABLE ereporting_preparation DROP FOREIGN KEY FK_67414AFC611C0C56');
        $this->addSql('DROP TABLE ereporting_filing');
        $this->addSql('DROP TABLE ereporting_preparation');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
