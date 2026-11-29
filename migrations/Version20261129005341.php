<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Requêteur SQL (5.6) : les requêtes enregistrées d'un dossier avec leur rendu, et la requête de
 * référence de chaque tâche « requête » dans le corrigé d'une mission (colonne ajoutée en deux
 * temps : les corrigés existants reçoivent une liste vide).
 */
final class Version20261129005341 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Requêteur SQL (5.6) : requêtes enregistrées, requêtes du corrigé';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sql_query (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(120) NOT NULL, text LONGTEXT NOT NULL, result JSON NOT NULL, task_key VARCHAR(12) DEFAULT NULL, saved_on DATE NOT NULL, dossier_id INT NOT NULL, INDEX IDX_1C8CA4F5611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE sql_query ADD CONSTRAINT FK_1C8CA4F5611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mission_answer_key ADD queries JSON DEFAULT NULL');
        $this->addSql("UPDATE mission_answer_key SET queries = '[]'");
        $this->addSql('ALTER TABLE mission_answer_key MODIFY queries JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sql_query DROP FOREIGN KEY FK_1C8CA4F5611C0C56');
        $this->addSql('DROP TABLE sql_query');
        $this->addSql('ALTER TABLE mission_answer_key DROP queries');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
