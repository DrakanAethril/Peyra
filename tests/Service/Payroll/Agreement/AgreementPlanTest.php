<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Entity\Payroll\PayrollItem;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Payroll\Statement\PaidLeaveProvisions;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Tests\Support\SavesDossiers;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The conventional rubriques in a dossier's plan (step 9A.6): a dossier without agreement installs the standard plan
 * as before (66 rubriques, none of the conventional ones); one under IDCC 3222 installs them with it; a plan installed before the agreement
 * receives it from « Ajouter les rubriques de la convention », nothing already there touched. The payslip of the month
 * reads the agreement of the dossier and the level of the employee; the provision for paid leave leaves the holiday
 * bonus out of its tenth (step 9A.7).
 */
final class AgreementPlanTest extends KernelTestCase
{
    use SavesDossiers;

    public function testAPlanWithoutAgreementIsTheStandardOneAsBefore(): void
    {
        [$dossier] = $this->setUpDossier(null);
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);

        self::assertSame(66, $installer->installStandard($dossier, 'test'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        foreach (['1015', '1150', '1221', '1226', '1350'] as $code) {
            self::assertNull(self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, $code));
        }
        self::assertSame([], $installer->missingStandard($dossier), 'A conventional rubrique is not a missing standard one.');
        self::assertSame([], $installer->missingAgreement($dossier));
    }

    public function testAPlanInstalledUnderTheAgreementCarriesItsRubriques(): void
    {
        [$dossier] = $this->setUpDossier('3222');
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);

        self::assertSame(71, $installer->installStandard($dossier, 'test'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame('Prime d’ancienneté conventionnelle', self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, '1015')?->getLabel());
        self::assertSame([], $installer->missingAgreement($dossier));
    }

    public function testTheOvertimeOfTheConventionIsInstalledOnlyWhereItHasItsOwnBands(): void
    {
        // Both conventions carry the clause: 3222 keeps the law's premiums (`bands: legal`), 787 has 10 % from the 36th hour.
        [$dossier] = $this->setUpDossier('0787');
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);

        self::assertSame(70, $installer->installStandard($dossier, 'test'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame('Heures supplémentaires à 10 %', self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, '1101')?->getLabel());
        // The band from the 40th hour and the structural hours are those of 1979 (step 9D.2).
        self::assertNull(self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, '1102'));
        self::assertNull(self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, '1105'));
        self::assertSame([], $installer->missingAgreement($dossier));
    }

    public function testTheProvidentSchemeIsInstalledOnlyWhereTheBranchHasOne(): void
    {
        // 3222 and 787 carry the clause to say they have no branch scheme (above); 1486 has one: 66, 1150, 1221, 1226, 1350, 2052, 2054.
        [$dossier] = $this->setUpDossier('1486');
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);
        // The dossier's own split of tranche 1 takes the place of the half-and-half one.
        $side = static fn (string $share): array => ['source' => 'agreement', 'key' => 'provident', 'path' => 'tranche_1', 'value' => $share];
        $own = PayrollPlanFile::items([['code' => '2052', 'label' => 'Prévoyance de branche tranche 1', 'kind' => 'contribution', 'base' => 'gross', 'ceiling' => 'tranche_1', 'employee' => $side('40'), 'employer' => $side('60'), 'body' => 'provident', 'line' => 'complementary_provident']], 'test');

        self::assertSame(71, $installer->installStandard($dossier, 'test', $own));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame(['2052'], $installer->missingAgreement($dossier));
        self::assertSame(1, $installer->install($dossier, $own, [], 'test'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $items = self::getContainer()->get(PayrollItemRepository::class);
        self::assertSame(['60', '50'], [$items->findOneByCode($dossier, '2052')?->getEmployerRate()->getPercent(), $items->findOneByCode($dossier, '2054')?->getEmployerRate()->getPercent()]);
    }

    /** Step 9D.3: under an agreement that values the meals itself, 1411 and 1420 take the place of 1410, whose value is not its staff's. */
    public function testTheMealsOfTheAgreementReplaceTheCommonOne(): void
    {
        [$dossier] = $this->setUpDossier('1979');
        $container = self::getContainer();
        $installer = $container->get(PayrollPlanInstaller::class);
        $installer->installStandard($dossier, 'test');
        $container->get(EntityManagerInterface::class)->flush();
        $codes = array_map(static fn (PayrollItem $item): string => $item->getCode(), $container->get(PayrollItemRepository::class)->findPlan($dossier));

        self::assertSame(['1400', '1411', '1420'], array_values(array_intersect($codes, ['1400', '1410', '1411', '1420'])));
        self::assertSame([[], []], [$installer->missingStandard($dossier), $installer->missingAgreement($dossier)], '1410 is not a missing one.');
    }

    /** Step 9D.4: the guaranteed days of 1979 have a rubrique of their own, 1155; the premium of 1150 is the other conventions'. */
    #[DataProvider('publicHolidays')]
    public function testThePublicHolidaysHaveTheRubriqueOfTheirAgreement(string $idcc, string $code): void
    {
        [$dossier] = $this->setUpDossier($idcc);
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);
        $installer->installStandard($dossier, 'test');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $codes = array_map(static fn (PayrollItem $item): string => $item->getCode(), self::getContainer()->get(PayrollItemRepository::class)->findPlan($dossier));

        self::assertSame([$code], array_values(array_intersect($codes, ['1150', '1155'])));
        self::assertSame([[], []], [$installer->missingStandard($dossier), $installer->missingAgreement($dossier)]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function publicHolidays(): iterable
    {
        yield '3222' => ['3222', '1150'];
        yield '1979' => ['1979', '1155'];
    }

    /** A plan installed before step 9D.3 keeps its 1410 and receives the two others from the button. */
    public function testAnEarlierPlanReceivesTheMeals(): void
    {
        [$dossier] = $this->setUpDossier(null);
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $installer = $container->get(PayrollPlanInstaller::class);
        $installer->installStandard($dossier, 'test');
        $entityManager->flush();
        $container->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier)?->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('1979'));
        $entityManager->flush();

        self::assertSame(['1411', '1420'], array_values(array_intersect($installer->missingAgreement($dossier), ['1410', '1411', '1420'])));
        $installer->installAgreement($dossier, 'test');
        $entityManager->flush();
        self::assertNotNull($container->get(PayrollItemRepository::class)->findOneByCode($dossier, '1410'));
        self::assertSame([], $installer->missingAgreement($dossier));
    }

    public function testAnEarlierPlanReceivesTheRubriquesOfTheAgreement(): void
    {
        [$dossier] = $this->setUpDossier(null);
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $installer = $container->get(PayrollPlanInstaller::class);
        $items = $container->get(PayrollItemRepository::class);
        $installer->installStandard($dossier, 'test');
        $entityManager->flush();
        $before = array_map(static fn ($item): string => $item->getCode().' '.$item->getLabel(), $items->findPlan($dossier));

        $establishment = $container->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier);
        $establishment?->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222'));
        $entityManager->flush();

        self::assertSame(['1015', '1150', '1221', '1226', '1350'], $installer->missingAgreement($dossier));
        self::assertSame(5, $installer->installAgreement($dossier, 'test'));
        $entityManager->flush();
        $after = array_map(static fn ($item): string => $item->getCode().' '.$item->getLabel(), $items->findPlan($dossier));
        self::assertSame(['1015 Prime d’ancienneté conventionnelle', '1150 Majoration jour férié travaillé', '1221 Maintien conventionnel maladie, première période', '1226 Maintien conventionnel maladie, seconde période', '1350 Prime de vacances'], array_values(array_diff($after, $before)));
        self::assertSame([], array_values(array_diff($before, $after)), 'Nothing already there is touched.');
        self::assertSame(0, $installer->installAgreement($dossier, 'test'));
    }

    public function testThePayslipOfTheMonthReadsTheAgreementAndTheLevel(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $container = self::getContainer();
        $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
        $container->get(EntityManagerInterface::class)->flush();
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S002', 'Bonnet', 'Claire', 'F', '1979-06-30'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2010-01-04'];
        [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Assistante de gestion', '', 'non_executive', 'full_time', 'TAM-N5E3'];
        $draft->baseSalary = 235_000;
        $sheet = $container->get(EmployeeSheet::class);
        $bonnet = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        $container->get(EntityManagerInterface::class)->flush();

        // October 2026: 16 years, TAM-N5E3 at 15 years 255,87; her company bonus 10 % × 2 350,00 = 235,00.
        $book = $container->get(PayslipBook::class);
        $payslip = $book->calculate($bonnet, new \DateTimeImmutable('2026-10-01'), new PayslipElements(rates: ['1010' => BigDecimal::of('10')]), $book->plan($dossier))['payslip'];
        self::assertSame(['Complément de prime d’ancienneté conventionnelle', '20.87'], [$payslip?->row('1015')?->label, (string) $payslip?->row('1015')?->employeeAmount->toDecimal()]);
        self::assertSame('2605.87', (string) $payslip?->gross->toDecimal());
    }

    public function testTheProvisionForPaidLeaveLeavesTheHolidayBonusOut(): void
    {
        [$dossier, $student] = $this->setUpDossier('3222');
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
        $entityManager->flush();
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S003', 'Lefèvre', 'Thomas', 'M', '1990-03-12'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2024-09-01'];
        [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Menuisier', '', 'non_executive', 'full_time', 'N3E2'];
        $draft->baseSalary = 210_000;
        $sheet = $container->get(EmployeeSheet::class);
        $employee = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        $entityManager->flush();

        // August 2026, three weeks of leave: 1310 1 537,20 (the tenth), 1350 20 % = 307,44 (IDCC 3222, art. 21).
        $book = $container->get(PayslipBook::class);
        $month = new \DateTimeImmutable('2026-08-01');
        $payslip = $book->record($employee, $month, new PayslipElements(paidLeave: new PaidLeave('105', '15', '25', Money::euros('25620.00'))), PayslipAdjustments::none());
        self::assertNull($book->validate($payslip, 'test', null, new \DateTimeImmutable('2026-08-31')));
        $entityManager->flush();
        $frozen = PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
        self::assertSame(['1537.20', '307.44', '2490.83'], [(string) $frozen->row('1310')?->employeeAmount->toDecimal(), (string) $frozen->row('1350')?->employeeAmount->toDecimal(), (string) $frozen->gross->toDecimal()]);

        // The reference period from 01/06/2026: 10 % × (2 490,83 − 307,44) = 218,339 → 218,34, never 10 % of 2 490,83 (249,08).
        $provision = $container->get(PaidLeaveProvisions::class)->at($dossier, new \DateTimeImmutable('2026-12-31'));
        self::assertCount(1, $provision['lines']);
        self::assertSame('218.34', (string) $provision['lines'][0]['provision']->toDecimal());
        self::assertStringContainsString('Prime de vacances hors du dixième', $provision['lines'][0]['explanation']);
    }

    /** @return array{0: Dossier, 1: User} */
    private function setUpDossier(?string $idcc): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $entityManager->flush();
        $student = new User('uid:ines', 'ines.morel', 'Inès Morel', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
        $entityManager->persist($student);
        $dossier = $this->savedDossier(DossierKind::Student, $student);
        $container->get(DossierContext::class)->enter($dossier);
        $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
        $establishment->applyAgreement(null === $idcc ? null : $container->get(CollectiveAgreementRepository::class)->findOneByIdcc($idcc));
        $entityManager->persist($establishment);
        $entityManager->flush();

        return [$dossier, $student];
    }
}
