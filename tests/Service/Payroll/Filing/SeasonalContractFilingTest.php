<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledRow;
use App\Service\Payroll\Filing\FranceTravailAttestation;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\Neodes\NeodesBlock;
use App\Service\Payroll\Filing\Neodes\NeodesFile;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\Neodes\NeodesLine;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Tests\Support\NeodesNorm;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * A seasonal contract and an apprentice under 18 in the simulated DSN, IDCC 1979 (step 9D.4), May 2026:
 *
 * - H12, a seasonal contract of 39 hours from 1 to 31 May, 1 May worked: recourse 03, « emploi saisonnier », to its end;
 * - H14, an ordinary fixed-term contract, by its ground: 02;
 * - H05, an apprentice born on 2 February 2009, 14 May worked and paid twice.
 */
final class SeasonalContractFilingTest extends KernelTestCase
{
    use NeodesNorm;
    use SavesDossiers;

    public function testTheMonth(): void
    {
        [$dossier] = $this->setUpMonth();
        $sheet = self::getContainer()->get(SocialFilings::class)->sheet($dossier, new \DateTimeImmutable('2026-05-01'));

        self::assertSame([], $sheet->missing);
        self::assertSame([], self::blocking($sheet->anomalies));
        self::assertNotNull($sheet->content);
        $file = self::getContainer()->get(NeodesFiles::class)->ofMonth($dossier, $sheet);
        self::assertNotNull($file);
        self::assertFollowsTheNorm($file, SocialFilingNature::Monthly, 'seasonal');

        // The nature of the contract (007) and the recourse (021), 11 being an apprenticeship's.
        $contracts = $this->blocks($file, 'S21.G00.40');
        self::assertSame(['H05' => ['02', '11'], 'H12' => ['02', '03'], 'H14' => ['02', '02']], array_map(static fn (array $contract): array => [$contract[0]['007'], $contract[0]['021']], $contracts));
        // In the gross pay. H05: 653,46 + 7 h × 4,3084 = 683,62. H12: 2 304,90 + 7,80 h × 13,6385 = 2 411,28, and the tenth of it for the
        // leave not taken, 241,13.
        $gross = array_map(static fn (array $pays): string => array_column($pays, '013', '011')['001'], $this->blocks($file, 'S21.G00.51'));
        self::assertSame(['683.62', '2652.41'], [$gross['H05'], $gross['H12']]);

        // The tax at the neutral rate (step 14.1; cahier technique, S21.G00.50): H12's contract is a month long, H14's three. 002 is the net
        // taxable, whole; 013 what the rate is applied to, 748,00 less for H12; 009 the tax.
        $tax = array_map(static fn (array $payments): array => [$payments[0]['002'], $payments[0]['013'], $payments[0]['006'], $payments[0]['007'], $payments[0]['009']], $this->blocks($file, 'S21.G00.50'));
        self::assertSame(['1953.08', '1205.08', '0.00', '13', '0.00'], $tax['H12']);
        self::assertSame(['1669.70', '1669.70', '0.50', '13', '8.35'], $tax['H14']);

        // The filing kept says it too, and only for a seasonal contract.
        $kept = $sheet->content->toArray();
        self::assertSame(1, substr_count(json_encode($kept, \JSON_THROW_ON_ERROR), '"seasonal":true'));
        self::assertStringNotContainsString('"seasonal":false', json_encode($kept, \JSON_THROW_ON_ERROR));
        $read = MonthlyFilingContent::fromArray(json_decode(json_encode($kept, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame($file->bytes(), NeodesFiles::write(SocialFilingNature::Monthly, $read, 1, $sheet->today, null, '')->bytes());
    }

    /** The end of the season: no anomaly that stops it, the compensatory leave and no end-of-contract indemnity, on the attestation too. */
    public function testTheEndOfTheContract(): void
    {
        [$dossier, $student] = $this->setUpMonth();
        $dossier->moveDate(new \DateTimeImmutable('2026-05-31'), new \DateTimeImmutable('2026-12-06 10:00'));
        $draft = new EventDraft(SocialFilingNature::ContractEnd, 'H12');
        $draft->values = ['lastWorkedOn' => '2026-05-31'];
        $outcome = self::getContainer()->get(SocialFilings::class)->report($dossier, $draft, null, $student);
        $filing = $outcome->filing ?? throw new \LogicException($outcome->refusal.implode(' ', $draft->errors));

        self::assertSame([], self::blocking($filing->getAnomalies()));
        $file = self::getContainer()->get(NeodesFiles::class)->ofFiling($filing);
        self::assertFollowsTheNorm($file, SocialFilingNature::ContractEnd, 'seasonal');
        self::assertSame(['02', '03'], [$this->blocks($file, 'S21.G00.40')['H12'][0]['007'], $this->blocks($file, 'S21.G00.40')['H12'][0]['021']]);
        $end = $filing->getEvent();
        self::assertInstanceOf(FiledContractEnd::class, $end);
        self::assertSame('031', $end->end->code->value);
        self::assertSame(['1320'], array_map(static fn (FiledRow $row): string => $row->code, $end->ruptureSums()));
        self::assertTrue($end->person->contract->seasonal);

        $html = self::getContainer()->get(Environment::class)->render('payroll/filing/attestation.pdf.html.twig', ['filing' => $filing, 'attestation' => FranceTravailAttestation::of($end), 'replacement' => null]);
        self::assertStringContainsString('emploi saisonnier', $html);
        self::assertStringNotContainsString('fin de contrat (CDD)', $html);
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

    /** @return array<string, list<array<string, string>>> the blocks of that name by employee, their values by the end of the rubrique */
    private function blocks(NeodesFile $file, string $name): array
    {
        $blocks = [];
        foreach (array_filter($file->blocks, static fn (NeodesBlock $block): bool => $block->block === $name) as $block) {
            $blocks[(string) $block->employee][] = array_combine(array_map(static fn (NeodesLine $line): string => substr($line->rubric, -3), $block->lines), array_map(static fn (NeodesLine $line): string => $line->written, $block->lines));
        }
        ksort($blocks);

        return $blocks;
    }

    /** @return array{Dossier, User} */
    private function setUpMonth(): array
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

        $this->paid($dossier, $student, 'H05', ['apprenticeship', '2025-09-01', '2027-08-31'], '2009-02-02', '151,67', 65_346, false, '2026-05-14');
        $this->paid($dossier, $student, 'H12', ['fixed_term', '2026-05-01', '2026-05-31'], '1999-04-18', '169', 204_755, true, '2026-05-01');
        $this->paid($dossier, $student, 'H14', ['fixed_term', '2026-05-01', '2026-07-31'], '1999-04-18', '169', 204_755, false, null);

        return [$dossier, $student];
    }

    /**
     * An employee hired, their payslip of May validated; the seasonal one leaves at the end of the contract, two days of leave not taken.
     *
     * @param array{string, string, string} $contract its type, its first and last days
     * @param ?string                       $worked   the public holiday worked and paid once more
     */
    private function paid(Dossier $dossier, User $student, string $number, array $contract, string $bornOn, string $hours, int $salary, bool $seasonal, ?string $worked): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $book = self::getContainer()->get(PayslipBook::class);
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate, $draft->nir] = [$number, 'Brun', 'Kevin', 'M', $bornOn, '1'.substr($bornOn, 2, 2).substr($bornOn, 5, 2).'421471'.substr($number, 1).'00'];
        [$draft->contractType, $draft->hiredOn, $draft->contractEndsOn] = $contract;
        [$draft->jobTitle, $draft->status, $draft->agreementLevel, $draft->diploma] = ['Commis', 'non_executive', 'II-2', 'CAP cuisine'];
        [$draft->fixedTermReason, $draft->seasonal] = $seasonal ? ['Emploi à caractère saisonnier (L1242-2, 3°)', 'yes'] : ['Accroissement temporaire d’activité', ''];
        [$draft->workingTime, $draft->monthlyHours, $draft->baseSalary] = ['full_time', $hours, $salary];
        $employee = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        if ($seasonal) {
            $employee->leave(ExitReason::FixedTermEnd, null, new \DateTimeImmutable($contract[2]));
        }
        $entityManager->flush();
        $elements = new PayslipElements(
            compensatoryLeave: $seasonal ? new PaidLeave('15.6', '2', '2', Money::euros('0')) : null,
            absenceMethod: AbsenceMethod::AverageHours,
            publicHolidays: null === $worked ? [] : [$worked => PublicHolidayEntry::WorkedPaid],
        );
        $payslip = $book->record($employee, new \DateTimeImmutable('2026-05-01'), $elements, PayslipAdjustments::none());
        $entityManager->flush();
        self::assertNull($book->validate($payslip, $student), $number);
        $entityManager->flush();
    }
}
