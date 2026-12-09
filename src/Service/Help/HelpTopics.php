<?php

declare(strict_types=1);

namespace App\Service\Help;

/**
 * The article that explains each screen of the teacher space (step 7.8): a table written here,
 * never guessed from a route's name. A route absent from it opens the contents page (« ? »). The
 * table names only articles that exist; HelpTopicsTest keeps it so, and lists the routes with no article.
 */
final class HelpTopics
{
    /** @var array<string, string> route name => article slug */
    private const array ARTICLES = [
        'app_teacher_home' => 'se-connecter',

        'app_teacher_classes' => 'classes',
        'app_teacher_classes_past' => 'classes',
        'app_teacher_class' => 'classes',
        'app_teacher_student' => 'classes',
        'app_teacher_unplaced' => 'classes',
        'app_teacher_promotion' => 'classes',
        'app_teacher_promotion_students' => 'classes',
        'app_teacher_promotion_summary' => 'classes',

        'app_teacher_class_dossiers' => 'points-de-restauration',
        'app_teacher_class_dossiers_points' => 'points-de-restauration',
        'app_teacher_class_dossiers_reset' => 'points-de-restauration',
        'app_library_distribution_reset' => 'points-de-restauration',

        'app_library' => 'premier-dossier-modele',
        'app_library_new' => 'premier-dossier-modele',
        'app_library_new_empty' => 'premier-dossier-modele',
        'app_library_new_fec' => 'premier-dossier-modele',
        'app_library_fec_import' => 'premier-dossier-modele',
        'app_library_template' => 'premier-dossier-modele',

        'app_library_new_claude' => 'creer-un-dossier-avec-claude',
        'app_library_build' => 'creer-un-dossier-avec-claude',
        'app_connector_connections' => 'creer-un-dossier-avec-claude',
        'app_admin_connector' => 'creer-un-dossier-avec-claude',

        'app_generator' => 'pieces-et-erreurs',
        'app_generator_dossier' => 'pieces-et-erreurs',

        'app_statement_generator' => 'processus-p1',
        'app_statement_generator_dossier' => 'processus-p1',

        'app_teacher_class_tax_filings' => 'processus-p3',

        'app_library_distribute' => 'distribuer',
        'app_library_distribute_how' => 'distribuer',
        'app_library_distribute_summary' => 'distribuer',
        'app_library_distributions' => 'distribuer',
        'app_library_distribution' => 'distribuer',

        'app_library_missions' => 'premiere-mission',
        'app_mission_new' => 'premiere-mission',
        'app_mission' => 'premiere-mission',
        'app_mission_tasks' => 'premiere-mission',
        'app_mission_documents' => 'premiere-mission',
        'app_mission_referential' => 'premiere-mission',
        'app_mission_settings' => 'premiere-mission',
        'app_mission_einvoicing' => 'la-facture-electronique',
        'app_mission_assignments' => 'premiere-mission',

        'app_mission_answer_key' => 'corrige-et-tolerances',

        'app_mission_sage_matches' => 'mission-sur-sage',
        'app_mission_sage_batch' => 'mission-sur-sage',
        'app_mission_sage_batch_show' => 'mission-sur-sage',

        'app_mission_follow' => 'suivre-une-mission',

        'app_mission_correction' => 'correction-par-comparaison',
        'app_mission_correction_copy' => 'correction-par-comparaison',

        'app_admin_years' => 'annees-scolaires',

        'app_admin_classes' => 'classes-et-acces',
        'app_admin_class' => 'classes-et-acces',
        'app_admin_directory' => 'classes-et-acces',
        'app_admin_teachers' => 'classes-et-acces',
        'app_admin_administrators' => 'classes-et-acces',
        'app_admin_journal' => 'classes-et-acces',
        'app_admin_logins' => 'classes-et-acces',

        'app_regulatory' => 'parametres-reglementaires',
        'app_regulatory_show' => 'parametres-reglementaires',
        'app_regulatory_new' => 'parametres-reglementaires',

        'app_library_shares' => 'bibliotheque-commune',

        'app_teacher_class_exams' => 'faire-passer-une-epreuve',
        'app_exam_new' => 'faire-passer-une-epreuve',
        'app_exam_new_candidates' => 'faire-passer-une-epreuve',
        'app_exam_new_settings' => 'faire-passer-une-epreuve',
        'app_exam_new_summary' => 'faire-passer-une-epreuve',
        'app_exam' => 'faire-passer-une-epreuve',
        'app_exam_delete' => 'faire-passer-une-epreuve',
        'app_exam_live' => 'faire-passer-une-epreuve',
        'app_exam_extend' => 'faire-passer-une-epreuve',
        'app_exam_after' => 'faire-passer-une-epreuve',
        'app_exam_journal' => 'faire-passer-une-epreuve',
    ];

    /** The article of a screen, or null when the contents page is the answer. */
    public static function slugFor(?string $route): ?string
    {
        return null === $route ? null : (self::ARTICLES[$route] ?? null);
    }

    /** @return array<string, string> */
    public static function table(): array
    {
        return self::ARTICLES;
    }
}
