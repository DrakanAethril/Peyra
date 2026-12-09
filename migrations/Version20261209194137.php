<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209194137 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missions créées par le connecteur : corrigé joué en tâche de fond, « J’ai relu le corrigé » (étape 10.16b)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission ADD built_play VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE mission_answer_key ADD reviewed_at DATETIME DEFAULT NULL, ADD reviewed_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mission_answer_key ADD CONSTRAINT FK_3D8A484AFC6B21F1 FOREIGN KEY (reviewed_by_id) REFERENCES user_account (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_3D8A484AFC6B21F1 ON mission_answer_key (reviewed_by_id)');
        // The answer keys recorded before this step were recorded at the screen or by a construction already published
        // or about to be: read as reviewed, as the screen's recording is.
        $this->addSql('UPDATE mission_answer_key SET reviewed_at = recorded_at, reviewed_by_id = recorded_by_id WHERE recorded_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission DROP built_play');
        $this->addSql('ALTER TABLE mission_answer_key DROP FOREIGN KEY FK_3D8A484AFC6B21F1');
        $this->addSql('DROP INDEX IDX_3D8A484AFC6B21F1 ON mission_answer_key');
        $this->addSql('ALTER TABLE mission_answer_key DROP reviewed_at, DROP reviewed_by_id');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
