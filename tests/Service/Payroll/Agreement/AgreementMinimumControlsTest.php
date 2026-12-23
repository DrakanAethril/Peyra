<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Money;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The « Contrôles » card of a dossier under IDCC 3222 (step 9A.4): the conventional minimum of the
 * employee's level beside the SMIC, a fault that stops the validation at level B and is only signalled at
 * G. Kevin Brun, N2E2, paid the SMIC (1 867,02 since 1 June 2026): the agreement of 17 June 2026 gives
 * N2E2 1 872,00 from 1 September; in August the grid of 8 April 2026 gives 1 828,00, under the SMIC. Under IDCC 787
 * (step 9B.2), a twelfth of the annual minimum on each payslip, and the year's on the last one. Under IDCC 1486 (step
 * 9C.1), the minimum a modality of the working time raises and who may have it; ceiling of 2026: 4 005,00 a month.
 */
final class AgreementMinimumControlsTest extends KernelTestCase
{
    use SavesDossiers;

    public function testTheMinimumOfTheLevelAgainstTheBaseSalary(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $kevin = $this->employee($dossier, $student, self::kevin());

        self::assertSame("Minimum conventionnel du niveau N2E2 (1\u{202F}828,00\u{A0}€) sous le SMIC : le SMIC s’applique", $this->controls($kevin, '2026-08-01')->items[1]['text']);

        $september = $this->controls($kevin, '2026-09-01');
        self::assertSame('Salaire horaire de 12,3098 € au moins égal au SMIC (12,31 €)', $september->items[0]['text']);
        self::assertSame(['tone' => 'fault', 'text' => "Salaire de base de 1\u{202F}867,02\u{A0}€ sous le minimum conventionnel du niveau N2E2 (1\u{202F}872,00\u{A0}€) : à revoir dans la fiche du salarié"], $september->items[1]);

        $book = self::getContainer()->get(PayslipBook::class);
        $payslip = $book->record($kevin, new \DateTimeImmutable('2026-09-01'), new PayslipElements(), PayslipAdjustments::none());
        self::assertSame('Un contrôle du bulletin est en défaut : revoyez-le avant de valider.', $book->validate($payslip, $student, Assistance::at(AssistanceLevel::Blocking)), 'Blocking at B, like the SMIC.');
        self::assertNull($book->validate($payslip, $student, Assistance::at(AssistanceLevel::Guided)), 'Signalled at G: the payslip validates.');
    }

    public function testADossierWithoutAgreementHasNoConventionalLine(): void
    {
        [$dossier, $student] = $this->setUpDossier(null);
        $kevin = $this->employee($dossier, $student, self::kevin());

        $controls = $this->controls($kevin, '2026-09-01');
        self::assertCount(3, $controls->items, 'SMIC, ceiling, general reduction: as before the lot.');
        self::assertSame(0, $controls->faults());
    }

    public function testALevelOfAnotherAgreementIsSaidAndNeverAFault(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $kevin = $this->employee($dossier, $student, self::kevin());
        $terms = $kevin->getTerms()[0];
        $relevel = static fn (?string $level) => $terms->describe($terms->getJobTitle(), $terms->getClassification(), $terms->isExecutive(), $terms->getWorkingTime(), $terms->getMonthlyHours(), $terms->getBaseSalary(), $level);

        $relevel('E2.3');
        $controls = $this->controls($kevin, '2026-09-01');
        self::assertSame(['tone' => 'check', 'text' => 'Minimum conventionnel non contrôlé : le niveau E2.3 de la fiche n’est pas dans la grille de la convention IDCC 3222. Reclassez le salarié dans sa fiche.'], $controls->items[1]);
        self::assertTrue($controls->minimumUnchecked);
        self::assertNull($controls->refusal(), 'Said, never blocking: 1 867,02 is under N2E2, but nobody can tell from this level.');

        $relevel(null);
        self::assertStringContainsString('la fiche n’indique aucun niveau de la convention IDCC 3222', $this->controls($kevin, '2026-09-01')->items[1]['text']);
        $relevel('N2E2');
        self::assertFalse($this->controls($kevin, '2026-09-01')->minimumUnchecked);
    }

    public function testAnApprenticeOf22ReadsTheMinimumOfTheJobAimedAt(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        // Born 10/02/2004, from 01/09/2025, aiming at N3E1: second year in September 2026, 61 % of N3E1's
        // 1 886,00 (accord du 17 juin 2026) = 1 150,46, more than 61 % of the SMIC (1 138,88).
        $draft = self::kevin();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->birthDate, $draft->hiredOn] = ['S013', 'Marchal', 'Hugues', '2004-02-10', '2025-09-01'];
        [$draft->contractType, $draft->contractEndsOn, $draft->diploma, $draft->agreementLevel, $draft->baseSalary] = ['apprenticeship', '2027-08-31', 'BTS', 'N3E1', 113_888];
        $apprentice = $this->employee($dossier, $student, $draft);

        $controls = $this->controls($apprentice, '2026-09-01');
        self::assertSame("Salaire d’apprenti de 1\u{202F}138,88\u{A0}€ sous le minimum légal de 1\u{202F}150,46\u{A0}€ : à revoir dans la fiche du salarié", $controls->items[0]['text']);
        self::assertCount(3, $controls->items, 'No second conventional line: an apprentice’s is the share.');
    }

    public function testTheAnnualMinimumOf787OnTheLastPayslip(): void
    {
        [$dossier, $student] = $this->setUpDossier('0787');
        // 385: 3 176,14 a month until February (accord n° 47), 3 268,28 from March (n° 48); the year (2 × 38 113,72 +
        // 10 × 39 219,41) ÷ 12 = 39 035,1283. At 3 200,00: 38 400,00, 635,13 short.
        $draft = self::kevin();
        [$draft->status, $draft->agreementLevel, $draft->baseSalary] = ['executive', '385', 320_000];
        $employee = $this->employee($dossier, $student, $draft);

        self::assertSame("Salaire de base au moins égal au minimum conventionnel du niveau 385 (3\u{202F}176,14\u{A0}€)", $this->controls($employee, '2026-02-01')->items[1]['text']);
        $november = $this->controls($employee, '2026-11-01');
        self::assertCount(4, $november->items, 'SMIC, twelfth, ceiling, general reduction: no year before the last payslip.');
        self::assertSame("Salaire de base de 3\u{202F}200,00\u{A0}€ sous le minimum conventionnel du niveau 385 (3\u{202F}268,28\u{A0}€) : à revoir dans la fiche du salarié", $november->items[1]['text']);
        self::assertSame(
            ['tone' => 'fault', 'text' => "Salaire de base du 01/01/2026 au 31/12/2026 de 38\u{202F}400,00\u{A0}€ sous le minimum conventionnel annuel du niveau 385 (39\u{202F}035,13\u{A0}€) : il manque 635,13\u{A0}€"],
            $this->controls($employee, '2026-12-01')->items[2],
        );
    }

    public function testTheGridOf1486AgainstTheSmicOfTheMonth(): void
    {
        [$dossier, $student] = $this->setUpDossier('1486');
        // ETAM 1.2 at 1 845,00: over January's SMIC (1 823,03), under June's (1 867,02).
        $draft = self::kevin();
        [$draft->agreementLevel, $draft->baseSalary] = ['E1.2', 184_500];
        $employee = $this->employee($dossier, $student, $draft);

        $january = $this->controls($employee, '2026-01-01');
        self::assertSame(0, $january->faults());
        self::assertSame("Salaire de base au moins égal au minimum conventionnel du niveau E1.2 (1\u{202F}845,00\u{A0}€)", $january->items[1]['text']);
        $june = $this->controls($employee, '2026-06-01');
        self::assertSame(1, $june->faults());
        self::assertSame('Salaire horaire de 12,1646 € sous le SMIC (12,31 €) : à revoir dans la fiche du salarié', $june->items[0]['text']);
        self::assertSame("Minimum conventionnel du niveau E1.2 (1\u{202F}845,00\u{A0}€) sous le SMIC : le SMIC s’applique", $june->items[1]['text']);
    }

    /**
     * @param list<array{tone: string, text: string}> $expected the conventional minimum, then the modality's conditions
     */
    #[DataProvider('modalities')]
    public function testAModalityRaisesTheMinimumAndHasItsConditions(string $level, string $modality, int $salary, array $expected): void
    {
        [$dossier, $student] = $this->setUpDossier('1486');
        $draft = self::kevin();
        [$draft->status, $draft->agreementLevel, $draft->workingTimeModality, $draft->baseSalary] = [str_starts_with($level, 'IC') ? 'executive' : 'non_executive', $level, $modality, $salary];

        // The branch's provident scheme has its own lines (step 9C.3, PayslipAgreementProvidentTest).
        $items = array_values(array_filter($this->controls($this->employee($dossier, $student, $draft), '2026-09-01')->items, static fn (array $item): bool => !str_starts_with($item['text'], 'Prévoyance')));

        self::assertSame($expected, array_map(static fn (array $item): array => ['tone' => $item['tone'], 'text' => str_replace(["\u{202F}", "\u{A0}"], ' ', $item['text'])], \array_slice($items, 1, \count($items) - 3)));
    }

    /** @return iterable<string, array{string, string, int, list<array{tone: string, text: string}>}> */
    public static function modalities(): iterable
    {
        $autonomy = 'Modalité 3, autonomie complète';
        $missions = 'Modalité 2, réalisation de missions';
        yield 'standard: the grid as it is, for everybody' => ['IC2.3', 'modalite_1', 330_000, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau IC2.3 (3 275,00 €)'],
        ]];
        // 3 275,00 × 122 % = 3 995,50.
        yield 'days, 2.3: 122 %' => ['IC2.3', 'modalite_3', 405_000, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau IC2.3 porté à 122 % ('.$autonomy.') (3 995,50 €)'],
            ['tone' => 'passed', 'text' => $autonomy.' : ouverte au niveau IC2.3 (à partir du niveau IC2.3)'],
        ]];
        // 3 650,00 × 120 % = 4 380,00.
        yield 'days, 3.1: 120 %, one cent short' => ['IC3.1', 'modalite_3', 437_999, [
            ['tone' => 'fault', 'text' => 'Salaire de base de 4 379,99 € sous le minimum conventionnel du niveau IC3.1 porté à 120 % ('.$autonomy.') (4 380,00 €) : à revoir dans la fiche du salarié'],
            ['tone' => 'passed', 'text' => $autonomy.' : ouverte au niveau IC3.1 (à partir du niveau IC2.3)'],
        ]];
        // Under position 2.3: more than 2 × 48 060,00 a year, 8 010,00 a month. 2 850,00 × 120 % = 3 420,00.
        yield 'days, 2.2, exactly twice the ceiling' => ['IC2.2', 'modalite_3', 801_000, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau IC2.2 porté à 120 % ('.$autonomy.') (3 420,00 €)'],
            ['tone' => 'fault', 'text' => $autonomy.' : fermée au niveau IC2.2, elle demande le niveau IC2.3 ou un salaire annuel supérieur à deux plafonds annuels de la Sécurité sociale'],
        ]];
        yield 'days, 2.2, above twice the ceiling' => ['IC2.2', 'modalite_3', 801_001, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau IC2.2 porté à 120 % ('.$autonomy.') (3 420,00 €)'],
            ['tone' => 'passed', 'text' => $autonomy.' : ouverte par un salaire de base annuel supérieur à deux plafonds annuels de la Sécurité sociale'],
        ]];
        // 2 850,00 × 115 % = 3 277,50.
        yield 'missions: both conditions met' => ['IC2.2', 'modalite_2', 400_500, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau IC2.2 porté à 115 % ('.$missions.') (3 277,50 €)'],
            ['tone' => 'passed', 'text' => $missions.' : salaire de base de 4 005,00 € au moins égal au plafond mensuel de la Sécurité sociale (4 005,00 €)'],
        ]];
        yield 'missions: over 115 %, under the ceiling' => ['IC2.2', 'modalite_2', 390_000, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau IC2.2 porté à 115 % ('.$missions.') (3 277,50 €)'],
            ['tone' => 'fault', 'text' => $missions.' : salaire de base de 3 900,00 € sous le plafond mensuel de la Sécurité sociale (4 005,00 €)'],
        ]];
        yield 'missions: closed to the ETAM' => ['E3.3', 'modalite_2', 410_000, [
            ['tone' => 'passed', 'text' => 'Salaire de base au moins égal au minimum conventionnel du niveau E3.3 porté à 115 % ('.$missions.') (2 863,50 €)'],
            ['tone' => 'fault', 'text' => $missions.' : fermée à la catégorie du niveau E3.3'],
        ]];
    }

    /**
     * Agreement of 28 June 2011, art. 1 (step 9C.5), IC 1.1 at 2 135,00: 75 % the second year = 1 601,25, 80 % the third = 1 708,00;
     * under 21, 58 % of the SMIC (1 867,02 since June) = 1 082,87 the second year. The law asks 61 % = 1 302,35, 78 % =
     * 1 665,30, and 51 % of the SMIC = 952,18; at 26 the whole 2 135,00, above the branch's share.
     */
    #[DataProvider('apprentices')]
    public function testAnApprenticeAimingAtAnEngineerLevelOf1486(string $birthDate, string $hiredOn, int $salary, string $legal, string $tone, string $text): void
    {
        [$dossier, $student] = $this->setUpDossier('1486');
        $draft = self::kevin();
        [$draft->registrationNumber, $draft->birthDate, $draft->hiredOn] = ['A13', $birthDate, $hiredOn];
        [$draft->contractType, $draft->contractEndsOn, $draft->diploma, $draft->agreementLevel, $draft->baseSalary] = ['apprenticeship', '2027-08-31', 'Titre', 'IC1.1', $salary];

        $controls = $this->controls($this->employee($dossier, $student, $draft), '2026-09-01');
        self::assertStringEndsWith($legal, str_replace(["\u{202F}", "\u{A0}"], ' ', $controls->items[0]['text']));
        self::assertSame(['tone' => $tone, 'text' => $text], ['tone' => $controls->items[1]['tone'], 'text' => str_replace(["\u{202F}", "\u{A0}"], ' ', $controls->items[1]['text'])]);
        self::assertCount(5, $controls->items, 'The law’s minimum, the branch’s, its provident scheme, the ceiling, the general reduction.');
    }

    /** @return iterable<string, array{string, string, int, string, string, string}> */
    public static function apprentices(): iterable
    {
        yield 'second year, at the branch’s share' => ['2004-02-10', '2025-09-01', 160_125, 'au moins égal au minimum légal (1 302,35 €)', 'passed', 'Salaire d’apprenti au moins égal au minimum de la convention (75 % du minimum du niveau IC1.1, 1 601,25 €)'];
        yield 'second year, at the law’s share' => ['2004-02-10', '2025-09-01', 130_235, 'au moins égal au minimum légal (1 302,35 €)', 'fault', 'Salaire d’apprenti de 1 302,35 € sous le minimum de la convention (75 % du minimum du niveau IC1.1, 1 601,25 €) : à revoir dans la fiche du salarié'];
        yield 'third year' => ['2003-10-20', '2024-09-01', 170_800, 'au moins égal au minimum légal (1 665,30 €)', 'passed', 'Salaire d’apprenti au moins égal au minimum de la convention (80 % du minimum du niveau IC1.1, 1 708,00 €)'];
        yield 'under 21, of the SMIC' => ['2006-02-10', '2025-09-01', 108_287, 'au moins égal au minimum légal (952,18 €)', 'passed', 'Salaire d’apprenti au moins égal au minimum de la convention (58 % du SMIC, 1 082,87 €)'];
        yield 'at 26, the law is higher' => ['2000-02-10', '2025-09-01', 213_500, 'au moins égal au minimum légal (2 135,00 €)', 'passed', 'Minimum de la convention pour un apprenti (75 % du minimum du niveau IC1.1, 1 601,25 €) sous le minimum légal : la loi s’applique'];
    }

    /**
     * Step 12.1: a contract of 2 September 2024, its third year opened on 2 September 2026. At the third year's share the month is
     * read at it; at the second's, still right on the 1st, what is missing from the 2nd on is to check, never a fault; October is one.
     */
    public function testAYearOfContractOpenedInsideTheMonth(): void
    {
        [$dossier, $student] = $this->setUpDossier('1486');
        $draft = self::kevin();
        [$draft->registrationNumber, $draft->birthDate, $draft->hiredOn] = ['A13', '2003-10-20', '2024-09-02'];
        [$draft->contractType, $draft->contractEndsOn, $draft->diploma, $draft->agreementLevel, $draft->baseSalary] = ['apprenticeship', '2027-08-31', 'Titre', 'IC1.1', 160_125];
        $apprentice = $this->employee($dossier, $student, $draft);

        self::assertSame([
            'passed Salaire d’apprenti au moins égal au minimum légal (1 302,35 €)',
            'passed Salaire d’apprenti au moins égal au minimum de la convention (75 % du minimum du niveau IC1.1, 1 601,25 €)',
            'check 3e année du contrat à partir du 02/09/2026 : salaire d’apprenti de 1 601,25 € sous le minimum de la convention (80 % du minimum du niveau IC1.1, 1 708,00 €) : à revoir dans la fiche du salarié',
        ], $this->firstThree($apprentice));
        self::assertSame(0, $this->controls($apprentice, '2026-09-01')->faults());
        self::assertSame(2, $this->controls($apprentice, '2026-10-01')->faults());

        $terms = $apprentice->getTerms()[0];
        $terms->describe($terms->getJobTitle(), $terms->getClassification(), $terms->isExecutive(), $terms->getWorkingTime(), $terms->getMonthlyHours(), Money::cents(170_800), $terms->getAgreementLevel());
        self::assertSame([
            'passed Salaire d’apprenti au moins égal au minimum légal (1 665,30 €)',
            'passed Salaire d’apprenti au moins égal au minimum de la convention (80 % du minimum du niveau IC1.1, 1 708,00 €)',
        ], \array_slice($this->firstThree($apprentice), 0, 2));
        self::assertStringNotContainsString('année du contrat', implode(' ', $this->firstThree($apprentice)));
    }

    /**
     * @return list<string> September's first three controls, tone and text
     *
     * @phpstan-impure
     */
    private function firstThree(Employee $apprentice): array
    {
        return array_map(static fn (array $item): string => $item['tone'].' '.str_replace(["\u{202F}", "\u{A0}"], ' ', $item['text']), \array_slice($this->controls($apprentice, '2026-09-01')->items, 0, 3));
    }

    public function testAnUnknownModalityIsRefused(): void
    {
        [$dossier] = $this->setUpDossier('1486');
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $draft = self::kevin();
        [$draft->agreementLevel, $draft->workingTimeModality] = ['E1.2', 'modalite_9'];
        self::assertNull($sheet->check($draft, $dossier));
        self::assertSame('Cette modalité n’existe pas dans la convention.', $draft->errors['workingTimeModality'] ?? null);
    }

    public function testAnAgreementWithoutTheClauseHasNoModality(): void
    {
        [$dossier] = $this->setUpDossier('3222');
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $draft = self::kevin();
        $draft->workingTimeModality = 'modalite_1';
        $fields = $sheet->check($draft, $dossier);
        self::assertNotNull($fields);
        self::assertNull($fields->workingTimeModality);
        self::assertSame([], $sheet->modalityOptions($dossier, new \DateTimeImmutable('2026-09-01')));
    }

    private function controls(Employee $employee, string $month): PayslipControls
    {
        $book = self::getContainer()->get(PayslipBook::class);
        $first = new \DateTimeImmutable($month);
        $plan = $book->plan($employee->getDossier());
        $elements = new PayslipElements();
        $payslip = $book->calculate($employee, $first, $elements, $plan)['payslip'] ?? throw new \LogicException('The payslip calculates.');
        $check = $book->entryCheck($employee, $first, $elements, PayslipAdjustments::none(), $payslip, $plan, Assistance::at(AssistanceLevel::Blocking));

        return $book->controls($employee, $first, $elements, $payslip, $check);
    }

    private function employee(Dossier $dossier, User $student, EmployeeDraft $draft): Employee
    {
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $employee = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $employee;
    }

    private static function kevin(): EmployeeDraft
    {
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S007', 'Brun', 'Kevin', 'M', '1999-04-18'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2022-05-02'];
        [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Agent de fabrication', '', 'non_executive', 'full_time', 'N2E2'];
        $draft->baseSalary = 186_702;

        return $draft;
    }

    /** @return array{0: Dossier, 1: User} */
    private function setUpDossier(?string $idcc): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $entityManager->flush();
        $agreement = null === $idcc ? null : $container->get(CollectiveAgreementRepository::class)->findOneByIdcc($idcc);
        $student = new User('uid:ines', 'ines.morel', 'Inès Morel', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
        $entityManager->persist($student);
        $dossier = $this->savedDossier(DossierKind::Student, $student);
        $container->get(DossierContext::class)->enter($dossier);
        $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
        $establishment->applyAgreement($agreement);
        $entityManager->persist($establishment);
        $entityManager->flush();
        $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
        $entityManager->flush();

        return [$dossier, $student];
    }
}
