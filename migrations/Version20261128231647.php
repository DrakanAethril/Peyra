<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128231647 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'TVA (étape 3.1a) : réglages de TVA du dossier et déclarations par période';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE vat_return (id INT AUTO_INCREMENT NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, regime VARCHAR(20) NOT NULL, state VARCHAR(20) NOT NULL, declared JSON NOT NULL, prepared_on DATE DEFAULT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_vat_return_period (dossier_id, period_start), INDEX IDX_B81E90D6611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE vat_settings (id INT AUTO_INCREMENT NOT NULL, regime VARCHAR(20) NOT NULL, services_on_debits TINYINT NOT NULL, deduction_coefficient NUMERIC(5, 2) NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_vat_settings_dossier (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE vat_return ADD CONSTRAINT FK_B81E90D6611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE vat_settings ADD CONSTRAINT FK_F3D67F6A611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vat_return DROP FOREIGN KEY FK_B81E90D6611C0C56');
        $this->addSql('ALTER TABLE vat_settings DROP FOREIGN KEY FK_F3D67F6A611C0C56');
        $this->addSql('DROP TABLE vat_return');
        $this->addSql('DROP TABLE vat_settings');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
