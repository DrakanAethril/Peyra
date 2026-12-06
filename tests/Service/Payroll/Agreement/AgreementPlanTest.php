<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SavesDossiers;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The conventional rubriques in a dossier's plan (step 9A.6): a dossier without agreement installs the standard plan
 * as before (65 rubriques, no 1015); one under IDCC 3222 installs 1015 with it; a plan installed before the agreement
 * receives it from « Ajouter les rubriques de la convention », nothing already there touched. The payslip of the month
 * reads the agreement of the dossier and the level of the employee.
 */
final class AgreementPlanTest extends KernelTestCase
{
    use SavesDossiers;

    public function testAPlanWithoutAgreementIsTheStandardOneAsBefore(): void
    {
        [$dossier] = $this->setUpDossier(null);
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);

        self::assertSame(65, $installer->installStandard($dossier, 'test'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertNull(self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, '1015'));
        self::assertSame([], $installer->missingStandard($dossier), 'A conventional rubrique is not a missing standard one.');
        self::assertSame([], $installer->missingAgreement($dossier));
    }

    public function testAPlanInstalledUnderTheAgreementCarriesItsRubriques(): void
    {
        [$dossier] = $this->setUpDossier('3222');
        $installer = self::getContainer()->get(PayrollPlanInstaller::class);

        self::assertSame(66, $installer->installStandard($dossier, 'test'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame('Prime d’ancienneté conventionnelle', self::getContainer()->get(PayrollItemRepository::class)->findOneByCode($dossier, '1015')?->getLabel());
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

        self::assertSame(['1015'], $installer->missingAgreement($dossier));
        self::assertSame(1, $installer->installAgreement($dossier, 'test'));
        $entityManager->flush();
        $after = array_map(static fn ($item): string => $item->getCode().' '.$item->getLabel(), $items->findPlan($dossier));
        self::assertSame(['1015 Prime d’ancienneté conventionnelle'], array_values(array_diff($after, $before)));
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
