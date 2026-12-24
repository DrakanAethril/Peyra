<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

use App\Enum\Payroll\SocialFilingNature;

/**
 * Every rubrique of the DSN's norm Peyra writes (lot 13, § 4.1), each read again in the cahier technique 2026.1.2 of
 * 24/12/2025 and its table of usages: its name, whether each nature of filing takes it, its longest value. Nothing outside
 * this list reaches a file (NeodesWriter), and what is missing from it is said beside the preview (NeodesOmission).
 *
 * Usages, in the order DSN of a month (01), sick leave (04), early return (05), end of contract (07): « O » required,
 * « C » conditional, « - » forbidden or without object.
 */
final class NeodesRubrics
{
    public const string VERSION = 'P26V01';

    /** @var array<string, array{string, string, int}> name, usages, longest value; in the order of the norm inside a block */
    private const array ALL = [
        'S10.G00.00.001' => ['Nom du logiciel utilisé', 'OOOO', 20],
        'S10.G00.00.002' => ['Nom de l’éditeur', 'OOOO', 20],
        'S10.G00.00.003' => ['Numéro de version du logiciel', 'CCCC', 10],
        'S10.G00.00.005' => ['Fichier d’essai ou réel', 'OOOO', 2],
        'S10.G00.00.006' => ['Version de la norme', 'OOOO', 6],
        'S10.G00.00.007' => ['Point de dépôt', 'OOOO', 2],
        'S10.G00.00.008' => ['Type de l’envoi', 'OOOO', 2],
        'S10.G00.01.001' => ['SIREN de l’émetteur', 'OOOO', 9],
        'S10.G00.01.002' => ['NIC de l’émetteur', 'OOOO', 5],
        'S10.G00.01.003' => ['Nom ou raison sociale de l’émetteur', 'OOOO', 60],
        'S10.G00.01.004' => ['Voie', 'CCCC', 50],
        'S10.G00.01.005' => ['Code postal', 'CCCC', 5],
        'S10.G00.01.006' => ['Localité', 'CCCC', 50],
        'S10.G00.02.002' => ['Nom de la personne à contacter', 'OOOO', 80],
        'S10.G00.02.004' => ['Adresse mél du contact', 'OOOO', 100],
        'S10.G00.02.005' => ['Téléphone du contact', 'OOOO', 20],
        'S20.G00.05.001' => ['Nature de la déclaration', 'OOOO', 2],
        'S20.G00.05.002' => ['Type de la déclaration', 'OOOO', 2],
        'S20.G00.05.003' => ['Numéro de fraction', 'OOOO', 2],
        'S20.G00.05.004' => ['Numéro d’ordre de la déclaration', 'OOOO', 15],
        'S20.G00.05.005' => ['Mois principal déclaré', 'O---', 8],
        'S20.G00.05.006' => ['Identifiant de la déclaration remplacée', '-CCC', 23],
        'S20.G00.05.007' => ['Date de constitution du fichier', 'OOOO', 8],
        'S20.G00.05.008' => ['Champ de la déclaration', 'O---', 2],
        'S20.G00.05.010' => ['Devise de la déclaration', 'O--O', 2],
        'S20.G00.07.001' => ['Nom du contact', 'OOOO', 80],
        'S20.G00.07.002' => ['Téléphone du contact', 'OOOO', 20],
        'S20.G00.07.003' => ['Adresse mél du contact', 'OOOO', 100],
        'S20.G00.07.004' => ['Type du contact', 'OOOO', 2],
        'S21.G00.06.001' => ['SIREN', 'OOOO', 9],
        'S21.G00.06.002' => ['NIC du siège', 'CCCC', 5],
        'S21.G00.06.003' => ['Code APE de l’entreprise', 'O--O', 5],
        'S21.G00.06.004' => ['Voie', 'C--C', 50],
        'S21.G00.06.005' => ['Code postal', 'C--C', 5],
        'S21.G00.06.006' => ['Localité', 'C--C', 50],
        'S21.G00.06.007' => ['Complément d’adresse', 'C--C', 50],
        'S21.G00.06.015' => ['Convention collective de l’entreprise', 'C---', 4],
        'S21.G00.11.001' => ['NIC de l’établissement', 'OOOO', 5],
        'S21.G00.11.002' => ['Code APE de l’établissement', 'O--O', 5],
        'S21.G00.11.003' => ['Voie', 'CCCC', 50],
        'S21.G00.11.004' => ['Code postal', 'CCCC', 5],
        'S21.G00.11.005' => ['Localité', 'CCCC', 50],
        'S21.G00.11.006' => ['Complément d’adresse', 'CCCC', 50],
        'S21.G00.11.022' => ['Convention collective principale', 'O--C', 4],
        'S21.G00.20.001' => ['Organisme payé', 'O---', 14],
        'S21.G00.20.002' => ['Entité d’affectation', 'C---', 14],
        'S21.G00.20.005' => ['Montant du versement', 'O---', 18],
        'S21.G00.20.006' => ['Début de la période payée', 'O---', 8],
        'S21.G00.20.007' => ['Fin de la période payée', 'O---', 8],
        'S21.G00.20.010' => ['Mode de paiement', 'O---', 2],
        'S21.G00.30.001' => ['Numéro de sécurité sociale, sans la clé', 'CCCC', 13],
        'S21.G00.30.002' => ['Nom de famille', 'OOOO', 80],
        'S21.G00.30.004' => ['Prénoms', 'OOOO', 80],
        'S21.G00.30.005' => ['Sexe', 'C--C', 2],
        'S21.G00.30.006' => ['Date de naissance', 'OOOO', 8],
        'S21.G00.30.007' => ['Lieu de naissance', 'C--C', 30],
        'S21.G00.30.008' => ['Voie', 'C--C', 50],
        'S21.G00.30.009' => ['Code postal', 'C--C', 5],
        'S21.G00.30.010' => ['Localité', 'C--C', 50],
        'S21.G00.30.013' => ['Origine du salarié', 'O--O', 2],
        'S21.G00.30.014' => ['Département de naissance', 'O--O', 2],
        'S21.G00.30.015' => ['Pays de naissance', 'O--O', 2],
        'S21.G00.30.019' => ['Matricule dans l’entreprise', 'CCCC', 30],
        'S21.G00.40.001' => ['Date de début du contrat', 'OOOO', 8],
        'S21.G00.40.002' => ['Statut du salarié (conventionnel)', 'O--O', 2],
        'S21.G00.40.003' => ['Statut pour la retraite complémentaire', 'O--O', 2],
        'S21.G00.40.006' => ['Libellé de l’emploi', 'O--O', 120],
        'S21.G00.40.007' => ['Nature du contrat', 'O--O', 2],
        'S21.G00.40.008' => ['Dispositif de politique publique', 'O--O', 2],
        'S21.G00.40.009' => ['Numéro du contrat', 'OOOO', 20],
        'S21.G00.40.010' => ['Fin prévue du contrat', 'C--C', 8],
        'S21.G00.40.011' => ['Unité de la durée du travail', 'O--O', 2],
        'S21.G00.40.012' => ['Durée du travail de l’entreprise', 'O--O', 7],
        'S21.G00.40.013' => ['Durée du travail du contrat', 'O--O', 7],
        'S21.G00.40.014' => ['Temps plein ou partiel', 'O--O', 2],
        'S21.G00.40.016' => ['Régime local obligatoire', 'O--O', 2],
        'S21.G00.40.017' => ['Convention collective applicable', 'O--O', 4],
        'S21.G00.40.018' => ['Régime de base, maladie', 'O--O', 3],
        'S21.G00.40.019' => ['Lieu de travail', 'OCCO', 14],
        'S21.G00.40.020' => ['Régime de base, vieillesse', 'O--O', 3],
        'S21.G00.40.021' => ['Motif de recours au CDD', 'C--C', 2],
        'S21.G00.40.024' => ['Travailleur à l’étranger', 'O--O', 2],
        'S21.G00.40.026' => ['Statut d’emploi', 'O--O', 2],
        'S21.G00.40.036' => ['Emplois multiples', 'O--O', 2],
        'S21.G00.40.037' => ['Employeurs multiples', 'O--O', 2],
        'S21.G00.40.039' => ['Régime de base, accident du travail', 'O---', 3],
        'S21.G00.40.041' => ['Positionnement dans la convention collective', 'C---', 100],
        'S21.G00.40.043' => ['Taux de cotisation accident du travail', 'C---', 6],
        'S21.G00.60.001' => ['Motif de l’arrêt', 'OOOO', 2],
        'S21.G00.60.002' => ['Dernier jour travaillé', 'OOOO', 8],
        'S21.G00.60.003' => ['Fin prévue de l’arrêt', 'OOOO', 8],
        'S21.G00.60.004' => ['Subrogation', 'CO--', 2],
        'S21.G00.60.010' => ['Date de la reprise', 'CCOC', 8],
        'S21.G00.60.011' => ['Motif de la reprise', 'CCOC', 2],
        'S21.G00.62.001' => ['Date de fin du contrat', 'O--O', 8],
        'S21.G00.62.002' => ['Motif de la rupture du contrat', 'O--O', 3],
        'S21.G00.62.003' => ['Date de notification de la rupture', '---C', 8],
        'S21.G00.62.004' => ['Date de signature de la convention de rupture', '---C', 8],
        'S21.G00.62.005' => ['Date d’engagement de la procédure de licenciement', '---C', 8],
        'S21.G00.62.006' => ['Dernier jour travaillé et payé au salaire habituel', 'C--O', 8],
        'S21.G00.62.008' => ['Transaction en cours', '---O', 2],
        'S21.G00.62.020' => ['Mois de la DSN qui porte les derniers éléments', '---O', 8],
        'S21.G00.63.001' => ['Réalisation et paiement du préavis', '---O', 2],
        'S21.G00.63.002' => ['Début du préavis', '---C', 8],
        'S21.G00.63.003' => ['Fin du préavis', '---C', 8],
        'S21.G00.65.001' => ['Motif de suspension', 'O--O', 3],
        'S21.G00.65.002' => ['Début de la suspension', 'O--O', 8],
        'S21.G00.65.003' => ['Fin de la suspension', 'C--C', 8],
        'S21.G00.71.002' => ['Régime de retraite complémentaire', 'O--O', 8],
        'S21.G00.50.001' => ['Date de versement', 'O--O', 8],
        'S21.G00.50.002' => ['Rémunération nette fiscale', 'O---', 12],
        'S21.G00.50.004' => ['Montant net versé', 'O---', 12],
        'S21.G00.50.006' => ['Taux de prélèvement à la source', 'O---', 5],
        'S21.G00.50.007' => ['Type du taux de prélèvement à la source', 'O---', 2],
        'S21.G00.50.009' => ['Montant du prélèvement à la source', 'O---', 12],
        'S21.G00.50.011' => ['Part non imposable du revenu', 'C---', 12],
        'S21.G00.50.013' => ['Montant soumis au prélèvement à la source', 'O---', 12],
        'S21.G00.50.020' => ['Mois de paie concerné', '---O', 2],
        'S21.G00.51.001' => ['Début de la période de paie', 'O--O', 8],
        'S21.G00.51.002' => ['Fin de la période de paie', 'O--O', 8],
        'S21.G00.51.010' => ['Numéro du contrat', 'O--O', 20],
        'S21.G00.51.011' => ['Type de rémunération', 'O--O', 3],
        'S21.G00.51.012' => ['Nombre d’heures', 'C--C', 7],
        'S21.G00.51.013' => ['Montant', 'O--O', 11],
        'S21.G00.52.001' => ['Type de prime ou d’indemnité', 'O--O', 3],
        'S21.G00.52.002' => ['Montant', 'O--O', 12],
        'S21.G00.52.006' => ['Numéro du contrat', 'O--O', 20],
        'S21.G00.53.001' => ['Type d’activité', 'O--O', 2],
        'S21.G00.53.002' => ['Mesure', 'O--O', 8],
        'S21.G00.54.001' => ['Type d’élément de revenu', 'O--O', 2],
        'S21.G00.54.002' => ['Montant', 'O--O', 14],
        'S21.G00.54.003' => ['Début de la période', 'C--C', 8],
        'S21.G00.54.004' => ['Fin de la période', 'C--C', 8],
        'S21.G00.54.005' => ['Numéro du contrat', 'C--C', 20],
        'S21.G00.58.001' => ['Début de la période', 'C---', 8],
        'S21.G00.58.002' => ['Fin de la période', 'C---', 8],
        'S21.G00.58.003' => ['Type de revenu net', 'O---', 2],
        'S21.G00.58.004' => ['Montant', 'O---', 12],
        'S21.G00.78.001' => ['Base soumise à cotisations', 'O--O', 2],
        'S21.G00.78.002' => ['Début de la période', 'O--O', 8],
        'S21.G00.78.003' => ['Fin de la période', 'O--O', 8],
        'S21.G00.78.004' => ['Montant', 'O--O', 11],
        'S21.G00.86.001' => ['Type d’ancienneté', 'O--O', 2],
        'S21.G00.86.002' => ['Unité de mesure', 'O--O', 2],
        'S21.G00.86.003' => ['Valeur', 'O--O', 5],
        'S21.G00.86.005' => ['Numéro du contrat', 'O--O', 20],
        'S90.G00.90.001' => ['Nombre total de rubriques', 'OOOO', 12],
        'S90.G00.90.002' => ['Nombre de DSN', 'OOOO', 5],
    ];

    /** @var array<string, array{string, string}> each block's name, and the sentence of the guided level */
    private const array BLOCKS = [
        'S10.G00.00' => ['Envoi', 'Le logiciel et la norme. Le code 01 dit que le fichier est un essai : Peyra n’en écrit jamais d’autre.'],
        'S10.G00.01' => ['Émetteur', 'Qui envoie le fichier : ici l’entreprise elle-même, sinon son expert-comptable.'],
        'S10.G00.02' => ['Contact de l’émetteur', 'Qui joindre si le fichier est refusé. Le contact est inventé.'],
        'S20.G00.05' => ['Déclaration', 'Ce que l’on déclare : la nature, le rang du dépôt et, pour une DSN du mois, le mois de paie.'],
        'S20.G00.07' => ['Contact chez l’employeur', 'Qui les organismes appellent pour une question sur la déclaration.'],
        'S21.G00.06' => ['Entreprise', 'L’employeur, connu par son SIREN et son code APE.'],
        'S21.G00.11' => ['Établissement', 'Le lieu où travaillent les salariés, connu par son NIC : les cinq derniers chiffres du SIRET.'],
        'S21.G00.20' => ['Versement à un organisme', 'Ce que l’employeur paie à l’échéance, un bloc par organisme payé.'],
        'S21.G00.30' => ['Salarié', 'L’identité du salarié. Son numéro de sécurité sociale le fait reconnaître par tous les organismes.'],
        'S21.G00.40' => ['Contrat', 'Le contrat en vigueur : sa nature, l’emploi, la durée du travail, la convention.'],
        'S21.G00.60' => ['Arrêt de travail', 'L’assurance maladie calcule les indemnités journalières à partir du dernier jour travaillé.'],
        'S21.G00.62' => ['Fin du contrat', 'France Travail y lit le motif et les dates qui ouvrent les droits au chômage.'],
        'S21.G00.63' => ['Préavis', 'Chaque période du préavis : effectuée, ou payée sans être effectuée.'],
        'S21.G00.65' => ['Suspension du contrat', 'Une absence qui n’est pas un arrêt de travail : ici un congé sans solde.'],
        'S21.G00.71' => ['Retraite complémentaire', 'Le régime Agirc-Arrco, le même pour tous les salariés du privé.'],
        'S21.G00.50' => ['Versement au salarié', 'Le net imposable du bulletin et l’impôt retenu, que l’administration fiscale rapproche du taux envoyé.'],
        'S21.G00.51' => ['Rémunération', 'Un bloc par type : le brut entier, le brut qui sert au chômage, le salaire de base, les heures en plus.'],
        'S21.G00.52' => ['Prime ou indemnité', 'Les sommes de la fin du contrat, déclarées à part du salaire.'],
        'S21.G00.53' => ['Activité', 'Les heures payées du mois, puis les heures d’absence.'],
        'S21.G00.54' => ['Autre élément de revenu brut', 'Les repas fournis au salarié : un avantage en nature, déjà compris dans le brut.'],
        'S21.G00.58' => ['Revenu net', 'Le montant net social du bulletin : la CAF le lit pour la prime d’activité et le RSA.'],
        'S21.G00.78' => ['Base soumise à cotisations', 'Les assiettes du bulletin : plafonnée, déplafonnée, CSG, chômage.'],
        'S21.G00.86' => ['Ancienneté', 'L’ancienneté dans l’entreprise à la fin de la période, en mois entiers.'],
        'S90.G00.90' => ['Total de l’envoi', 'Le nombre de rubriques du fichier, celles-ci comprises : il montre qu’aucune ligne ne s’est perdue.'],
    ];

    public static function name(string $rubric): string
    {
        return self::rubric($rubric)[0];
    }

    public static function length(string $rubric): int
    {
        return self::rubric($rubric)[2];
    }

    public static function allows(string $rubric, SocialFilingNature $nature): bool
    {
        return '-' !== self::usage($rubric, $nature);
    }

    /** « O », « C » or « - ». */
    public static function usage(string $rubric, SocialFilingNature $nature): string
    {
        return self::rubric($rubric)[1][match ($nature) {
            SocialFilingNature::Monthly => 0,
            SocialFilingNature::SickLeave => 1,
            SocialFilingNature::EarlyReturn => 2,
            SocialFilingNature::ContractEnd => 3,
        }];
    }

    public static function blockName(string $block): string
    {
        return self::BLOCKS[$block][0] ?? throw new \LogicException(\sprintf('Block %s is not written.', $block));
    }

    /** What the block is for, a sentence of the guided level. */
    public static function blockPurpose(string $block): string
    {
        return self::BLOCKS[$block][1] ?? throw new \LogicException(\sprintf('Block %s is not written.', $block));
    }

    /** @return list<string> every rubrique, in the order of the norm inside each block */
    public static function all(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array{string, string, int} */
    private static function rubric(string $rubric): array
    {
        return self::ALL[$rubric] ?? throw new \LogicException(\sprintf('Rubrique %s is not among those read again in the cahier technique.', $rubric));
    }
}
