<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Entity\Dossier\Dossier;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Regulatory\RegulatorySync;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Review 9A.R1: no payslip of the demonstration pays anybody under the SMIC or the conventional minimum of their level
 * (IDCC 3222 from 01/01/2026) - the « Contrôles » card of every validated payslip of both templates has no fault. The
 * minima move on 01/03/2025, 01/05/2026 and 01/09/2026, the SMIC on 01/01/2026 and 01/06/2026: a salary the fixtures
 * leave behind one of them shows red on a payslip a teacher opens.
 */
final class DemoPayslipControlsTest extends KernelTestCase
{
    public function testNoPayslipOfTheDemonstrationIsUnderAMinimum(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-29 08:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', new \DateTimeImmutable('2026-11-29 08:00'));
        $installer->installYearTemplate('test', new \DateTimeImmutable('2026-11-29 08:00'));
        $faults = [];
        foreach ([$installer->findTemplate(), $installer->findYearTemplate()] as $dossier) {
            self::assertInstanceOf(Dossier::class, $dossier);
            array_push($faults, ...$this->faultsOf($dossier));
        }

        self::assertSame([], $faults);
    }

    /** @return list<string> */
    private function faultsOf(Dossier $dossier): array
    {
        $faults = [];
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier, &$faults): void {
            $book = self::getContainer()->get(PayslipBook::class);
            $payslips = self::getContainer()->get(MonthlyPayslipRepository::class);
            $plan = $book->plan($dossier);
            foreach (self::getContainer()->get(EmployeeRepository::class)->findBy(['dossier' => $dossier]) as $employee) {
                foreach ($payslips->findOfEmployee($employee) as $payslip) {
                    $result = $book->resultOf($payslip)['payslip'];
                    if (null === $result || !$payslip->isValidated()) {
                        continue;
                    }
                    $elements = PayslipElements::fromArray($payslip->getElements());
                    $check = $book->entryCheck($employee, $payslip->getMonth(), $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result, $plan, null);
                    foreach ($book->controls($employee, $payslip->getMonth(), $elements, $result, $check)->items as $item) {
                        if (PayslipControls::FAULT === $item['tone']) {
                            $faults[] = \sprintf('%s %s %s : %s', $dossier->getLibraryTitle(), $employee->getRegistrationNumber(), $payslip->getMonth()->format('Y-m'), $item['text']);
                        }
                    }
                }
            }
        });

        return $faults;
    }
}
