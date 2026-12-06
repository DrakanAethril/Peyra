<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Mode épreuve : la session d'épreuve, ses candidats, son journal ; le temps majoré de l'étudiant (étape 6.1a). */
final class Version20261206040241 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mode épreuve : sessions, candidats, suspensions, prolongations, journal ; temps majoré';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE exam_candidate (id INT AUTO_INCREMENT NOT NULL, extra_time_percent INT NOT NULL, started_at DATETIME DEFAULT NULL, submitted_at DATETIME DEFAULT NULL, first_seen_at DATETIME DEFAULT NULL, last_seen_at DATETIME DEFAULT NULL, settled_at DATETIME DEFAULT NULL, absent_at DATETIME DEFAULT NULL, session_id INT NOT NULL, student_id INT NOT NULL, copy_id INT NOT NULL, UNIQUE INDEX uniq_exam_candidate (session_id, student_id), INDEX IDX_77218B1D613FECDF (session_id), INDEX IDX_77218B1DCB944F1A (student_id), INDEX IDX_77218B1DA8752772 (copy_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE exam_event (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(32) NOT NULL, occurred_at DATETIME NOT NULL, actor_name VARCHAR(190) NOT NULL, sentence VARCHAR(255) NOT NULL, details JSON NOT NULL, session_id INT NOT NULL, candidate_id INT DEFAULT NULL, actor_id INT DEFAULT NULL, INDEX idx_exam_event_session_time (session_id, occurred_at), INDEX IDX_694B0C17613FECDF (session_id), INDEX IDX_694B0C1791BD8781 (candidate_id), INDEX IDX_694B0C1710DAF24A (actor_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE exam_extension (id INT AUTO_INCREMENT NOT NULL, minutes INT NOT NULL, reason VARCHAR(255) NOT NULL, granted_at DATETIME NOT NULL, candidate_id INT NOT NULL, author_id INT NOT NULL, INDEX IDX_2024382E91BD8781 (candidate_id), INDEX IDX_2024382EF675F31B (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE exam_session (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, title VARCHAR(120) NOT NULL, duration_minutes INT NOT NULL, scheduled_at DATETIME NOT NULL, assistance_level VARCHAR(16) NOT NULL, behaviour VARCHAR(16) NOT NULL, allowed_documents VARCHAR(500) NOT NULL, productions JSON NOT NULL, prepare_key VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, school_class_id INT NOT NULL, author_id INT NOT NULL, mission_id INT NOT NULL, distribution_id INT NOT NULL, assignment_id INT NOT NULL, UNIQUE INDEX uniq_exam_session_distribution (distribution_id), UNIQUE INDEX uniq_exam_session_assignment (assignment_id), UNIQUE INDEX uniq_exam_session_prepare_key (prepare_key), INDEX IDX_DDE28CBC14463F54 (school_class_id), INDEX IDX_DDE28CBCF675F31B (author_id), INDEX IDX_DDE28CBCBE6CAE90 (mission_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE exam_suspension (id INT AUTO_INCREMENT NOT NULL, started_at DATETIME NOT NULL, ended_at DATETIME DEFAULT NULL, reason VARCHAR(255) NOT NULL, session_id INT NOT NULL, author_id INT NOT NULL, INDEX IDX_90A77F55613FECDF (session_id), INDEX IDX_90A77F55F675F31B (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE exam_candidate ADD CONSTRAINT FK_77218B1D613FECDF FOREIGN KEY (session_id) REFERENCES exam_session (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_candidate ADD CONSTRAINT FK_77218B1DCB944F1A FOREIGN KEY (student_id) REFERENCES user_account (id)');
        $this->addSql('ALTER TABLE exam_candidate ADD CONSTRAINT FK_77218B1DA8752772 FOREIGN KEY (copy_id) REFERENCES distribution_copy (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_event ADD CONSTRAINT FK_694B0C17613FECDF FOREIGN KEY (session_id) REFERENCES exam_session (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_event ADD CONSTRAINT FK_694B0C1791BD8781 FOREIGN KEY (candidate_id) REFERENCES exam_candidate (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_event ADD CONSTRAINT FK_694B0C1710DAF24A FOREIGN KEY (actor_id) REFERENCES user_account (id)');
        $this->addSql('ALTER TABLE exam_extension ADD CONSTRAINT FK_2024382E91BD8781 FOREIGN KEY (candidate_id) REFERENCES exam_candidate (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_extension ADD CONSTRAINT FK_2024382EF675F31B FOREIGN KEY (author_id) REFERENCES user_account (id)');
        $this->addSql('ALTER TABLE exam_session ADD CONSTRAINT FK_DDE28CBC14463F54 FOREIGN KEY (school_class_id) REFERENCES school_class (id)');
        $this->addSql('ALTER TABLE exam_session ADD CONSTRAINT FK_DDE28CBCF675F31B FOREIGN KEY (author_id) REFERENCES user_account (id)');
        $this->addSql('ALTER TABLE exam_session ADD CONSTRAINT FK_DDE28CBCBE6CAE90 FOREIGN KEY (mission_id) REFERENCES mission (id)');
        $this->addSql('ALTER TABLE exam_session ADD CONSTRAINT FK_DDE28CBC6EB6DDB5 FOREIGN KEY (distribution_id) REFERENCES distribution (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_session ADD CONSTRAINT FK_DDE28CBCD19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_suspension ADD CONSTRAINT FK_90A77F55613FECDF FOREIGN KEY (session_id) REFERENCES exam_session (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_suspension ADD CONSTRAINT FK_90A77F55F675F31B FOREIGN KEY (author_id) REFERENCES user_account (id)');
        $this->addSql('ALTER TABLE user_account ADD extra_time_percent INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exam_candidate DROP FOREIGN KEY FK_77218B1D613FECDF');
        $this->addSql('ALTER TABLE exam_candidate DROP FOREIGN KEY FK_77218B1DCB944F1A');
        $this->addSql('ALTER TABLE exam_candidate DROP FOREIGN KEY FK_77218B1DA8752772');
        $this->addSql('ALTER TABLE exam_event DROP FOREIGN KEY FK_694B0C17613FECDF');
        $this->addSql('ALTER TABLE exam_event DROP FOREIGN KEY FK_694B0C1791BD8781');
        $this->addSql('ALTER TABLE exam_event DROP FOREIGN KEY FK_694B0C1710DAF24A');
        $this->addSql('ALTER TABLE exam_extension DROP FOREIGN KEY FK_2024382E91BD8781');
        $this->addSql('ALTER TABLE exam_extension DROP FOREIGN KEY FK_2024382EF675F31B');
        $this->addSql('ALTER TABLE exam_session DROP FOREIGN KEY FK_DDE28CBC14463F54');
        $this->addSql('ALTER TABLE exam_session DROP FOREIGN KEY FK_DDE28CBCF675F31B');
        $this->addSql('ALTER TABLE exam_session DROP FOREIGN KEY FK_DDE28CBCBE6CAE90');
        $this->addSql('ALTER TABLE exam_session DROP FOREIGN KEY FK_DDE28CBC6EB6DDB5');
        $this->addSql('ALTER TABLE exam_session DROP FOREIGN KEY FK_DDE28CBCD19302F8');
        $this->addSql('ALTER TABLE exam_suspension DROP FOREIGN KEY FK_90A77F55613FECDF');
        $this->addSql('ALTER TABLE exam_suspension DROP FOREIGN KEY FK_90A77F55F675F31B');
        $this->addSql('DROP TABLE exam_candidate');
        $this->addSql('DROP TABLE exam_event');
        $this->addSql('DROP TABLE exam_extension');
        $this->addSql('DROP TABLE exam_session');
        $this->addSql('DROP TABLE exam_suspension');
        $this->addSql('ALTER TABLE user_account DROP extra_time_percent');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
