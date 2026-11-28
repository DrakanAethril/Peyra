<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Coûts complets (5.2a) : les études de coûts d'un dossier (centres, hypothèses, réponses). */
final class Version20261128185517 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Coûts complets (5.2a) : études de coûts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cost_study (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(80) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, direct_accounts VARCHAR(255) NOT NULL, labour_rate BIGINT NOT NULL, centres JSON NOT NULL, products JSON NOT NULL, answers JSON NOT NULL, comment LONGTEXT NOT NULL, axis_id INT NOT NULL, dossier_id INT NOT NULL, INDEX IDX_BDFD214D237411EF (axis_id), INDEX IDX_BDFD214D611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE cost_study ADD CONSTRAINT FK_BDFD214D237411EF FOREIGN KEY (axis_id) REFERENCES analytic_axis (id)');
        $this->addSql('ALTER TABLE cost_study ADD CONSTRAINT FK_BDFD214D611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cost_study DROP FOREIGN KEY FK_BDFD214D237411EF');
        $this->addSql('ALTER TABLE cost_study DROP FOREIGN KEY FK_BDFD214D611C0C56');
        $this->addSql('DROP TABLE cost_study');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
