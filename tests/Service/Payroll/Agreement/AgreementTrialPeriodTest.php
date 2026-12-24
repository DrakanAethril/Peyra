<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\AgreementTrialPeriod;
use App\Service\Payroll\Agreement\Clause\TrialPeriodClause;
use App\Service\Regulatory\RegulatorySnapshot;
use PHPUnit\Framework\TestCase;

/**
 * The trial period of IDCC 3222, article 14 of the text of 19 January 2017 (Légifrance, read on 5 December 2026):
 * 2 months for the ouvriers and employés, 3 for the techniciens et agents de maîtrise, 4 for the cadres, each
 * renewable once for 1, 2 and 4 months at most. The durations below are counted by hand from the day of hire.
 */
final class AgreementTrialPeriodTest extends TestCase
{
    public function testTheProposalOfEachCategory(): void
    {
        $clause = self::clause();

        self::assertSame('2 mois, renouvelable une fois (1 mois au plus)', AgreementTrialPeriod::proposal($clause, 'workers'));
        self::assertSame('3 mois, renouvelable une fois (2 mois au plus)', AgreementTrialPeriod::proposal($clause, 'supervisors'));
        self::assertSame('4 mois, renouvelable une fois (4 mois au plus)', AgreementTrialPeriod::proposal($clause, 'executives'));
        self::assertNull(AgreementTrialPeriod::proposal($clause, 'nobody'));
        self::assertSame([1, 2, 4, null], [AgreementTrialPeriod::renewalMonths($clause, 'workers'), AgreementTrialPeriod::renewalMonths($clause, 'supervisors'), AgreementTrialPeriod::renewalMonths($clause, 'executives'), AgreementTrialPeriod::renewalMonths($clause, 'nobody')]);
    }

    public function testALongerPeriodThanTheCategoryAllowsIsRefused(): void
    {
        $clause = self::clause();
        $fault = static fn (string $category, string $written, string $hired = '2026-01-01'): ?string => AgreementTrialPeriod::fault($clause, $category, 'Ouvriers et employés', $written, new \DateTimeImmutable($hired));

        self::assertNull($fault('workers', '2 mois'));
        self::assertSame('La convention limite l’essai des ouvriers et employés à 2 mois, renouvelable une fois (1 mois au plus) ; cette durée le dépasse.', $fault('workers', '3 mois'));
        self::assertNull($fault('supervisors', '3 mois'), 'Three months is the TAM\'s own period.');
        self::assertNotNull($fault('executives', '5 mois'));
        self::assertNull($fault('executives', '4 mois'));
        // From 1 January: two months end on 1 March. 8 weeks end on 26 February, 9 on 5 March; 59 days on 1 March, 60 on 2 March.
        self::assertNull($fault('workers', '8 semaines'));
        self::assertNotNull($fault('workers', '9 semaines'));
        self::assertNull($fault('workers', '59 jours'));
        self::assertNotNull($fault('workers', '60 jours'));
        // From 31 January two months end on 31 March: 59 days end on 31 March (59 days after 31/01), 60 on 1 April.
        self::assertNull($fault('workers', '59 jours', '2026-01-31'));
        self::assertNotNull($fault('workers', '60 jours', '2026-01-31'));
    }

    public function testAnUnreadableDurationAsksForMonthsWeeksOrDays(): void
    {
        self::assertSame('Écrivez la durée en mois, en semaines ou en jours (2 mois) : la convention en fixe le plafond.', AgreementTrialPeriod::fault(self::clause(), 'workers', 'Ouvriers et employés', 'deux mois', new \DateTimeImmutable('2026-01-01')));
    }

    /**
     * IDCC 2216, art. 2 of the annexes (step 9E.4): employees two months never renewed, supervisors three and two more, executives four -
     * six by agreement - renewable once, eight in all.
     */
    public function testTheTrialOf2216(): void
    {
        $clause = self::clause('2216');
        $fault = static fn (string $category, string $label, string $written): ?string => AgreementTrialPeriod::fault($clause, $category, $label, $written, new \DateTimeImmutable('2026-03-02'));

        self::assertSame('2 mois, non renouvelable', AgreementTrialPeriod::proposal($clause, 'employees'));
        self::assertSame('3 mois, renouvelable une fois (2 mois au plus)', AgreementTrialPeriod::proposal($clause, 'supervisors'));
        self::assertSame('4 mois (6 au plus par accord particulier), renouvelable une fois (4 mois au plus)', AgreementTrialPeriod::proposal($clause, 'executives'));

        self::assertNull($fault('employees', 'Employés et ouvriers', '2 mois'));
        self::assertSame('La convention limite l’essai des employés et ouvriers à 2 mois, non renouvelable ; cette durée le dépasse.', $fault('employees', 'Employés et ouvriers', '4 mois'));
        self::assertSame('La convention ne prévoit pas de renouvellement de l’essai des employés et ouvriers : écrivez la durée seule.', $fault('employees', 'Employés et ouvriers', '2 mois, renouvelable une fois'));
        self::assertSame('La convention ne prévoit pas de renouvellement de l’essai des employés et ouvriers : écrivez la durée seule.', $fault('employees', 'Employés et ouvriers', '2 mois + 1 mois de renouvellement'));
        self::assertSame('Écrivez la durée seule (2 mois) : le contrat ajoute de lui-même le renouvellement que la convention permet.', $fault('supervisors', 'Agents de maîtrise', '3 mois renouvelable'));
        self::assertNull($fault('executives', 'Cadres', '6 mois'));
        self::assertSame('La convention limite l’essai des cadres à 4 mois (6 au plus par accord particulier), renouvelable une fois (4 mois au plus) ; cette durée le dépasse.', $fault('executives', 'Cadres', '7 mois'));

        $renewal = static fn (string $category, string $written): ?int => AgreementTrialPeriod::renewalMonths($clause, $category, null, null, $written);
        self::assertSame([null, 2, 4, 2], [$renewal('employees', '2 mois'), $renewal('supervisors', '3 mois'), $renewal('executives', '4 mois'), $renewal('executives', '6 mois')]);
    }

    private static function clause(string $idcc = '3222'): TrialPeriodClause
    {
        $definition = AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-'.$idcc.'.yaml'), 'idcc-'.$idcc.'.yaml');
        $now = new \DateTimeImmutable('2026-12-07 10:00');
        $date = new \DateTimeImmutable('2026-06-01');
        $inForce = [];
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($inForce[$value->key]) || $inForce[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $inForce[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), $now);
            }
        }

        return AgreementTerms::at(CollectiveAgreement::fromDefinition($definition, $now), new RegulatorySnapshot($date, $inForce))->trialPeriod()
            ?? throw new \LogicException('The trial period clause is in force.');
    }
}
