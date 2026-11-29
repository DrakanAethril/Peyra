<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Distribution (7.7) : la clé du récapitulatif, qui rend « Distribuer » envoyé deux fois sans effet
 * la seconde fois.
 */
final class Version20261129093417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Distribution (7.7) : clé du récapitulatif, unique';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE distribution ADD launch_key VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_distribution_launch_key ON distribution (launch_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_distribution_launch_key ON distribution');
        $this->addSql('ALTER TABLE distribution DROP launch_key');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
