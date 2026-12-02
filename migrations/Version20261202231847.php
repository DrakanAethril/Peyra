<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Le parcours « Premiers pas » masqué par l'enseignant (étape 7.8). */
final class Version20261202231847 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Compte : parcours « Premiers pas » masqué';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_account ADD first_steps_hidden_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_account DROP first_steps_hidden_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
