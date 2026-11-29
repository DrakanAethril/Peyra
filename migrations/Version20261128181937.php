<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Comptabilité analytique (5.1) : axes, sections, clés, réglages par compte, ventilations des lignes, opérations analytiques. */
final class Version20261128181937 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comptabilité analytique (5.1) : axes, sections, clés, ventilations, opérations analytiques';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE analytic_account_setting (id INT AUTO_INCREMENT NOT NULL, spec VARCHAR(255) NOT NULL, non_incorporable TINYINT NOT NULL, account_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_analytic_account_setting_account (account_id), INDEX IDX_4F39F95A611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE analytic_allocation (id INT AUTO_INCREMENT NOT NULL, rate NUMERIC(7, 4) NOT NULL, amount BIGINT NOT NULL, line_id INT NOT NULL, section_id INT NOT NULL, dossier_id INT NOT NULL, INDEX idx_analytic_allocation_section (section_id), INDEX IDX_F36F36BD4D7B7542 (line_id), INDEX IDX_F36F36BD611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE analytic_axis (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(20) NOT NULL, label VARCHAR(80) NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_analytic_axis_dossier_code (dossier_id, code), INDEX IDX_BDAFC893611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE analytic_key (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(20) NOT NULL, label VARCHAR(80) NOT NULL, spec VARCHAR(255) NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_analytic_key_dossier_code (dossier_id, code), INDEX IDX_F21C060B611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE analytic_movement (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(24) NOT NULL, movement_date DATE NOT NULL, label VARCHAR(200) NOT NULL, account_id INT DEFAULT NULL, dossier_id INT NOT NULL, INDEX IDX_4EF289C39B6B5FBA (account_id), INDEX IDX_4EF289C3611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE analytic_movement_line (id INT AUTO_INCREMENT NOT NULL, amount BIGINT NOT NULL, movement_id INT NOT NULL, section_id INT NOT NULL, dossier_id INT NOT NULL, INDEX IDX_6A6F6A62229E70A7 (movement_id), INDEX IDX_6A6F6A62D823E37A (section_id), INDEX IDX_6A6F6A62611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE analytic_section (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(20) NOT NULL, label VARCHAR(80) NOT NULL, axis_id INT NOT NULL, dossier_id INT NOT NULL, UNIQUE INDEX uniq_analytic_section_dossier_code (dossier_id, code), INDEX IDX_D2594B1B237411EF (axis_id), INDEX IDX_D2594B1B611C0C56 (dossier_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE analytic_account_setting ADD CONSTRAINT FK_4F39F95A9B6B5FBA FOREIGN KEY (account_id) REFERENCES account (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_account_setting ADD CONSTRAINT FK_4F39F95A611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_allocation ADD CONSTRAINT FK_F36F36BD4D7B7542 FOREIGN KEY (line_id) REFERENCES entry_line (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_allocation ADD CONSTRAINT FK_F36F36BDD823E37A FOREIGN KEY (section_id) REFERENCES analytic_section (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE analytic_allocation ADD CONSTRAINT FK_F36F36BD611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_axis ADD CONSTRAINT FK_BDAFC893611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_key ADD CONSTRAINT FK_F21C060B611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_movement ADD CONSTRAINT FK_4EF289C39B6B5FBA FOREIGN KEY (account_id) REFERENCES account (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE analytic_movement ADD CONSTRAINT FK_4EF289C3611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_movement_line ADD CONSTRAINT FK_6A6F6A62229E70A7 FOREIGN KEY (movement_id) REFERENCES analytic_movement (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_movement_line ADD CONSTRAINT FK_6A6F6A62D823E37A FOREIGN KEY (section_id) REFERENCES analytic_section (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE analytic_movement_line ADD CONSTRAINT FK_6A6F6A62611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE analytic_section ADD CONSTRAINT FK_D2594B1B237411EF FOREIGN KEY (axis_id) REFERENCES analytic_axis (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE analytic_section ADD CONSTRAINT FK_D2594B1B611C0C56 FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE analytic_account_setting DROP FOREIGN KEY FK_4F39F95A9B6B5FBA');
        $this->addSql('ALTER TABLE analytic_account_setting DROP FOREIGN KEY FK_4F39F95A611C0C56');
        $this->addSql('ALTER TABLE analytic_allocation DROP FOREIGN KEY FK_F36F36BD4D7B7542');
        $this->addSql('ALTER TABLE analytic_allocation DROP FOREIGN KEY FK_F36F36BDD823E37A');
        $this->addSql('ALTER TABLE analytic_allocation DROP FOREIGN KEY FK_F36F36BD611C0C56');
        $this->addSql('ALTER TABLE analytic_axis DROP FOREIGN KEY FK_BDAFC893611C0C56');
        $this->addSql('ALTER TABLE analytic_key DROP FOREIGN KEY FK_F21C060B611C0C56');
        $this->addSql('ALTER TABLE analytic_movement DROP FOREIGN KEY FK_4EF289C39B6B5FBA');
        $this->addSql('ALTER TABLE analytic_movement DROP FOREIGN KEY FK_4EF289C3611C0C56');
        $this->addSql('ALTER TABLE analytic_movement_line DROP FOREIGN KEY FK_6A6F6A62229E70A7');
        $this->addSql('ALTER TABLE analytic_movement_line DROP FOREIGN KEY FK_6A6F6A62D823E37A');
        $this->addSql('ALTER TABLE analytic_movement_line DROP FOREIGN KEY FK_6A6F6A62611C0C56');
        $this->addSql('ALTER TABLE analytic_section DROP FOREIGN KEY FK_D2594B1B237411EF');
        $this->addSql('ALTER TABLE analytic_section DROP FOREIGN KEY FK_D2594B1B611C0C56');
        $this->addSql('DROP TABLE analytic_account_setting');
        $this->addSql('DROP TABLE analytic_allocation');
        $this->addSql('DROP TABLE analytic_axis');
        $this->addSql('DROP TABLE analytic_key');
        $this->addSql('DROP TABLE analytic_movement');
        $this->addSql('DROP TABLE analytic_movement_line');
        $this->addSql('DROP TABLE analytic_section');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
