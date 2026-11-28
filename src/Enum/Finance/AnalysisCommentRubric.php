<?php

declare(strict_types=1);

namespace App\Enum\Finance;

/** The rubrics of the comment a student writes on a financial analysis (step 5.4b), in order. */
enum AnalysisCommentRubric: string
{
    case Activity = 'activity';
    case Structure = 'structure';
    case Profitability = 'profitability';
    case Cash = 'cash';
    case Conclusion = 'conclusion';

    public function label(): string
    {
        return match ($this) {
            self::Activity => 'Activité et formation du résultat',
            self::Structure => 'Structure et équilibre financier',
            self::Profitability => 'Rentabilité',
            self::Cash => 'Financement et trésorerie',
            self::Conclusion => 'Conclusion et préconisations',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::Activity => 'Évolution du chiffre d’affaires, de la valeur ajoutée et de l’EBE, ce qui les explique.',
            self::Structure => 'FRNG, BFR, trésorerie nette, endettement et capacité de remboursement.',
            self::Profitability => 'Rentabilités économique, financière et commerciale, leur évolution.',
            self::Cash => 'Ce qui a financé quoi : tableau de financement, flux de trésorerie.',
            self::Conclusion => 'Le diagnostic en quelques phrases et ce que vous recommandez.',
        };
    }
}
