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
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The « Contrôles » card of a dossier under IDCC 3222 (step 9A.4): the conventional minimum of the
 * employee's level beside the SMIC, a fault that stops the validation at level B and is only signalled at
 * G. Kevin Brun, N2E2, paid the SMIC (1 867,02 since 1 June 2026): the agreement of 17 June 2026 gives
 * N2E2 1 872,00 from 1 September; in August the grid of 8 April 2026 gives 1 828,00, under the SMIC. Under IDCC 787
 * (step 9B.2), a twelfth of the annual minimum on each payslip, and the year's on the last one.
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
