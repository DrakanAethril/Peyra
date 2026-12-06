<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot d'exports Sage en attente de confirmation (étape 8.6). */
final class Version20261206001837 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missions sur Sage : lot d’exports déposés pour la classe';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sage_deposit_batch (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, files JSON NOT NULL, assignment_id INT NOT NULL, created_by_id INT NOT NULL, UNIQUE INDEX uniq_sage_deposit_batch (assignment_id, created_by_id), INDEX IDX_901E256D19302F8 (assignment_id), INDEX IDX_901E256B03A8386 (created_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE sage_deposit_batch ADD CONSTRAINT FK_901E256D19302F8 FOREIGN KEY (assignment_id) REFERENCES mission_assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sage_deposit_batch ADD CONSTRAINT FK_901E256B03A8386 FOREIGN KEY (created_by_id) REFERENCES user_account (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sage_deposit_batch DROP FOREIGN KEY FK_901E256D19302F8');
        $this->addSql('ALTER TABLE sage_deposit_batch DROP FOREIGN KEY FK_901E256B03A8386');
        $this->addSql('DROP TABLE sage_deposit_batch');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
