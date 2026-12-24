<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224150137 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les tickets Z d’une caisse, jour par jour, pour l’e-reporting (étape 9D.B)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE till_report (id INT AUTO_INCREMENT NOT NULL, number VARCHAR(40) NOT NULL, day DATE NOT NULL, sales JSON NOT NULL, collected_for_others BIGINT NOT NULL, entry_id INT DEFAULT NULL, dossier_id INT NOT NULL, INDEX idx_till_report_day (dossier_id, day), UNIQUE INDEX uniq_till_report_number (dossier_id, number), INDEX IDX_95ED371ABA364942 (entry_id), INDEX IDX_95ED371A611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE till_report ADD CONSTRAINT FK_95ED371ABA364942 FOREIGN KEY (entry_id) REFERENCES entry (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE till_report ADD CONSTRAINT FK_95ED371A611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE till_report');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
