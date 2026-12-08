<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208175845 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tâches de livraison : une ligne par tâche lancée une fois au premier démarrage après un déploiement (étape 9A.P)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE release_task (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, started_at DATETIME NOT NULL, done_at DATETIME DEFAULT NULL, report LONGTEXT DEFAULT NULL, UNIQUE INDEX uniq_release_task_name (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE release_task');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
