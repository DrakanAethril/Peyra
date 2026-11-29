<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * The teaching schema of the SQL query tool (step 5.6, conception § 7): the dossier as a student
 * reads it in SQL - thirteen tables named in French without accents, their columns, their keys and
 * a sentence for each. The application's own schema is never shown: SqlProjection fills these
 * tables from the dossier, and this class is the one description of them - the DDL written into the
 * SQLite file (its comments stay in `sqlite_master`), the schema beside the editor and the diagram.
 *
 * Types are written as an exam writes them (VARCHAR, DECIMAL(12,2), DATE, BOOLEAN): SQLite reads
 * them by affinity - a decimal is stored as a number, a date as the text « AAAA-MM-JJ ».
 */
final class TeachingSchema
{
    /**
     * Each table: its comment, its place in the diagram (column, rank) and its columns - name, type,
     * comment, then « pk » or the « table.colonne » it refers to.
     *
     * @var array<string, array{comment: string, at: array{int, int}, columns: list<array{0: string, 1: string, 2: string, 3?: string}>}>
     */
    private const array TABLES = [
        'compte' => [
            'comment' => 'Le plan de comptes du dossier : un compte par numéro, à six chiffres ou plus.',
            'at' => [0, 0],
            'columns' => [
                ['numero', 'VARCHAR(8)', 'Numéro du compte (« 401000 », « 512100 »)', 'pk'],
                ['intitule', 'VARCHAR(120)', 'Intitulé du compte'],
                ['classe', 'INTEGER', 'Classe du plan comptable, de 1 à 8 (premier chiffre du numéro)'],
                ['lettrable', 'BOOLEAN', '1 si ses lignes se lettrent (tiers, comptes d’attente), 0 sinon'],
                ['collectif', 'BOOLEAN', '1 pour un compte collectif de tiers (401000, 411000…), 0 sinon'],
            ],
        ],
        'journal' => [
            'comment' => 'Les journaux du dossier.',
            'at' => [1, 0],
            'columns' => [
                ['code', 'VARCHAR(6)', 'Code du journal (« ACH », « VTE », « BQ1 »)', 'pk'],
                ['intitule', 'VARCHAR(80)', 'Intitulé du journal'],
                ['type', 'VARCHAR(20)', 'achats, ventes, banque, caisse, operations_diverses ou a_nouveaux'],
                ['compte_contrepartie', 'VARCHAR(8)', 'Compte de banque ou de caisse d’un journal de trésorerie, vide sinon', 'compte.numero'],
            ],
        ],
        'tiers' => [
            'comment' => 'Les clients, fournisseurs, salariés et autres tiers.',
            'at' => [2, 0],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant du tiers', 'pk'],
                ['code', 'VARCHAR(12)', 'Code du tiers (« C0003 », « F0012 »)'],
                ['nom', 'VARCHAR(120)', 'Nom ou raison sociale'],
                ['type', 'VARCHAR(12)', 'client, fournisseur, salarie ou autre'],
                ['compte', 'VARCHAR(8)', 'Compte du tiers : un collectif (401000, 411000…) ou un compte général', 'compte.numero'],
                ['code_auxiliaire', 'VARCHAR(17)', 'Code auxiliaire sur le collectif (« 401SCIE »), vide sinon'],
                ['siren', 'VARCHAR(9)', 'Numéro SIREN, vide pour un particulier'],
                ['ville', 'VARCHAR(80)', 'Ville de l’adresse'],
                ['mode_reglement', 'VARCHAR(12)', 'virement, cheque, carte, prelevement, especes ou effet'],
            ],
        ],
        'ecriture' => [
            'comment' => 'Les écritures comptables : en-tête d’une écriture, ses montants sont dans ligne_ecriture.',
            'at' => [1, 1],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant de l’écriture', 'pk'],
                ['journal', 'VARCHAR(6)', 'Journal de l’écriture', 'journal.code'],
                ['numero', 'VARCHAR(20)', 'Numéro donné à la validation (« ACH-2026-00012 »), vide au brouillard'],
                ['date', 'DATE', 'Date de l’écriture'],
                ['piece', 'VARCHAR(40)', 'Référence de la pièce justificative'],
                ['libelle', 'VARCHAR(120)', 'Libellé de l’écriture'],
                ['etat', 'VARCHAR(10)', 'brouillard ou validee'],
                ['contrepassation_de', 'INTEGER', 'L’écriture que celle-ci contrepasse, vide sinon', 'ecriture.id'],
            ],
        ],
        'ligne_ecriture' => [
            'comment' => 'Les lignes des écritures : un compte, un montant au débit ou au crédit.',
            'at' => [0, 1],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant de la ligne', 'pk'],
                ['ecriture_id', 'INTEGER', 'L’écriture de la ligne', 'ecriture.id'],
                ['compte', 'VARCHAR(8)', 'Compte mouvementé', 'compte.numero'],
                ['tiers_id', 'INTEGER', 'Tiers de la ligne (compte collectif), vide sinon', 'tiers.id'],
                ['libelle', 'VARCHAR(120)', 'Libellé de la ligne'],
                ['debit', 'DECIMAL(12,2)', 'Montant au débit en euros, 0 si la ligne est au crédit'],
                ['credit', 'DECIMAL(12,2)', 'Montant au crédit en euros, 0 si la ligne est au débit'],
                ['echeance', 'DATE', 'Date d’échéance (compte de tiers), vide sinon'],
                ['lettrage', 'VARCHAR(4)', 'Lettre du lettrage (« AB »), vide si la ligne n’est pas lettrée'],
            ],
        ],
        'article' => [
            'comment' => 'Les articles vendus ou achetés.',
            'at' => [3, 0],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant de l’article', 'pk'],
                ['code', 'VARCHAR(20)', 'Code de l’article'],
                ['designation', 'VARCHAR(120)', 'Désignation'],
                ['unite', 'VARCHAR(10)', 'Unité (« u », « m² », « h »)'],
                ['prix_vente_ht', 'DECIMAL(12,2)', 'Prix de vente hors taxes, vide s’il n’est pas vendu'],
                ['prix_achat_ht', 'DECIMAL(12,2)', 'Prix d’achat hors taxes, vide s’il n’est pas acheté'],
                ['taux_tva', 'DECIMAL(5,2)', 'Taux de TVA en pourcentage (20, 5.5)'],
                ['suivi_en_stock', 'BOOLEAN', '1 si l’article est suivi en stock, 0 sinon'],
                ['stock_minimum', 'DECIMAL(12,3)', 'Stock d’alerte, vide sans seuil'],
            ],
        ],
        'facture' => [
            'comment' => 'Les factures, avoirs et factures d’acompte de vente validés.',
            'at' => [2, 1],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant de la facture', 'pk'],
                ['numero', 'VARCHAR(20)', 'Numéro de la facture (« FV-2026-0001 »)'],
                ['type', 'VARCHAR(10)', 'facture, avoir ou acompte'],
                ['date', 'DATE', 'Date de la facture'],
                ['tiers_id', 'INTEGER', 'Le client', 'tiers.id'],
                ['echeance', 'DATE', 'Date d’échéance, vide pour un avoir'],
                ['reference', 'VARCHAR(80)', 'Référence du client ou objet, vide sinon'],
                ['total_ht', 'DECIMAL(12,2)', 'Total hors taxes, remises déduites'],
                ['tva', 'DECIMAL(12,2)', 'Montant de la TVA'],
                ['total_ttc', 'DECIMAL(12,2)', 'Total toutes taxes comprises'],
                ['ecriture_id', 'INTEGER', 'L’écriture de vente qui la comptabilise, vide sinon', 'ecriture.id'],
            ],
        ],
        'ligne_facture' => [
            'comment' => 'Les lignes des factures de vente.',
            'at' => [2, 2],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant de la ligne', 'pk'],
                ['facture_id', 'INTEGER', 'La facture de la ligne', 'facture.id'],
                ['rang', 'INTEGER', 'Rang de la ligne dans la facture, à partir de 1'],
                ['article_id', 'INTEGER', 'L’article vendu, vide pour une ligne libre', 'article.id'],
                ['designation', 'VARCHAR(120)', 'Désignation imprimée'],
                ['quantite', 'DECIMAL(12,3)', 'Quantité'],
                ['prix_unitaire_ht', 'DECIMAL(12,2)', 'Prix unitaire hors taxes'],
                ['remise', 'DECIMAL(5,2)', 'Remise en pourcentage, vide sans remise'],
                ['montant_ht', 'DECIMAL(12,2)', 'Montant hors taxes de la ligne, remise déduite'],
                ['taux_tva', 'DECIMAL(5,2)', 'Taux de TVA en pourcentage'],
            ],
        ],
        'reglement' => [
            'comment' => 'Les règlements reçus des clients et versés aux fournisseurs.',
            'at' => [3, 1],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant du règlement', 'pk'],
                ['sens', 'VARCHAR(12)', 'encaissement ou decaissement'],
                ['mode', 'VARCHAR(12)', 'virement, cheque, carte, prelevement, especes ou effet'],
                ['tiers_id', 'INTEGER', 'Le client ou le fournisseur', 'tiers.id'],
                ['journal', 'VARCHAR(6)', 'Journal de trésorerie du règlement', 'journal.code'],
                ['date', 'DATE', 'Date du règlement'],
                ['reference', 'VARCHAR(80)', 'Référence (numéro de chèque, de virement)'],
                ['montant', 'DECIMAL(12,2)', 'Montant réglé'],
                ['echeance', 'DATE', 'Échéance d’un effet de commerce, vide sinon'],
                ['ecriture_id', 'INTEGER', 'L’écriture de trésorerie qui le comptabilise, vide sinon', 'ecriture.id'],
            ],
        ],
        'mouvement_stock' => [
            'comment' => 'Les mouvements de stock des articles suivis en stock.',
            'at' => [3, 2],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant du mouvement', 'pk'],
                ['article_id', 'INTEGER', 'L’article', 'article.id'],
                ['date', 'DATE', 'Date du mouvement'],
                ['type', 'VARCHAR(12)', 'entree, sortie, transfert ou ajustement'],
                ['quantite', 'DECIMAL(12,3)', 'Quantité, positive (celle d’un ajustement est signée)'],
                ['valeur', 'DECIMAL(12,2)', 'Coût d’une entrée, vide pour les autres mouvements'],
                ['depot', 'VARCHAR(40)', 'Dépôt du mouvement'],
                ['libelle', 'VARCHAR(120)', 'Libellé du mouvement'],
            ],
        ],
        'salarie' => [
            'comment' => 'Les salariés de l’entreprise.',
            'at' => [4, 0],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant du salarié', 'pk'],
                ['matricule', 'VARCHAR(10)', 'Matricule'],
                ['nom', 'VARCHAR(80)', 'Nom'],
                ['prenom', 'VARCHAR(80)', 'Prénom'],
                ['sexe', 'VARCHAR(1)', 'H ou F'],
                ['date_naissance', 'DATE', 'Date de naissance'],
                ['contrat', 'VARCHAR(16)', 'CDI, CDD ou apprentissage'],
                ['date_entree', 'DATE', 'Date d’embauche'],
                ['date_sortie', 'DATE', 'Date de sortie, vide s’il est présent'],
            ],
        ],
        'bulletin' => [
            'comment' => 'Les bulletins de paie : leurs montants sont ceux des bulletins validés, vides avant.',
            'at' => [4, 1],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant du bulletin', 'pk'],
                ['salarie_id', 'INTEGER', 'Le salarié', 'salarie.id'],
                ['mois', 'VARCHAR(7)', 'Mois payé (« 2026-01 »)'],
                ['etat', 'VARCHAR(12)', 'a_faire, calcule, modifie ou valide'],
                ['brut', 'DECIMAL(12,2)', 'Salaire brut'],
                ['cotisations_salariales', 'DECIMAL(12,2)', 'Cotisations et contributions à la charge du salarié'],
                ['cotisations_patronales', 'DECIMAL(12,2)', 'Cotisations et contributions à la charge de l’employeur'],
                ['net_imposable', 'DECIMAL(12,2)', 'Net imposable'],
                ['net_a_payer', 'DECIMAL(12,2)', 'Net à payer, après prélèvement à la source'],
                ['cout_employeur', 'DECIMAL(12,2)', 'Coût total pour l’employeur'],
            ],
        ],
        'immobilisation' => [
            'comment' => 'Les immobilisations de l’entreprise.',
            'at' => [0, 2],
            'columns' => [
                ['id', 'INTEGER', 'Identifiant de l’immobilisation', 'pk'],
                ['code', 'VARCHAR(20)', 'Code de l’immobilisation'],
                ['designation', 'VARCHAR(120)', 'Désignation'],
                ['compte', 'VARCHAR(8)', 'Compte d’immobilisation (classe 2)', 'compte.numero'],
                ['date_acquisition', 'DATE', 'Date d’acquisition'],
                ['date_mise_en_service', 'DATE', 'Date de mise en service, début de l’amortissement'],
                ['valeur_origine', 'DECIMAL(12,2)', 'Valeur d’origine hors taxes, frais accessoires compris'],
                ['mode_amortissement', 'VARCHAR(16)', 'lineaire, degressif, unites_oeuvre ou non_amortie'],
                ['duree', 'INTEGER', 'Durée d’amortissement en années, vide sinon'],
                ['date_cession', 'DATE', 'Date de sortie de l’actif, vide si elle est toujours là'],
                ['prix_cession', 'DECIMAL(12,2)', 'Prix de cession hors taxes, vide sans cession'],
            ],
        ],
    ];

    /** @return list<string> the tables, in the order they are created and filled */
    public static function tableNames(): array
    {
        return array_keys(self::TABLES);
    }

    /** @return list<SchemaTable> */
    public static function tables(): array
    {
        $tables = [];
        foreach (self::TABLES as $name => $table) {
            $columns = [];
            foreach ($table['columns'] as $column) {
                $key = $column[3] ?? null;
                $columns[] = new SchemaColumn($column[0], $column[1], $column[2], 'pk' === $key, 'pk' === $key ? null : $key);
            }
            $tables[] = new SchemaTable($name, $table['comment'], $columns, $table['at'][0], $table['at'][1]);
        }

        return $tables;
    }

    public static function table(string $name): SchemaTable
    {
        foreach (self::tables() as $table) {
            if ($table->name === $name) {
                return $table;
            }
        }

        throw new \LogicException(\sprintf('The teaching schema has no table « %s ».', $name));
    }

    /** @return list<string> the CREATE TABLE statements, comments included */
    public static function ddl(): array
    {
        return array_map(static fn (SchemaTable $table): string => $table->ddl(), self::tables());
    }
}
