<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\NeodesNorm;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An employee of IDCC 1979 dismissed with a notice in days (step 9D.5): hired on 05/01/2026, notified on 11/05/2026, eight days
 * ending on 18/05. The month's DSN, with the provident contribution of the branch, and the end of contract have no blocking anomaly.
 */
final class HcrExitFilingTest extends KernelTestCase
{
    use NeodesNorm;
    use SavesDossiers;

    public function testTheMonthAndTheEndOfTheContract(): void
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
        $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '169.00');
        $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('1979'));
        $entityManager->persist($establishment);
        $entityManager->flush();
        $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
        $entityManager->flush();

        $sheet = $container->get(EmployeeSheet::class);
        $book = $container->get(PayslipBook::class);
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate, $draft->nir] = ['H09', 'Brun', 'Kevin', 'M', '1999-04-18', '199044214710900'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2026-01-05'];
        [$draft->jobTitle, $draft->status, $draft->agreementLevel, $draft->workingTime, $draft->monthlyHours, $draft->baseSalary] = ['Commis', 'non_executive', 'II-2', 'full_time', '169', 204_755];
        $employee = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        $employee->leave(ExitReason::PersonalDismissal, new \DateTimeImmutable('2026-05-11'), new \DateTimeImmutable('2026-05-18'));
        $entityManager->flush();
        $payslip = $book->record($employee, new \DateTimeImmutable('2026-05-01'), new PayslipElements(absenceMethod: AbsenceMethod::AverageHours), PayslipAdjustments::none());
        $entityManager->flush();
        self::assertNull($book->validate($payslip, $student));
        $entityManager->flush();

        $filings = $container->get(SocialFilings::class);
        $month = $filings->sheet($dossier, new \DateTimeImmutable('2026-05-01'));
        self::assertSame([], $month->missing);
        self::assertSame([], self::blocking($month->anomalies));
        $file = $container->get(NeodesFiles::class)->ofMonth($dossier, $month);
        self::assertNotNull($file);
        self::assertFollowsTheNorm($file, SocialFilingNature::Monthly, 'hcr');

        $dossier->moveDate(new \DateTimeImmutable('2026-05-18'), new \DateTimeImmutable('2026-12-06 10:00'));
        $event = new EventDraft(SocialFilingNature::ContractEnd, 'H09');
        $event->values = ['lastWorkedOn' => '2026-05-18', 'interviewOn' => '2026-05-04'];
        $outcome = $filings->report($dossier, $event, null, $student);
        $filing = $outcome->filing ?? throw new \LogicException($outcome->refusal.implode(' ', $event->errors));
        self::assertSame([], self::blocking($filing->getAnomalies()));
        self::assertFollowsTheNorm($container->get(NeodesFiles::class)->ofFiling($filing), SocialFilingNature::ContractEnd, 'hcr');
    }

    /**
     * @param iterable<SocialAnomaly> $anomalies
     *
     * @return list<string>
     */
    private static function blocking(iterable $anomalies): array
    {
        $motives = [];
        foreach ($anomalies as $anomaly) {
            if ($anomaly->code->isBlocking()) {
                $motives[] = $anomaly->motive;
            }
        }

        return $motives;
    }
}
