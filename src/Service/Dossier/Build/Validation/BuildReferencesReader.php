<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Entity\Dossier\Dossier;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Regulatory\RegulatoryValueRepository;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Referential\Referential;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * Builds BuildReferences from what Peyra has installed, read by the same readers as the screens: the reference charts
 * (the accounts a dossier receives, padded to six digits), the millésimes of regulatory values, the collective
 * agreements and their levels, the référentiel's activities, the standard plan de paie, the telephone ranges the
 * ARCEP reserves for fiction (`config/build/fiction.yaml`), and the regulatory values of a day, read once per day. The
 * agreements are entities read from the database, never written: the payroll's engine reads them as they are.
 */
final readonly class BuildReferencesReader
{
    public function __construct(
        private ReferenceCharts $charts,
        private RegulatoryValueRepository $regulatoryValues,
        private CollectiveAgreementRepository $agreements,
        private Referential $referential,
        private RegulatoryReader $regulatory,
        #[Autowire('%kernel.project_dir%/fixtures/payroll/standard-plan.yaml')]
        private string $payrollPlan,
        #[Autowire('%kernel.project_dir%/config/build/fiction.yaml')]
        private string $fiction,
    ) {
    }

    /** $of: the template a construction or its missions go into, whose regulatory values it may have noted down (step 9D.5b); null for a new one. */
    public function read(?Dossier $of = null): BuildReferences
    {
        $charts = [];
        foreach ($this->charts->all() as $chart) {
            $accounts = [];
            foreach ($chart->copiedAccounts() as $account) {
                $accounts[] = str_pad($account->number, 6, '0');
            }
            $charts[] = ['from' => $chart->appliesFrom, 'accounts' => $accounts];
        }
        $agreements = [];
        $collectiveAgreements = [];
        foreach ($this->agreements->findAllByIdcc() as $agreement) {
            $agreements[$agreement->getIdcc()] = $agreement->getLevelCodes();
            $collectiveAgreements[$agreement->getIdcc()] = $agreement;
        }
        $activities = [];
        foreach ($this->referential->activities() as $activity) {
            $activities[] = $activity->code;
        }
        $plan = PayrollPlanFile::readStandard($this->payrollPlan);
        $items = [];
        foreach ($plan['items'] as $item) {
            $items[] = $item['draft']->code;
        }

        $snapshots = [];
        $regulatoryAt = function (\DateTimeImmutable $day) use (&$snapshots, $of): RegulatorySnapshot {
            return $snapshots[$day->format('Y-m-d')] ??= (null === $of ? $this->regulatory->at($day) : $this->regulatory->of($of)->at($day));
        };

        return new BuildReferences($charts, $this->regulatoryValues->installedMillesimes(), $agreements, $activities, $items, self::phoneRoots($this->fiction), $regulatoryAt, payrollPlan: $plan, collectiveAgreements: $collectiveAgreements);
    }

    /**
     * The roots of the telephone numbers reserved for fiction, six digits each (« 01 99 00 » becomes « 019900 »).
     *
     * @return list<string>
     */
    public static function phoneRoots(string $file): array
    {
        $data = Yaml::parseFile($file);
        $roots = \is_array($data) && \is_array($data['phones'] ?? null) ? ($data['phones']['roots'] ?? null) : null;
        if (!\is_array($roots) || [] === $roots) {
            throw new \InvalidArgumentException(basename($file).' : « phones.roots » est attendu.');
        }
        $out = [];
        foreach ($roots as $root) {
            $digits = \is_string($root) ? str_replace(' ', '', $root) : '';
            if (1 !== preg_match('/^0\d{5}$/', $digits)) {
                throw new \InvalidArgumentException(basename($file).' : une racine de six chiffres est attendue, « 01 99 00 ».');
            }
            $out[] = $digits;
        }

        return $out;
    }
}
