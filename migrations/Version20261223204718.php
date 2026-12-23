<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223204718 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Dépôts sur le portail social simulé, et leur place dans un corrigé (étape 13.1)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE social_filing (id INT AUTO_INCREMENT NOT NULL, nature VARCHAR(16) NOT NULL, period_start DATE NOT NULL, employee_number VARCHAR(10) DEFAULT NULL, type VARCHAR(16) NOT NULL, sequence INT NOT NULL, replaces_number VARCHAR(16) DEFAULT NULL, number VARCHAR(16) NOT NULL, content JSON NOT NULL, filed_on DATE NOT NULL, due_on DATE NOT NULL, status VARCHAR(16) NOT NULL, faults JSON NOT NULL, filed_by_id INT DEFAULT NULL, dossier_id INT NOT NULL, INDEX idx_social_filing_period (dossier_id, nature, period_start), UNIQUE INDEX uniq_social_filing_number (dossier_id, number), INDEX IDX_FB5830C232AC1B8F (filed_by_id), INDEX IDX_FB5830C2611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE social_filing ADD CONSTRAINT FK_FB5830C232AC1B8F FOREIGN KEY (filed_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE social_filing ADD CONSTRAINT FK_FB5830C2611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_answer_key ADD social_filing_baseline JSON DEFAULT NULL, ADD social_filings JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE social_filing');
        $this->addSql('ALTER TABLE mission_answer_key DROP social_filing_baseline, DROP social_filings');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
