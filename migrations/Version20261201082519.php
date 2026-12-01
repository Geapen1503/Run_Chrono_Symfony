<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201082519 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE rc_dossard_retrait (id INT AUTO_INCREMENT NOT NULL, id_html VARCHAR(64) NOT NULL, dossard VARCHAR(16) NOT NULL, qr_token VARCHAR(64) NOT NULL, repas_nb INT DEFAULT 0 NOT NULL, options_detail VARCHAR(255) DEFAULT NULL, email_override VARCHAR(120) DEFAULT NULL, mail_envoye_le DATETIME DEFAULT NULL, mail_destinataire VARCHAR(120) DEFAULT NULL, retire_le DATETIME DEFAULT NULL, retire_par VARCHAR(100) DEFAULT NULL, regularise_le DATETIME DEFAULT NULL, regularise_par VARCHAR(100) DEFAULT NULL, regularise_note VARCHAR(255) DEFAULT NULL, nb_scans INT DEFAULT 0 NOT NULL, cree_le DATETIME NOT NULL, modifie_le DATETIME NOT NULL, INDEX idx_rc_retrait_event (id_html), UNIQUE INDEX uniq_rc_retrait_event_dossard (id_html, dossard), UNIQUE INDEX uniq_rc_retrait_qr_token (qr_token), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE rc_dossard_retrait');
    }
}
