<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\ExitNoticeKind;
use App\Enum\Payroll\PayrollBase;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The France Travail attestation (lot 13, § 2.3; step 13.3), pure: a reading of the frozen content of an accepted end of
 * contract, and of nothing else - no pay is calculated again, no fiche of the day is read. A month without a payslip is
 * said, never filled in.
 */
final readonly class FranceTravailAttestation
{
    /** The mention the screens and every page of the document carry. */
    public const string NOTICE = 'Simulation pédagogique, sans valeur';

    /**
     * @param list<array{month: \DateTimeImmutable, lines: list<string>}> $absences the months with one, the oldest first
     * @param list<FiledRow>                                             $ruptureSums
     * @param list<string>                                               $missing  a sentence for each run of months without a payslip
     */
    private function __construct(
        public FiledContractEnd $content,
        public int $window,
        public array $absences,
        public array $ruptureSums,
        public Money $ruptureTotal,
        public Money $salaryTotal,
        public array $missing,
        public bool $noticePaidNotWorked,
    ) {
    }

    public static function of(FiledContractEnd $content): self
    {
        $sums = $content->ruptureSums();

        return new self(
            $content,
            $content->age >= FiledContractEnd::SENIOR_AGE ? FiledContractEnd::MONTHS_FOR_SENIORS : FiledContractEnd::MONTHS,
            self::absences($content),
            $sums,
            Money::sum(array_map(static fn (FiledRow $row): Money => $row->amount, $sums)),
            $content->salaries(),
            self::missing($content),
            array_any($content->end->notice, static fn (FiledNotice $notice): bool => ExitNoticeKind::Waived === $notice->kind),
        );
    }

    /** @return list<array{month: \DateTimeImmutable, lines: list<string>}> */
    private static function absences(FiledContractEnd $content): array
    {
        $months = [];
        foreach ($content->months as $pay) {
            $lines = [];
            if (null !== $pay->sickLeave) {
                $lines[] = \sprintf('Arrêt maladie du %s au %s', FrenchFormat::date($pay->sickLeave->from), FrenchFormat::date($pay->sickLeave->to));
            }
            foreach ($pay->rows as $row) {
                // Hours taken off the salary: unpaid or sick. The days outside the contract are not an absence.
                if (PayrollBase::EnteredHours === $row->base && $row->gross && $row->amount->isNegative() && null !== $row->quantity) {
                    $lines[] = \sprintf('%s : %s', $row->label, FrenchFormat::hours(BigDecimal::of($row->quantity)->abs()));
                }
            }
            if ($pay->unpaidDays > 0) {
                $lines[] = \sprintf('%d %s sans aucun versement', $pay->unpaidDays, $pay->unpaidDays > 1 ? 'jours' : 'jour');
            }
            if ([] !== $lines) {
                $months[] = ['month' => $pay->month, 'lines' => $lines];
            }
        }

        return $months;
    }

    /**
     * Months before the first payslip reported are before the dossier; one that is missing further on is only not in it.
     *
     * @return list<string>
     */
    private static function missing(FiledContractEnd $content): array
    {
        $first = ($content->months[0] ?? null)?->month;

        return array_map(static fn (array $run): string => \sprintf(
            '%s, non repris : %s.',
            null === $first || $run['to'] < $first ? 'Mois antérieurs au dossier' : 'Mois sans bulletin dans le dossier',
            $run['from'] == $run['to'] ? FrenchFormat::period($run['from']) : \sprintf('de %s à %s', FrenchFormat::period($run['from']), FrenchFormat::period($run['to'])),
        ), $content->missing);
    }
}
