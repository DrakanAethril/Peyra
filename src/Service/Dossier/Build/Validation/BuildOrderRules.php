<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\LegalForm;
use App\Enum\Dossier\ProfitTaxRegime;
use App\Enum\Dossier\VatRegime;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;

/**
 * Family 2 of the validator (conception § 17.4.2): the order and the perimeter. The nature expected at this point of
 * the construction (`societe`, `ouverture`, `scenario`, then each month's `operations` and `paie`, then `missions`); a
 * period contiguous to the previous one of its nature, without overlap, inside the open exercise and up to the dossier's
 * date; the exercises (one open, the closed one just before it, 1 to 24 months each); the regulatory millésimes
 * installed; the perimeter of v1 (§ 17.8: a company at the corporate tax's real normal regime, VAT at the real normal
 * regime or the franchise, an agreement of the catalogue or none); the construction's limits (§ 17.7.7). Pure.
 */
final class BuildOrderRules
{
    public const int MAX_CHUNKS = 40;
    public const int MAX_OPERATIONS = 4000;
    public const int MAX_PRINTED = 400;
    public const int MAX_EMPLOYEES = 40;
    public const int MAX_ASSETS = 60;
    public const int MAX_MISSIONS = 12;
    public const int MAX_EXERCISE_MONTHS = 24;

    public static function check(BuildDocument $document, BuildIndex $index, BuildReferences $references): void
    {
        if ($references->received + 1 > self::MAX_CHUNKS) {
            throw self::limit('', \sprintf('La construction a déjà reçu %d morceaux (revenus compris) : %d au plus.', $references->received, self::MAX_CHUNKS), 'Termine cette construction, puis prolonge le modèle publié dans une construction nouvelle.');
        }
        self::expected($document->kind, $index);
        $record = $document->record;
        match ($document->kind) {
            BuildChunkKind::Company => self::company($record, $references),
            BuildChunkKind::Opening => self::opening($record, $index, $references),
            BuildChunkKind::Scenario => self::scenario($record, $index),
            BuildChunkKind::Operations => self::operations($record, $index),
            BuildChunkKind::Payroll => self::payroll($record, $index),
            BuildChunkKind::Missions => self::missions($record, $index),
        };
    }

    /**
     * Whether a copy can be prolonged (conception § 17.5.7): its company in the perimeter of v1, as a chunk `societe`
     * would be; its agreement of the catalogue; its date the end of a month, before the end of its exercise.
     *
     * @throws BuildFault the first reason it cannot
     */
    public static function prolongation(BuildBase $base, BuildReferences $references): void
    {
        self::company($base->company->record, $references);
        $agreement = $base->payroll['agreement'] ?? null;
        if (null !== $agreement && !isset($references->agreements[$agreement])) {
            throw new BuildFault(BuildRefusalCode::Agreement, 'payroll.agreement', \sprintf('La convention collective %s du modèle n’est pas au catalogue de Peyra.', $agreement), 'Prolonge un modèle sans convention, ou dont la convention est au catalogue.');
        }
        [, $end] = $base->exercise();
        if ($base->date >= $end) {
            throw new BuildFault(BuildRefusalCode::DossierDate, 'dossier_date', \sprintf('Le modèle est au %s, la fin de son exercice : il n’y a plus rien à prolonger.', self::day($base->date)), 'Ouvrir l’exercice suivant est un geste de mission (clôture), hors de la prolongation.');
        }
        if ($base->date != $base->date->modify('last day of this month')) {
            throw new BuildFault(BuildRefusalCode::DossierDate, 'dossier_date', \sprintf('Le modèle est au %s, au milieu d’un mois : une prolongation part de la fin d’un mois.', self::day($base->date)), 'Avance la date du modèle à la fin du mois (en la complétant), puis prolonge-le.');
        }
    }

    /**
     * What a construction waits for at this point, by nature of chunk: the sentence that says it (what a refusal
     * « out of order » reads, and what `dossier_get` tells the model). Empty when nothing more is received.
     *
     * @return array<string, string>
     */
    public static function awaited(BuildIndex $index): array
    {
        $allowed = [];
        if (!$index->has(BuildChunkKind::Company)) {
            $allowed[BuildChunkKind::Company->value] = 'le morceau `societe`, qui crée la construction';
        } elseif (!$index->has(BuildChunkKind::Opening)) {
            $allowed[BuildChunkKind::Opening->value] = 'le morceau `ouverture`';
        } elseif (!$index->has(BuildChunkKind::Scenario)) {
            $allowed[BuildChunkKind::Scenario->value] = 'le morceau `scenario`';
        } elseif (!$index->monthsDone()) {
            if ($index->operationsTo != $index->dossierDate) {
                $allowed[BuildChunkKind::Operations->value] = 'un morceau `operations` à partir du '.self::day(self::nextDay($index->operationsTo, $index));
            }
            $payrollEnd = $index->payrollEnd();
            if ($index->hasPayroll && null !== $payrollEnd && $payrollEnd >= $index->openStart && (null === $index->payrollTo || $index->payrollTo < $payrollEnd)) {
                $allowed[BuildChunkKind::Payroll->value] = 'un morceau `paie` à partir du '.self::day(self::nextDay($index->payrollTo, $index));
            }
        } else {
            $allowed[BuildChunkKind::Missions->value] = 'le morceau `missions` (facultatif), ou dossier_finish';
        }

        return $allowed;
    }

    /** The nature this point of the construction waits for; anything else is refused with what Peyra expects. */
    private static function expected(BuildChunkKind $kind, BuildIndex $index): void
    {
        if (null !== $index->base && \in_array($kind, [BuildChunkKind::Company, BuildChunkKind::Opening], true)) {
            throw new BuildFault(BuildRefusalCode::OutOfOrder, 'chunk', \sprintf('Cette construction prolonge un modèle : sa société et son ouverture sont celles du modèle, à sa date du %s. Un morceau `%s` n’y est pas reçu.', self::day($index->base->date), $kind->value), 'Envoie le morceau `scenario` de la période ajoutée (avec `dossier_date`), puis les mois qui suivent la date du modèle, enfin `missions`.');
        }
        $allowed = self::awaited($index);
        if (isset($allowed[$kind->value])) {
            return;
        }
        if (BuildChunkKind::Payroll === $kind && $index->has(BuildChunkKind::Opening) && !$index->hasPayroll) {
            throw new BuildFault(BuildRefusalCode::NoPayroll, 'chunk', 'Le dossier n’a pas de paie : l’ouverture ne porte pas `payroll`.', 'Sans salariés, n’envoie pas de morceau `paie` ; pour en avoir, il faut revenir avant l’ouverture et y mettre `payroll`.');
        }

        throw new BuildFault(BuildRefusalCode::OutOfOrder, 'chunk', \sprintf('Un morceau `%s` n’est pas attendu maintenant. Peyra attend %s.', $kind->value, implode(', ou ', $allowed)), 'Envoie les morceaux dans l’ordre : societe, ouverture, scenario, puis chaque mois (operations et paie), enfin missions ; dossier_get (vue `summary`) dit ce qui est attendu.');
    }

    private static function company(BuildRecord $record, BuildReferences $references): void
    {
        $company = $record->record('company');
        $form = LegalForm::from($company->text('legal_form'));
        if (\in_array($form, [LegalForm::Ei, LegalForm::Association], true)) {
            throw new BuildFault(BuildRefusalCode::LegalForm, 'company.legal_form', \sprintf('« %s » est hors du périmètre : Peyra construit des sociétés soumises à l’IS.', $form->value), 'Choisis une forme de société : sarl, eurl, sas, sasu, sa ou snc.');
        }
        if (ProfitTaxRegime::CorporateRealNormal->value !== $company->text('profit_tax_regime')) {
            throw new BuildFault(BuildRefusalCode::TaxRegime, 'company.profit_tax_regime', \sprintf('Le régime « %s » est hors du périmètre : seul l’IS au réel normal se construit.', $company->text('profit_tax_regime')), 'Écris "is_real_normal".');
        }
        if (VatRegime::RealSimplified->value === $company->text('vat_regime')) {
            throw new BuildFault(BuildRefusalCode::VatRegime, 'company.vat_regime', 'Le régime simplifié de TVA est hors du périmètre.', 'Choisis real_normal_monthly, real_normal_quarterly ou franchise.');
        }

        $open = null;
        $closed = [];
        foreach ($record->records('exercises') as $i => $exercise) {
            $start = $exercise->date('start');
            $end = $exercise->date('end');
            if ($end < $start || $end >= $start->modify('+'.self::MAX_EXERCISE_MONTHS.' months') || $end < $start->modify('+1 month -1 day')) {
                throw self::exercises('exercises['.$i.']', \sprintf('L’exercice %s va du %s au %s : un exercice dure d’un à %d mois.', $exercise->text('code'), self::day($start), self::day($end), self::MAX_EXERCISE_MONTHS));
            }
            if ($exercise->bool('closed')) {
                $closed[$i] = $exercise;
            } elseif (null !== $open) {
                throw self::exercises('exercises['.$i.'].closed', 'Deux exercices sont ouverts : un seul l’est, celui du dossier.');
            } else {
                $open = $exercise;
            }
        }
        if (null === $open) {
            throw self::exercises('exercises', 'Aucun exercice n’est ouvert (`closed: false`) : c’est celui du dossier.');
        }
        $start = $open->date('start');
        $end = $open->date('end');
        foreach ($closed as $i => $exercise) {
            if ($exercise->date('end')->modify('+1 day') != $start) {
                throw self::exercises('exercises['.$i.'].end', \sprintf('L’exercice clos finit le %s : il doit finir la veille de l’exercice ouvert, le %s.', self::day($exercise->date('end')), self::day($start->modify('-1 day'))));
            }
        }
        $date = $record->date('dossier_date');
        if ($date < $start || $date > $end) {
            throw new BuildFault(BuildRefusalCode::DossierDate, 'dossier_date', \sprintf('La date du dossier, %s, est hors de l’exercice ouvert (%s au %s).', self::day($date), self::day($start), self::day($end)), 'Choisis une date du dossier dans l’exercice ouvert.');
        }
        $years = range((int) $start->modify('-1 day')->format('Y'), (int) $end->format('Y'));
        foreach ($years as $year) {
            if (!\in_array($year, $references->millesimes, true)) {
                throw new BuildFault(BuildRefusalCode::RegulatoryYear, 'exercises', \sprintf('Peyra n’a pas les valeurs réglementaires de %d.', $year), \sprintf('Choisis des exercices dans les millésimes installés : %s.', implode(', ', $references->millesimes)));
            }
        }
    }

    private static function opening(BuildRecord $record, BuildIndex $index, BuildReferences $references): void
    {
        $start = self::start($index);
        $payroll = $record->optionalRecord('payroll');
        $agreement = $payroll?->optionalText('agreement');
        if (null !== $agreement && !isset($references->agreements[$agreement])) {
            throw new BuildFault(BuildRefusalCode::Agreement, 'payroll.agreement', \sprintf('La convention collective %s n’est pas au catalogue de Peyra.', $agreement), \sprintf('Choisis une convention du catalogue (%s), ou aucune.', implode(', ', array_map('strval', array_keys($references->agreements)))));
        }
        $employees = $record->records('employees');
        $months = $record->records('payroll_months');
        if (null === $payroll && ([] !== $employees || [] !== $months)) {
            throw new BuildFault(BuildRefusalCode::NoPayroll, [] !== $employees ? 'employees' : 'payroll_months', 'Des salariés sans paramètres de paie : `payroll` manque.', 'Ajoute `payroll` (établissement, organismes), ou retire les salariés.');
        }
        if (\count($employees) > self::MAX_EMPLOYEES) {
            throw self::limit('employees', \sprintf('%d salariés : %d au plus dans une construction.', \count($employees), self::MAX_EMPLOYEES), 'Garde quarante salariés au plus.');
        }
        if (\count($record->records('fixed_assets')) > self::MAX_ASSETS) {
            throw self::limit('fixed_assets', \sprintf('%d immobilisations : %d au plus dans une construction.', \count($record->records('fixed_assets')), self::MAX_ASSETS), 'Regroupe les immobilisations.');
        }

        $before = static function (\DateTimeImmutable $day, string $path, string $what) use ($start): void {
            if ($day >= $start) {
                throw new BuildFault(BuildRefusalCode::OpeningDate, $path, \sprintf('%s est daté du %s, après l’ouverture du %s.', $what, self::day($day), self::day($start)), 'L’ouverture ne porte que ce qui existe avant le premier jour de l’exercice ; ce qui arrive ensuite va dans un morceau `operations` ou `paie`.');
            }
        };
        foreach ($record->records('fixed_assets') as $i => $asset) {
            $before($asset->date('in_service_on'), 'fixed_assets['.$i.'].in_service_on', 'L’immobilisation '.$asset->text('code'));
        }
        foreach ($record->records('loans') as $i => $loan) {
            $before($loan->date('released_on'), 'loans['.$i.'].released_on', 'L’emprunt '.$loan->text('code'));
        }
        foreach ($record->records('open_invoices') as $i => $invoice) {
            $before($invoice->date('date'), 'open_invoices['.$i.'].date', 'La facture '.$invoice->text('number'));
        }
        foreach ($employees as $i => $employee) {
            $before($employee->record('contract')->date('hired_on'), 'employees['.$i.'].contract.hired_on', 'L’embauche de '.$employee->text('number'));
        }
        $seen = [];
        foreach ($months as $i => $month) {
            $before($month->date('month'), 'payroll_months['.$i.'].month', 'Le mois de paie '.$month->date('month')->format('Y-m'));
            $seen[] = $month->date('month')->format('Y-m');
        }
        $last = $start->modify('first day of previous month')->format('Y-m');
        if ([] !== $employees && !\in_array($last, $seen, true)) {
            throw new BuildFault(BuildRefusalCode::PayrollMonths, 'payroll_months', \sprintf('Le mois de paie %s, qui précède l’ouverture, manque : Peyra en tire les cumuls et les dettes sociales d’ouverture.', $last), \sprintf('Ajoute à `payroll_months` le mois %s (et, au mieux, les autres mois de l’exercice précédent).', $last));
        }
    }

    private static function scenario(BuildRecord $record, BuildIndex $index): void
    {
        $start = self::start($index);
        $end = $index->openEnd ?? $start;
        $given = $record->optionalDate('dossier_date');
        $base = $index->base;
        if (null === $base && null !== $given) {
            throw new BuildFault(BuildRefusalCode::DossierDate, 'dossier_date', 'La date du dossier est celle du morceau `societe` : le scénario n’en donne une que pour prolonger un modèle.', 'Retire `dossier_date` du scénario.');
        }
        if (null !== $base) {
            if (null === $given) {
                throw new BuildFault(BuildRefusalCode::DossierDate, 'dossier_date', \sprintf('Le scénario d’une prolongation donne la date où le modèle arrive : `dossier_date` manque (le modèle est au %s).', self::day($base->date)), \sprintf('Donne `dossier_date`, après le %s et au plus tard le %s, fin de l’exercice.', self::day($base->date), self::day($end)));
            }
            if ($given <= $base->date || $given > $end) {
                throw new BuildFault(BuildRefusalCode::DossierDate, 'dossier_date', \sprintf('La prolongation va du %s, date du modèle, à la fin de l’exercice, le %s : le %s est hors de cette période.', self::day($base->date), self::day($end), self::day($given)), 'Choisis une date après celle du modèle ; ouvrir l’exercice suivant n’est pas une prolongation.');
            }
            // The scenario describes the period added: its targets and events come after the template's date.
            foreach ($record->records('targets') as $i => $target) {
                if ($target->date('month') <= $base->date) {
                    throw new BuildFault(BuildRefusalCode::OutsidePeriod, 'targets['.$i.'].month', \sprintf('Le mois %s est déjà dans le modèle prolongé, qui va jusqu’au %s.', $target->date('month')->format('Y-m'), self::day($base->date)), 'Ne vise que les mois que la prolongation ajoute.');
                }
            }
            foreach ($record->records('events') as $i => $event) {
                if ($event->date('date') <= $base->date) {
                    throw new BuildFault(BuildRefusalCode::OutsidePeriod, 'events['.$i.'].date', \sprintf('Le %s est déjà dans le modèle prolongé, qui va jusqu’au %s.', self::day($event->date('date')), self::day($base->date)), 'Ne raconte que la période que la prolongation ajoute.');
                }
            }
            // A statement the template leaves to reconcile stays so: the prolongation reconciles nothing before it.
            $unreconciled = $record->optionalRecord('end_state')?->optionalDate('unreconciled_from');
            if (null !== $base->openStatementEnd && (null === $unreconciled || $unreconciled > $base->openStatementEnd)) {
                throw new BuildFault(BuildRefusalCode::UnbookedReconciled, 'end_state.unreconciled_from', \sprintf('Le modèle laisse à rapprocher son relevé qui finit le %s : la prolongation le laisse ainsi, et ne rapproche pas les relevés qui suivent.', self::day($base->openStatementEnd)), \sprintf('Donne `end_state.unreconciled_from` au plus tard le %s.', self::day($base->openStatementEnd)));
            }
        }
        $date = $given ?? $index->dossierDate ?? $start;
        $inside = static function (\DateTimeImmutable $day, string $path, bool $month) use ($start, $end): void {
            $first = $month ? $start->modify('first day of this month') : $start;
            if ($day < $first || $day > $end) {
                throw new BuildFault(BuildRefusalCode::OutsideExercise, $path, \sprintf('%s est hors de l’exercice du dossier (%s au %s).', $month ? 'Le mois '.$day->format('Y-m') : 'Le '.self::day($day), self::day($start), self::day($end)), 'Le scénario décrit l’exercice ouvert du dossier.');
            }
        };
        foreach ($record->records('targets') as $i => $target) {
            $inside($target->date('month'), 'targets['.$i.'].month', true);
        }
        foreach ($record->records('events') as $i => $event) {
            $inside($event->date('date'), 'events['.$i.'].date', false);
        }
        $state = $record->optionalRecord('end_state');
        $until = static function (\DateTimeImmutable $day, string $path, bool $month) use ($inside, $date): void {
            $inside($day, $path, $month);
            if ($day > ($month ? $date->modify('first day of this month') : $date)) {
                throw new BuildFault(BuildRefusalCode::BeyondDossierDate, $path, \sprintf('L’état de fin décrit le dossier à sa date, le %s : %s la dépasse.', self::day($date), $month ? $day->format('Y-m') : self::day($day)), 'Choisis un jour ou un mois jusqu’à la date du dossier.');
            }
        };
        foreach (['brouillard_from', 'unreconciled_from'] as $key) {
            $day = $state?->optionalDate($key);
            if (null !== $day) {
                $until($day, 'end_state.'.$key, false);
            }
        }
        // A list of months has no getter of its own: its raw texts are read, the shape having checked each one.
        $left = $state?->raw()['vat_left'] ?? [];
        foreach (\is_array($left) ? $left : [] as $i => $month) {
            $day = \is_string($month) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $month.'-01') : false;
            if (false !== $day) {
                $until($day, 'end_state.vat_left['.$i.']', true);
            }
        }
    }

    private static function operations(BuildRecord $record, BuildIndex $index): void
    {
        [$from, $to] = self::period($record, $index, $index->operationsTo, false);
        foreach ($record->records('operations') as $i => $operation) {
            self::within($operation->date('date'), $from, $to, 'operations['.$i.'].date');
            // A line left to the statement has no entry to point: the statements are reconciled only before it.
            if ('bank' === $operation->text('kind') && $operation->has('booked') && !$operation->bool('booked') && (null === $index->unreconciledFrom || $operation->date('date') < $index->unreconciledFrom)) {
                throw new BuildFault(BuildRefusalCode::UnbookedReconciled, 'operations['.$i.'].booked', \sprintf('La ligne de banque du %s reste au relevé, à saisir par l’étudiant, mais le relevé est rapproché %s.', self::day($operation->date('date')), null === $index->unreconciledFrom ? 'jusqu’à la date du dossier' : 'jusqu’au '.self::day($index->unreconciledFrom->modify('-1 day'))), 'Donne `end_state.unreconciled_from` (scénario) au plus tard à la date de cette ligne, ou retire `"booked": false`.');
            }
        }
        $count = $index->operationCount + \count($record->records('operations'));
        if ($count > self::MAX_OPERATIONS) {
            throw self::limit('operations', \sprintf('La construction compterait %d opérations : %d au plus.', $count, self::MAX_OPERATIONS), 'Allège les mois : une construction tient une année d’une petite entreprise.');
        }
        $printed = $index->printed;
        $assets = \count($index->assets);
        foreach ($record->records('operations') as $operation) {
            $kind = $operation->text('kind');
            if (\in_array($kind, ['sale', 'sale_credit'], true) || (\in_array($kind, ['purchase', 'purchase_credit', 'asset'], true) && $operation->bool('paper'))) {
                ++$printed;
            }
            if ('asset' === $kind) {
                ++$assets;
            }
        }
        if ($printed > self::MAX_PRINTED) {
            throw self::limit('operations', \sprintf('La construction imprimerait %d pièces (factures de vente et achats `paper`) : %d au plus.', $printed, self::MAX_PRINTED), 'Mets `paper` sur les seules factures d’achat que les étudiants traiteront.');
        }
        if ($assets > self::MAX_ASSETS) {
            throw self::limit('operations', \sprintf('La construction compterait %d immobilisations : %d au plus.', $assets, self::MAX_ASSETS), 'Regroupe les immobilisations.');
        }
    }

    private static function payroll(BuildRecord $record, BuildIndex $index): void
    {
        [$from, $to] = self::period($record, $index, $index->payrollTo, true);
        $expected = [];
        for ($month = $from->modify('first day of this month'); $month <= $to; $month = $month->modify('+1 month')) {
            $expected[] = $month->format('Y-m');
        }
        $months = array_map(static fn (BuildRecord $month): string => $month->date('month')->format('Y-m'), $record->records('months'));
        if ($months !== $expected) {
            throw new BuildFault(BuildRefusalCode::PayrollMonths, 'months', \sprintf('Les mois de paie (%s) ne sont pas ceux de la période (%s).', implode(', ', $months), implode(', ', $expected)), 'Un élément de `months` par mois de la période, dans l’ordre.');
        }
        foreach ($record->records('hires') as $i => $hire) {
            self::within($hire->record('contract')->date('hired_on'), $from, $to, 'hires['.$i.'].contract.hired_on');
        }
        foreach ($record->records('terms') as $i => $terms) {
            self::within($terms->date('from'), $from, $to, 'terms['.$i.'].from');
        }
        foreach ($record->records('exits') as $i => $exit) {
            self::within($exit->date('exit_on'), $from, $to, 'exits['.$i.'].exit_on');
        }
        $employees = \count($index->employees) + \count($record->records('hires'));
        if ($employees > self::MAX_EMPLOYEES) {
            throw self::limit('hires', \sprintf('La construction compterait %d salariés : %d au plus.', $employees, self::MAX_EMPLOYEES), 'Garde quarante salariés au plus.');
        }
    }

    private static function missions(BuildRecord $record, BuildIndex $index): void
    {
        $count = \count($index->missions) + \count($record->records('missions'));
        if ($count > self::MAX_MISSIONS) {
            throw self::limit('missions', \sprintf('La construction compterait %d missions : %d au plus.', $count, self::MAX_MISSIONS), 'Garde douze missions au plus ; d’autres s’ajoutent au modèle publié.');
        }
    }

    /**
     * The period of a chunk `operations` or `paie`: from the day after the previous one of its nature (the exercise's
     * first day for the first), not reversed, up to the dossier's date, ending a month (or, for operations, on the
     * dossier's date).
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private static function period(BuildRecord $record, BuildIndex $index, ?\DateTimeImmutable $previous, bool $payroll): array
    {
        $period = $record->record('period');
        $from = $period->date('from');
        $to = $period->date('to');
        $expected = self::nextDay($previous, $index);
        if ($from != $expected) {
            throw new BuildFault(BuildRefusalCode::PeriodStart, 'period.from', \sprintf('La période commence le %s ; Peyra attend la suite du morceau précédent, le %s.', self::day($from), self::day($expected)), 'Les périodes se suivent sans trou ni chevauchement : commence au '.self::day($expected).'.');
        }
        if ($to < $from) {
            throw new BuildFault(BuildRefusalCode::PeriodReversed, 'period.to', \sprintf('La période finit le %s, avant de commencer le %s.', self::day($to), self::day($from)), 'Écris le premier jour dans `from`, le dernier dans `to`.');
        }
        $date = $index->dossierDate ?? $to;
        $limit = $payroll ? ($index->payrollEnd() ?? $date) : $date;
        if ($to > $limit) {
            throw new BuildFault(BuildRefusalCode::BeyondDossierDate, 'period.to', $payroll ? \sprintf('La paie va jusqu’au %s : un mois de paie se fait quand il est fini, le dernier avant la date du dossier (%s) finit le %s.', self::day($to), self::day($date), self::day($limit)) : \sprintf('La période va jusqu’au %s, après la date du dossier, le %s.', self::day($to), self::day($date)), 'Arrête la période à la date du dossier ; seules les pièces des missions la dépassent.');
        }
        if ($to != $to->modify('last day of this month') && ($payroll || $to != $date)) {
            throw new BuildFault(BuildRefusalCode::PeriodEnd, 'period.to', \sprintf('La période finit le %s, au milieu d’un mois.', self::day($to)), $payroll ? 'Une période de paie finit le dernier jour d’un mois.' : 'Une période finit le dernier jour d’un mois, ou à la date du dossier.');
        }

        return [$from, $to];
    }

    private static function within(\DateTimeImmutable $day, \DateTimeImmutable $from, \DateTimeImmutable $to, string $path): void
    {
        if ($day < $from || $day > $to) {
            throw new BuildFault(BuildRefusalCode::OutsidePeriod, $path, \sprintf('Le %s est hors de la période du morceau (%s au %s).', self::day($day), self::day($from), self::day($to)), 'Mets ce fait dans le morceau de sa période.');
        }
    }

    private static function nextDay(?\DateTimeImmutable $previous, BuildIndex $index): \DateTimeImmutable
    {
        return null === $previous ? self::start($index) : $previous->modify('+1 day');
    }

    private static function start(BuildIndex $index): \DateTimeImmutable
    {
        return $index->openStart ?? throw new \LogicException('The company is accepted before any other chunk.');
    }

    private static function exercises(string $path, string $message): BuildFault
    {
        return new BuildFault(BuildRefusalCode::Exercises, $path, $message, 'Donne l’exercice du dossier (`closed: false`) et, au besoin, l’exercice précédent clos qui finit la veille ; chacun d’un à vingt-quatre mois.');
    }

    private static function limit(string $path, string $message, string $fix): BuildFault
    {
        return new BuildFault(BuildRefusalCode::BuildLimit, $path, $message, $fix);
    }

    private static function day(\DateTimeImmutable $day): string
    {
        return $day->format('d/m/Y');
    }
}
