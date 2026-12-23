<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Enum\Payroll\SocialCorrection;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Shared\Assistance\Assistance;

/**
 * The anomalies of a filing with « Corriger », the screen where the cause of each is put right (lot 13, § 3.3): the fiche
 * of the employee, the company's, the payslip - its list once the month of pay is not the open one, where it is cancelled
 * first. No link at level 0, nor to an employee the dossier no longer has. Read inside the dossier's context.
 *
 * @phpstan-type Correction array{label: string, route: string, params: array<string, int|string|null>}
 */
final readonly class SocialCorrections
{
    public function __construct(private AssistanceLevels $levels, private EmployeeRepository $employees, private PayslipBook $book)
    {
    }

    /**
     * @param list<SocialAnomaly> $anomalies
     *
     * @return list<array{anomaly: SocialAnomaly, explanation: ?string, links: list<Correction>}>
     */
    public function of(Dossier $dossier, \DateTimeImmutable $month, array $anomalies): array
    {
        $assistance = Assistance::at($this->levels->for($dossier));
        $rows = [];
        foreach ($anomalies as $anomaly) {
            $rows[] = [
                'anomaly' => $anomaly,
                'explanation' => $assistance->explainsPortalRejections() ? $anomaly->explanation : null,
                'links' => $assistance->linksSocialCorrections() ? $this->links($dossier, $month, $anomaly) : [],
            ];
        }

        return $rows;
    }

    /** @return list<Correction> */
    private function links(Dossier $dossier, \DateTimeImmutable $month, SocialAnomaly $anomaly): array
    {
        $correction = $anomaly->code->correction();
        if (null === $correction) {
            return [];
        }
        if (SocialCorrection::Company === $correction) {
            return [['label' => 'Corriger', 'route' => 'app_dossier_company', 'params' => ['dossier' => $dossier->getId()]]];
        }
        $links = [];
        foreach ($anomaly->employees as $number) {
            $employee = $this->employees->findOneByNumber($dossier, $number);
            if (null === $employee) {
                continue;
            }
            [$route, $params] = match (true) {
                SocialCorrection::Employee === $correction => ['app_payroll_employee', ['number' => $number]],
                $this->book->month($dossier)->format('Y-m') === $month->format('Y-m') => ['app_payroll_payslip', ['number' => $number]],
                default => ['app_payroll_payslips', []],
            };
            $links[] = ['label' => \count($anomaly->employees) > 1 ? 'Corriger '.$employee->getSortName() : 'Corriger', 'route' => $route, 'params' => ['dossier' => $dossier->getId(), ...$params]];
        }

        return $links;
    }
}
