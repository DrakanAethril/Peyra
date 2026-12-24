<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\ExitNoticeKind;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayslipStatus;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledMonthPay;
use App\Service\Payroll\Filing\FiledNotice;
use App\Service\Payroll\Filing\FiledRow;
use App\Service\Payroll\Filing\FranceTravailAttestation;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Filing\SocialEventReader;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Payroll\Filing\UnreportedEvents;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The end of a contract reported in the delivered companies at the end of 2026 (lot 13, §§ 2.2 and 5.1; step 13.2): what
 * the filing freezes for the attestation and the technical file, against the payslips it was read on; then what happens
 * when the exit is cancelled or the payslip no longer validated.
 */
final class ContractEndFilingTest extends KernelTestCase
{
    /** Yanis Chabert, a fixed-term contract from April to 30/09/2026: six payslips, none missing. */
    public function testAFixedTermContractFreezesItsSixMonths(): void
    {
        $dossier = $this->yearTemplate(null);
        $this->within($dossier, function () use ($dossier): void {
            $filing = $this->report($dossier, 'S011', '2026-09-30');
            $end = $filing->getEvent();
            self::assertInstanceOf(FiledContractEnd::class, $end);
            self::assertSame(['031', null, '2026-09-30', ['years' => 0, 'months' => 6, 'days' => 0], []], [$end->end->code->value, $end->end->endedBy, $end->end->lastWorkedOn->format('Y-m-d'), $end->seniority, $end->missing]);
            self::assertSame([ExitNoticeKind::None], array_map(static fn (FiledNotice $notice): ExitNoticeKind => $notice->kind, $end->end->notice));
            self::assertSame(['2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09'], array_map(static fn (FiledMonthPay $pay): string => $pay->month->format('Y-m'), $end->months));
            self::assertSame(['1320 128700', '1500 117000'], array_map(static fn (FiledRow $row): string => $row->code.' '.$row->amount->cents, $end->ruptureSums()), 'Paid leave, then the end-of-contract indemnity.');
            self::assertTrue($end->salaries()->equals(Money::euros('11700')), 'Six times 1 950,00.');

            // Against the validated payslips themselves, month by month.
            $employee = self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S011') ?? throw new \LogicException('Delivered.');
            $payslips = self::getContainer()->get(MonthlyPayslipRepository::class);
            foreach ($end->months as $pay) {
                $gross = $payslips->findOne($employee, $pay->month)?->getFrozen()['gross'] ?? null;
                self::assertSame($gross, $pay->gross->cents, $pay->month->format('Y-m'));
                self::assertTrue($pay->salary->plus($pay->ruptureTotal())->equals($pay->gross));
                self::assertSame('151.67', (string) $pay->hours());
            }
            self::assertTrue($end->lastPay->payslip()->gross->equals(Money::euros('4407')));
            self::assertTrue($end->previousPay?->payslip()->gross->equals(Money::euros('1950')) ?? false);

            // The report says the delay, and only it; the content holds matricules and numbers, no database id.
            self::assertSame(['A05 Signalement en retard : il était attendu le 07/10/2026 au plus tard.'], array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value.' '.$anomaly->motive, $filing->getAnomalies()));
            $json = json_encode($filing->getContent(), \JSON_THROW_ON_ERROR);
            self::assertDoesNotMatchRegularExpression('/"[a-zA-Z]*[iI]d"\s*:/', $json);
            self::assertSame($filing->getContent(), $end->toArray());

            // The DSN of September repeats it, and only the months that follow are untouched.
            $filings = self::getContainer()->get(SocialFilings::class);
            $september = $filings->sheet($dossier, new \DateTimeImmutable('2026-09-01'))->content;
            self::assertSame(['DSN-2026-000001'], array_map(static fn ($reported): string => $reported->number, $september->ends ?? []));
            self::assertSame([], $filings->sheet($dossier, new \DateTimeImmutable('2026-10-01'))->content->ends ?? null);
        });
    }

    /** What happens to a filing accepted when the dossier moves behind it: it stands, and the screens say it. */
    public function testAnExitCancelledLeavesTheFilingAndIsSaid(): void
    {
        $dossier = $this->yearTemplate(null);
        $this->within($dossier, function () use ($dossier): void {
            $filing = $this->report($dossier, 'S011', '2026-09-30');
            $filings = self::getContainer()->get(SocialFilings::class);
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $filedMonthly = $filings->file($dossier, new \DateTimeImmutable('2026-09-01'), null, 'test')->filing;
            self::assertSame([], $this->changes($dossier));

            $sql = self::getContainer()->get(Connection::class);
            $status = "UPDATE monthly_payslip p JOIN employee e ON e.id = p.employee_id SET p.status = ? WHERE e.dossier_id = ? AND e.registration_number = 'S011' AND p.month = '2026-09-01'";
            self::assertSame(1, (int) $sql->executeStatement($status, [PayslipStatus::ToDo->value, $dossier->getId()]));
            $entityManager->clear();
            self::assertSame(['Le dernier bulletin n’est plus validé depuis le signalement.'], $this->changes($dossier));
            $sql->executeStatement($status, [PayslipStatus::Validated->value, $dossier->getId()]);

            $sql->executeStatement("UPDATE employee SET exit_reason = NULL, exit_on = NULL WHERE dossier_id = ? AND registration_number = 'S011'", [$dossier->getId()]);
            $entityManager->clear();
            self::assertSame(['La sortie enregistrée a été annulée depuis le signalement.'], $this->changes($dossier));
            $events = $filings->events($dossier);
            self::assertSame($filing->getNumber(), $events->endOf('S011')?->getNumber(), 'It stands.');
            self::assertSame($filing->getContent(), $events->endOf('S011')->getContent());

            // Nothing more is reported without an exit; the DSN of the month no longer repeats it, and says what changed.
            $draft = new EventDraft(SocialFilingNature::ContractEnd, 'S011');
            $draft->values = ['lastWorkedOn' => '2026-09-30'];
            self::assertStringContainsString('n’est pas enregistrée', (string) $filings->eventSheet($dossier, $draft)->impediment);
            $sheet = $filings->sheet($dossier, new \DateTimeImmutable('2026-09-01'));
            self::assertSame($filedMonthly?->getNumber(), $sheet->current()?->getNumber());
            self::assertStringContainsString('Un signalement repris par la DSN déposée ne vaut plus : Chabert Yanis (fin de contrat).', implode(' ', $sheet->changes()));
        });
    }

    /** Alvéole: a resignation in a month begun, with months before the dossier; and nothing listed of months long gone. */
    public function testAResignationWithMonthsBeforeTheDossier(): void
    {
        $dossier = $this->yearTemplate('alveole');
        $this->within($dossier, function () use ($dossier): void {
            $filings = self::getContainer()->get(SocialFilings::class);
            $unreported = self::getContainer()->get(UnreportedEvents::class)->of($dossier, $filings->events($dossier));
            self::assertSame([], array_map(static fn (array $row): string => $row['nature']->value.' '.$row['employee']->getRegistrationNumber(), $unreported), 'June’s exit and October’s sick leave are over.');

            $end = $this->report($dossier, 'A14', '2026-06-01')->getEvent();
            self::assertInstanceOf(FiledContractEnd::class, $end);
            self::assertSame('059', $end->end->code->value);
            self::assertSame(['01 2026-03-02 2026-06-01'], array_map(static fn (FiledNotice $notice): string => $notice->kind->value.' '.$notice->from?->format('Y-m-d').' '.$notice->to?->format('Y-m-d'), $end->end->notice));
            self::assertCount(1, $end->missing);
            self::assertSame(['2024-06-01', '2025-11-01'], [$end->missing[0]['from']->format('Y-m-d'), $end->missing[0]['to']->format('Y-m-d')]);
            self::assertCount(25 - 18, $end->months);
            $june = $end->months[6];
            self::assertSame(['2026-06-01', '2026-06-01', '5.06'], [$june->from->format('Y-m-d'), $june->to->format('Y-m-d'), (string) $june->hours()]);
            self::assertTrue($june->salary->equals(Money::euros('630.56')), 'A day of salary and the holiday bonus, without the paid leave.');
            self::assertTrue($june->ruptureTotal()->equals(Money::euros('4938.89')));
        });
    }

    /**
     * The attestation of the same contract (step 13.3), and what it says of months with a sick leave and unpaid days, on the
     * same content with one month changed: no delivered contract that ends has either.
     */
    public function testTheAttestationOfAFixedTermContract(): void
    {
        $dossier = $this->yearTemplate(null);
        $this->within($dossier, function () use ($dossier): void {
            $filing = $this->report($dossier, 'S011', '2026-09-30');
            $end = $filing->getEvent();
            self::assertInstanceOf(FiledContractEnd::class, $end);
            $attestation = FranceTravailAttestation::of($end);
            self::assertSame([25, [], [], false], [$attestation->window, $attestation->missing, $attestation->absences, $attestation->noticePaidNotWorked]);
            self::assertTrue($attestation->salaryTotal->equals(Money::euros('11700')));
            self::assertSame(['1320 128700', '1500 117000'], array_map(static fn (FiledRow $row): string => $row->code.' '.$row->amount->cents, $attestation->ruptureSums));
            self::assertTrue($attestation->ruptureTotal->equals(Money::euros('2457')));
            $html = $this->document($filing, $attestation, null);
            self::assertStringContainsString('Simulation pédagogique, sans valeur', $html);
            self::assertSame(6, substr_count($html, '1 950,00'));
            foreach (['1 170,00', '1 287,00', '11 700,00', 'Fin de contrat à durée déterminée', 'Aucune absence sur les bulletins déclarés.'] as $said) {
                self::assertStringContainsString($said, $html);
            }
            self::assertStringNotContainsString('Remplacée', $html);

            /** @var array{age: int, missing: list<array{from: string, to: string}>, months: list<array{sickLeave: ?array{from: string, to: string}, unpaidDays: int, rows: list<array<string, mixed>>}>} $data */
            $data = $end->toArray();
            $data['age'] = 55;
            $data['months'][2]['sickLeave'] = ['from' => '2026-06-08', 'to' => '2026-06-12'];
            $data['months'][2]['unpaidDays'] = 2;
            $data['months'][2]['rows'][] = ['code' => '1200', 'label' => 'Absence maladie', 'base' => PayrollBase::EnteredHours->value, 'quantity' => '35.00', 'amount' => -45000, 'gross' => true];
            $sick = FranceTravailAttestation::of(FiledContractEnd::fromArray($data));
            self::assertSame(37, $sick->window);
            self::assertSame(['2026-06'], array_map(static fn (array $month): string => $month['month']->format('Y-m'), $sick->absences));
            self::assertSame(['Arrêt maladie du 08/06/2026 au 12/06/2026', 'Absence maladie : 35,00 h', '2 jours sans aucun versement'], array_map(static fn (string $line): string => str_replace("\u{a0}", ' ', str_replace("\u{202f}", ' ', $line)), $sick->absences[0]['lines']));

            // A month never validated, after the first reported: it is not « before the dossier ».
            /** @var array{age: int, missing: list<array{from: string, to: string}>, months: list<array{sickLeave: ?array{from: string, to: string}, unpaidDays: int, rows: list<array<string, mixed>>}>} $data */
            $data = $end->toArray();
            array_splice($data['months'], 2, 1);
            $data['missing'] = [['from' => '2026-06-01', 'to' => '2026-06-01']];
            self::assertSame(['Mois sans bulletin dans le dossier, non repris : juin 2026.'], FranceTravailAttestation::of(FiledContractEnd::fromArray($data))->missing);
            $data['missing'] = [['from' => '2024-04-01', 'to' => '2025-11-01']];
            self::assertSame(['Mois antérieurs au dossier, non repris : d’avril 2024 à novembre 2025.'], FranceTravailAttestation::of(FiledContractEnd::fromArray($data))->missing);
        });
    }

    /**
     * A notice waived and paid, which no delivered company has: the resignation of Alvéole, its notice not worked from
     * 01/05. The pay is the same, so May and June stay in the salaries and nothing of it joins the sums of the rupture.
     */
    public function testANoticePaidAndNotWorkedStaysInTheSalaries(): void
    {
        $dossier = $this->yearTemplate('alveole');
        $sql = self::getContainer()->get(Connection::class);
        self::assertSame(1, (int) $sql->executeStatement("UPDATE employee SET exit_notice_waived_from = '2026-05-01' WHERE dossier_id = ? AND registration_number = 'A14'", [$dossier->getId()]));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $dossier = self::getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('It exists.');
        $this->within($dossier, function () use ($dossier): void {
            $filing = $this->report($dossier, 'A14', '2026-04-30');
            $end = $filing->getEvent();
            self::assertInstanceOf(FiledContractEnd::class, $end);
            self::assertSame(['01 2026-03-02 2026-04-30', '02 2026-05-01 2026-06-01'], array_map(static fn (FiledNotice $notice): string => $notice->kind->value.' '.$notice->from?->format('Y-m-d').' '.$notice->to?->format('Y-m-d'), $end->end->notice));
            $attestation = FranceTravailAttestation::of($end);
            self::assertTrue($attestation->noticePaidNotWorked);
            [$may, $june] = [$end->months[5], $end->months[6]];
            self::assertSame('2026-05', $may->month->format('Y-m'));
            self::assertTrue($may->salary->equals($may->gross), 'The month not worked is a salary.');
            self::assertTrue($june->salary->equals(Money::euros('630.56')));
            self::assertTrue($attestation->ruptureTotal->equals(Money::euros('4938.89')));
            self::assertTrue($attestation->salaryTotal->equals($end->salaries()));
            self::assertSame(['Mois antérieurs au dossier, non repris : de juin 2024 à novembre 2025.'], $attestation->missing);
            $html = $this->document($filing, $attestation, null);
            self::assertStringContainsString('Préavis non effectué et payé, du 01/05/2026 au 01/06/2026', $html);
            self::assertStringContainsString('le préavis payé et non effectué y est compris', $html);
        });
    }

    private function document(SocialFiling $filing, FranceTravailAttestation $attestation, ?SocialFiling $replacement): string
    {
        $html = self::getContainer()->get('twig')->render('payroll/filing/attestation.pdf.html.twig', ['filing' => $filing, 'attestation' => $attestation, 'replacement' => $replacement]);

        return str_replace(["\u{a0}", "\u{202f}"], ' ', html_entity_decode($html));
    }

    /** @return list<string> */
    private function changes(Dossier $dossier): array
    {
        $end = self::getContainer()->get(SocialFilings::class)->filing($dossier, 'DSN-2026-000001')?->getEvent();
        self::assertInstanceOf(FiledContractEnd::class, $end);

        return self::getContainer()->get(SocialEventReader::class)->changesSince($dossier, $end);
    }

    private function report(Dossier $dossier, string $employee, string $lastWorkedOn): SocialFiling
    {
        $draft = new EventDraft(SocialFilingNature::ContractEnd, $employee);
        $draft->values = ['lastWorkedOn' => $lastWorkedOn];
        $outcome = self::getContainer()->get(SocialFilings::class)->report($dossier, $draft, null, 'test');

        return $outcome->filing ?? throw new \LogicException($outcome->refusal.implode(' ', $draft->errors));
    }

    private function within(Dossier $dossier, callable $do): void
    {
        self::getContainer()->get(DossierContext::class)->within($dossier, $do);
    }

    private function yearTemplate(?string $case): Dossier
    {
        self::bootKernel();
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        self::getContainer()->get(RegulatorySync::class)->run($at);
        $installer = self::getContainer()->get(DemoInstaller::class);
        if (null !== $case) {
            $installer = $installer->from(self::getContainer()->get(DossierCases::class)->find($case) ?? throw new \LogicException('The case is there.'));
        }
        $installer->installYearTemplate('test', $at);

        return $installer->findYearTemplate() ?? throw new \LogicException('The year template is installed.');
    }
}
