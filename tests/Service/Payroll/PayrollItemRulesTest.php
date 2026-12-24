<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\PayrollBody;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollCeiling;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Enum\Payroll\PayslipLine;
use App\Service\Payroll\Plan\PayrollItemDraft;
use App\Service\Payroll\Plan\PayrollItemRules;
use PHPUnit\Framework\TestCase;

/** What makes a rubrique of the plan de paie (lot 4, step 4.1), field by field, written by hand from the rules. */
final class PayrollItemRulesTest extends TestCase
{
    private PayrollBody $urssaf;

    protected function setUp(): void
    {
        $dossier = (new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor();
        $this->urssaf = new PayrollBody($dossier, \App\Enum\Payroll\PayrollBodyKind::Urssaf, 'Urssaf', '');
    }

    public function testACappedContributionWithBothSides(): void
    {
        $draft = $this->contribution();
        $spec = PayrollItemRules::check($draft, $this->urssaf);

        self::assertNotNull($spec, implode(' ', $draft->errors));
        self::assertSame('2200', $spec->code);
        self::assertSame(2200, $spec->sortOrder, 'Without an order, the code’s number.');
        self::assertSame(PayrollCeiling::Tranche1, $spec->ceiling);
        self::assertSame('social.contrib.old_age_capped', $spec->employeeRate->getReferenceKey());
        self::assertSame(['employee_rate'], $spec->employeeRate->pathSegments());
        self::assertSame(PayslipLine::SocialSecurityCapped, $spec->line);
    }

    public function testAPathIntoAListReadsItsPositionAsANumber(): void
    {
        $draft = $this->contribution();
        $draft->employeePath = '0.employee_rate';

        self::assertSame([0, 'employee_rate'], PayrollItemRules::check($draft, $this->urssaf)?->employeeRate->pathSegments());
    }

    public function testADossierRateIsAnExactPercent(): void
    {
        $draft = $this->contribution();
        [$draft->employerSource, $draft->employerKey, $draft->employerPath, $draft->employerValue] = ['fixed', '', '', '1,50'];

        self::assertSame('1.5', PayrollItemRules::check($draft, $this->urssaf)?->employerRate->getPercent());

        $draft->employerValue = '120';
        self::assertNull(PayrollItemRules::check($draft, $this->urssaf));
        self::assertSame('Un taux est compris entre 0 et 100 %.', $draft->error('employerValue'));

        $draft->employerValue = '0,01625';
        self::assertNull(PayrollItemRules::check($draft, $this->urssaf));
        self::assertSame('Un taux a quatre décimales au plus (0,0160).', $draft->error('employerValue'));
    }

    public function testAFlatContributionIsAnAmountOnEachSide(): void
    {
        $draft = $this->contribution();
        $draft->base = PayrollBase::Flat->value;
        $draft->ceiling = 'none';
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath, $draft->employeeValue] = ['amount', '', '', '28,00'];
        [$draft->employerSource, $draft->employerKey, $draft->employerPath, $draft->employerValue] = ['amount', '', '', '28,00'];

        $spec = PayrollItemRules::check($draft, $this->urssaf);
        self::assertSame(2800, $spec?->employeeRate->getAmount()?->cents);

        $draft->employerSource = 'regulatory';
        self::assertNull(PayrollItemRules::check($draft, $this->urssaf));
        self::assertNotNull($draft->error('employerSource'), 'A flat contribution has no regulatory rate.');
    }

    public function testAContributionNeedsARateItsBodyAndItsLine(): void
    {
        $draft = $this->contribution();
        [$draft->employeeSource, $draft->employerSource] = ['none', 'none'];
        $draft->line = '';

        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Une cotisation a un taux salarial, un taux patronal ou les deux.', $draft->error('employeeSource'));
        self::assertSame('Indiquez l’organisme à qui la cotisation est versée.', $draft->error('body'));
        self::assertSame('Indiquez la ligne du bulletin clarifié qui regroupe la cotisation.', $draft->error('line'));
    }

    public function testOnlyTheGrossSalaryTakesACeiling(): void
    {
        $draft = $this->contribution();
        $draft->base = PayrollBase::CsgBase->value;

        self::assertNull(PayrollItemRules::check($draft, $this->urssaf));
        self::assertSame('Seul le salaire brut se plafonne : choisissez « Sans plafond ».', $draft->error('ceiling'));
    }

    public function testAGrossElementHasNoEmployerSideNorBody(): void
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1100', 'Heures supplémentaires à 25 %', PayrollItemKind::Gross->value, PayrollBase::EnteredHours->value];
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath] = [PayrollRateSource::HourlyRateWithPremium->value, 'social.overtime.premium', 'hours_36_to_43'];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));

        [$draft->employerSource, $draft->employerKey, $draft->employerPath] = ['regulatory', 'social.contrib.csa', 'employer_rate'];
        $draft->line = PayslipLine::Family->value;
        self::assertNull(PayrollItemRules::check($draft, $this->urssaf));
        self::assertSame('Seule une cotisation a une part patronale.', $draft->error('employerSource'));
        self::assertSame('Seule une cotisation est versée à un organisme.', $draft->error('body'));
        self::assertSame('Seule une cotisation figure sur une ligne du bulletin clarifié.', $draft->error('line'));
    }

    public function testThePaidLeavePayNamesItsTenth(): void
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1310', 'Indemnité de congés payés', PayrollItemKind::Gross->value, PayrollBase::PaidLeavePay->value];
        $draft->employeeSource = PayrollRateSource::HourlyRate->value;
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertNotNull($draft->error('employeeSource'), 'The pay of the leave is a tenth, not an hourly rate.');

        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath] = [PayrollRateSource::Regulatory->value, 'social.paid_leave.pay', 'tenth_of_reference_pay'];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));

        [$draft->code, $draft->base, $draft->subtracts, $draft->employeeSource] = ['1300', PayrollBase::PaidLeaveHours->value, true, PayrollRateSource::HourlyRate->value];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));
    }

    /** Step 4.3d: the days outside the contract carry their own rate (salary ÷ days), the sick pay a percent of the salary kept. */
    public function testTheMonthOutsideTheContractAndTheSickPay(): void
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base, $draft->subtracts] = ['1230', 'Absence entrée ou sortie en cours de mois', PayrollItemKind::Gross->value, PayrollBase::EntryExitDays->value, true];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));
        $draft->employeeSource = PayrollRateSource::HourlyRate->value;
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertNotNull($draft->error('employeeSource'), 'The days outside the contract are counted at the salary over the days of the month.');

        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1220', 'Maintien de salaire maladie', PayrollItemKind::Gross->value, PayrollBase::SickPay->value];
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Une rubrique sur « maintien maladie : heures, ijss déduites » a son taux.', $draft->error('employeeSource'));
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath] = [PayrollRateSource::Regulatory->value, 'social.sick_pay.employer_complement', 'first_period_rate'];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));
    }

    public function testHoursNeedTheirRateAndAnEnteredAmountNone(): void
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1200', 'Absence non rémunérée', PayrollItemKind::Gross->value, PayrollBase::EnteredHours->value];
        $draft->subtracts = true;
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Une rubrique sur « heures du mois » a son taux.', $draft->error('employeeSource'));

        $draft->employeeSource = PayrollRateSource::HourlyRate->value;
        self::assertTrue(PayrollItemRules::check($draft, null)?->subtracts);

        [$draft->base, $draft->employeeSource] = [PayrollBase::EnteredAmount->value, PayrollRateSource::Fixed->value];
        $draft->employeeValue = '10';
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertNotNull($draft->error('employeeSource'), 'An amount entered in the month takes no rate.');
    }

    public function testADeductionNeitherSubtractsNorStandsOnTheGross(): void
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['4200', 'Prélèvement à la source', PayrollItemKind::Deduction->value, PayrollBase::Gross->value];
        $draft->subtracts = true;

        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Une rubrique « retenue » ne repose pas sur « salaire brut ».', $draft->error('base'));
        self::assertNotNull($draft->error('subtracts'));

        [$draft->base, $draft->subtracts, $draft->employeeSource] = [PayrollBase::NetTaxable->value, false, PayrollRateSource::WithholdingRate->value];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));
    }

    public function testOnlyAGrossElementThatAddsIsABenefitInKind(): void
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1400', 'Avantage en nature véhicule', PayrollItemKind::Gross->value, PayrollBase::EnteredAmount->value];
        $draft->benefitInKind = true;
        self::assertTrue(PayrollItemRules::check($draft, null)?->benefitInKind);

        $draft->subtracts = true;
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertNotNull($draft->error('benefitInKind'), 'An absence is not received in kind.');

        [$draft->code, $draft->kind, $draft->subtracts] = ['4100', PayrollItemKind::Deduction->value, false];
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Seul un élément de brut qui s’ajoute au salaire est un avantage en nature.', $draft->error('benefitInKind'));
    }

    public function testCodeKeyAndPathAreWrittenAsSaid(): void
    {
        $draft = $this->contribution();
        [$draft->code, $draft->employeeKey, $draft->employerKey, $draft->employerPath] = ['220', 'fiscal.vat.rates', 'social contrib', 'Employer-Rate'];

        self::assertNull(PayrollItemRules::check($draft, $this->urssaf));
        self::assertSame('Un code de rubrique compte quatre chiffres (2200).', $draft->error('code'));
        self::assertSame('Une clé de valeur sociale s’écrit social.nom (social.contrib.health).', $draft->error('employeeKey'));
        self::assertNotNull($draft->error('employerKey'));
        self::assertNotNull($draft->error('employerPath'));
    }

    public function testAConventionalRubriqueReadsTheClauseOfItsBase(): void
    {
        // Step 9A.6: the seniority bonus of the agreement, its key the clause's type, no path, no employer side.
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1015', 'Prime d’ancienneté conventionnelle', PayrollItemKind::Gross->value, PayrollBase::AgreementSeniority->value];
        [$draft->employeeSource, $draft->employeeKey] = [PayrollRateSource::Agreement->value, 'seniority_bonus'];

        $spec = PayrollItemRules::check($draft, null);
        self::assertNotNull($spec, implode(' ', $draft->errors));
        self::assertSame([PayrollRateSource::Agreement, 'seniority_bonus', []], [$spec->employeeRate->getSource(), $spec->employeeRate->getReferenceKey(), $spec->employeeRate->pathSegments()]);

        $draft->employeeKey = '';
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Indiquez la clause de la convention (seniority_bonus).', $draft->error('employeeKey'));

        $draft->employeeKey = 'social.contrib.health';
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('La clé d’une clause de convention est son type (seniority_bonus).', $draft->error('employeeKey'));

        $draft->employeeKey = 'holiday_bonus';
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Une rubrique sur « prime d’ancienneté conventionnelle » lit la clause seniority_bonus.', $draft->error('employeeKey'));

        // The agreement is read by its own base only: an entered amount does not take it.
        [$draft->base, $draft->employeeKey] = [PayrollBase::EnteredAmount->value, 'seniority_bonus'];
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertNotNull($draft->error('employeeSource'));
    }

    public function testTheHolidayBonusAndThePublicHolidayReadTheirClauses(): void
    {
        // Step 9A.7: the holiday bonus on its own base, the premium of a public holiday worked on hours entered.
        $bonus = new PayrollItemDraft();
        [$bonus->code, $bonus->label, $bonus->kind, $bonus->base] = ['1350', 'Prime de vacances', PayrollItemKind::Gross->value, PayrollBase::HolidayBonus->value];
        [$bonus->employeeSource, $bonus->employeeKey] = [PayrollRateSource::Agreement->value, 'holiday_bonus'];
        self::assertNotNull(PayrollItemRules::check($bonus, null), implode(' ', $bonus->errors));
        $bonus->employeeSource = PayrollRateSource::Regulatory->value;
        self::assertNull(PayrollItemRules::check($bonus, null));
        self::assertNotNull($bonus->error('employeeSource'));

        $holiday = new PayrollItemDraft();
        [$holiday->code, $holiday->label, $holiday->kind, $holiday->base] = ['1150', 'Majoration jour férié travaillé', PayrollItemKind::Gross->value, PayrollBase::EnteredHours->value];
        [$holiday->employeeSource, $holiday->employeeKey] = [PayrollRateSource::Agreement->value, 'public_holidays'];
        self::assertNotNull(PayrollItemRules::check($holiday, null), implode(' ', $holiday->errors));
        $holiday->employeeKey = 'holiday_bonus';
        self::assertNull(PayrollItemRules::check($holiday, null));
        self::assertSame('Une rubrique sur « heures du mois » lit la clause public_holidays ou overtime_bands.', $holiday->error('employeeKey'));
    }

    public function testTheMealsOfAnAgreementAreANumberAtItsValue(): void
    {
        // Step 9D.3: 1411 the benefit in kind, no path; 1420 the indemnity, named by its path.
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base, $draft->benefitInKind] = ['1411', 'Avantage en nature nourriture', PayrollItemKind::Gross->value, PayrollBase::EnteredCount->value, true];
        [$draft->employeeSource, $draft->employeeKey] = [PayrollRateSource::Agreement->value, 'meal_benefit'];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));

        [$draft->code, $draft->benefitInKind, $draft->employeePath] = ['1420', false, 'compensatory_indemnity'];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));

        $draft->employeePath = 'indemnity';
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('La nourriture n’a pas de chemin pour l’avantage en nature, compensatory_indemnity pour l’indemnité.', $draft->error('employeePath'));

        [$draft->employeePath, $draft->employeeKey] = ['', 'overtime_bands'];
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertNotNull($draft->error('employeeKey'));
    }

    public function testTheConventionalSickPayNamesItsPeriod(): void
    {
        // Step 9A.9a: 1221 and 1226 read the clause sick_pay, their path the period (first_period, second_period).
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base] = ['1221', 'Maintien conventionnel maladie, première période', PayrollItemKind::Gross->value, PayrollBase::SickPay->value];
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath] = [PayrollRateSource::Agreement->value, 'sick_pay', 'first_period'];
        $spec = PayrollItemRules::check($draft, null);
        self::assertNotNull($spec, implode(' ', $draft->errors));
        self::assertSame(['sick_pay', 'first_period'], [$spec->employeeRate->getReferenceKey(), $spec->employeeRate->getReferencePath()]);

        $draft->employeePath = 'third_period';
        self::assertNull(PayrollItemRules::check($draft, null));
        self::assertSame('Un maintien conventionnel nomme sa période : first_period ou second_period.', $draft->error('employeePath'));

        // The law's sick pay keeps its regulatory rate.
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath] = [PayrollRateSource::Regulatory->value, 'social.sick_pay.employer_complement', 'first_period_rate'];
        self::assertNotNull(PayrollItemRules::check($draft, null), implode(' ', $draft->errors));
    }

    public function testAContributionOfTheBranchCarriesTheShareOfEachSide(): void
    {
        // Step 9C.3: both sides read the clause `provident` for the same tranche; their value is a share, 100 % together.
        $draft = $this->contribution();
        $draft->code = '2052';
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath, $draft->employeeValue] = ['agreement', 'provident', 'tranche_1', '37,5'];
        [$draft->employerSource, $draft->employerKey, $draft->employerPath, $draft->employerValue] = ['agreement', 'provident', 'tranche_1', '62,5'];
        $spec = PayrollItemRules::check($draft, $this->urssaf);
        self::assertNotNull($spec, implode(' ', $draft->errors));
        self::assertSame(['37.5', '62.5'], [$spec->employeeRate->getPercent(), $spec->employerRate->getPercent()]);

        $refused = function (array $changes, string $field, string $message) use ($draft): void {
            $wrong = clone $draft;
            foreach ($changes as $name => $value) {
                $wrong->{$name} = $value;
            }
            self::assertNull(PayrollItemRules::check($wrong, $this->urssaf));
            self::assertStringContainsString($message, str_replace("\u{a0}", ' ', (string) $wrong->error($field)));
        };
        $refused(['employerValue' => '60'], 'employerValue', 'font ensemble 100 % de la cotisation de branche, pas 97,5 %.');
        $refused(['employerPath' => 'tranche_2'], 'employerPath', 'lisent la même tranche');
        $refused(['employerPath' => 'tranche_3'], 'employerPath', 'tranche_1 ou tranche_2');
        $refused(['ceiling' => 'none'], 'ceiling', 'se plafonne à la tranche');
        $refused(['employerValue' => ''], 'employerValue', '');
        $refused(['employerValue' => '62,505'], 'employerValue', 'deux décimales');
        $refused(['employeeSource' => 'fixed', 'employeeKey' => '', 'employeePath' => '', 'employeeValue' => '0,3'], 'employerSource', 'lisent la même clause');
        $refused(['employerKey' => 'sick_pay'], 'employerKey', 'lit la clause provident');

        // Paid whole by the employer.
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath, $draft->employeeValue, $draft->employerValue] = ['none', '', '', '', '100'];
        self::assertNotNull(PayrollItemRules::check($draft, $this->urssaf), implode(' ', $draft->errors));
    }

    private function contribution(): PayrollItemDraft
    {
        $draft = new PayrollItemDraft();
        [$draft->code, $draft->label, $draft->kind, $draft->base, $draft->ceiling] = ['2200', 'Vieillesse plafonnée', 'contribution', 'gross', 'tranche_1'];
        [$draft->employeeSource, $draft->employeeKey, $draft->employeePath] = ['regulatory', 'social.contrib.old_age_capped', 'employee_rate'];
        [$draft->employerSource, $draft->employerKey, $draft->employerPath] = ['regulatory', 'social.contrib.old_age_capped', 'employer_rate'];
        $draft->body = '1';
        $draft->line = PayslipLine::SocialSecurityCapped->value;

        return $draft;
    }
}
