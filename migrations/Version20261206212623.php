<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206212623 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conventions collectives : l’entité globale CollectiveAgreement (en-tête, catégories, grille, types des clauses)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE collective_agreement (id INT AUTO_INCREMENT NOT NULL, idcc VARCHAR(4) NOT NULL, title VARCHAR(255) NOT NULL, short_title VARCHAR(160) NOT NULL, signed_on DATE DEFAULT NULL, legifrance VARCHAR(500) NOT NULL, consulted_on DATE NOT NULL, scope LONGTEXT NOT NULL, scope_source VARCHAR(500) DEFAULT NULL, scope_verified TINYINT NOT NULL, categories JSON NOT NULL, levels JSON NOT NULL, clauses JSON NOT NULL, synced_at DATETIME NOT NULL, UNIQUE INDEX uniq_collective_agreement_idcc (idcc), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE collective_agreement');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
