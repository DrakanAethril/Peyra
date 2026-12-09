<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208234647 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Constructions « Avec Claude » : la construction, ses morceaux reçus, l’état porté par son modèle (étape 10.6)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE dossier_build (id INT AUTO_INCREMENT NOT NULL, format_version INT NOT NULL, state VARCHAR(16) NOT NULL, last_report JSON DEFAULT NULL, last_check JSON DEFAULT NULL, created_at DATETIME NOT NULL, author_id INT NOT NULL, template_id INT NOT NULL, INDEX idx_dossier_build_state (state), INDEX IDX_7420E89CF675F31B (author_id), INDEX IDX_7420E89C5DA0FB8 (template_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE dossier_build_chunk (id INT AUTO_INCREMENT NOT NULL, chunk_rank INT NOT NULL, kind VARCHAR(16) NOT NULL, period_from DATE DEFAULT NULL, period_to DATE DEFAULT NULL, document MEDIUMTEXT NOT NULL, sha256 VARCHAR(64) NOT NULL, preview JSON NOT NULL, received_at DATETIME NOT NULL, connection_id INT DEFAULT NULL, state VARCHAR(16) NOT NULL, install_started_at DATETIME DEFAULT NULL, installed_at DATETIME DEFAULT NULL, failed_at DATETIME DEFAULT NULL, failure VARCHAR(500) DEFAULT NULL, build_id INT NOT NULL, step_point_id INT DEFAULT NULL, UNIQUE INDEX uniq_dossier_build_chunk_rank (build_id, chunk_rank), INDEX IDX_9EF4A82617C13F8B (build_id), INDEX IDX_9EF4A826F02DCCCD (step_point_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE dossier_build ADD CONSTRAINT FK_7420E89CF675F31B FOREIGN KEY (author_id) REFERENCES user_account (id)');
        $this->addSql('ALTER TABLE dossier_build ADD CONSTRAINT FK_7420E89C5DA0FB8 FOREIGN KEY (template_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE dossier_build_chunk ADD CONSTRAINT FK_9EF4A82617C13F8B FOREIGN KEY (build_id) REFERENCES dossier_build (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE dossier_build_chunk ADD CONSTRAINT FK_9EF4A826F02DCCCD FOREIGN KEY (step_point_id) REFERENCES restore_point (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE dossier ADD build_state VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dossier_build DROP FOREIGN KEY FK_7420E89CF675F31B');
        $this->addSql('ALTER TABLE dossier_build DROP FOREIGN KEY FK_7420E89C5DA0FB8');
        $this->addSql('ALTER TABLE dossier_build_chunk DROP FOREIGN KEY FK_9EF4A82617C13F8B');
        $this->addSql('ALTER TABLE dossier_build_chunk DROP FOREIGN KEY FK_9EF4A826F02DCCCD');
        $this->addSql('DROP TABLE dossier_build');
        $this->addSql('DROP TABLE dossier_build_chunk');
        $this->addSql('ALTER TABLE dossier DROP build_state');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
