<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Enum\Mission\MissionModule;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Referential\Referential;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What `reference_get` hands the model (conception § 17.7.4): the references Peyra's validator reads, read by the same
 * readers as the screens - the reference charts, the regulatory values of a day, the agreements of the catalogue, the
 * référentiel's activities, the standard plan de paie - so the model writes facts the validator will accept. Dated
 * lists take the day asked (`date`): nothing here reads the server's clock.
 */
final readonly class McpReferences
{
    /** What `reference_get` serves. */
    public const array WHAT = ['chart', 'vat_rates', 'regulatory', 'agreements', 'agreement_levels', 'payroll_items', 'referential', 'modules', 'fiction_rules'];

    /** The length of a regulatory value a list shows before cutting it. */
    private const int SHORT_VALUE = 300;

    public function __construct(
        private ReferenceCharts $charts,
        private RegulatoryReader $regulatory,
        private CollectiveAgreementRepository $agreements,
        private Referential $referential,
        #[Autowire('%kernel.project_dir%/fixtures/payroll/standard-plan.yaml')]
        private string $payrollPlan,
        #[Autowire('%kernel.project_dir%/config/build/fiction.yaml')]
        private string $fiction,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    public function read(string $what, ?\DateTimeImmutable $date, string $filter, int $page): array
    {
        return match ($what) {
            'chart' => $this->chart($this->dated($date, $what), $filter, $page),
            'vat_rates' => $this->vatRates($this->dated($date, $what)),
            'regulatory' => $this->regulatoryValues($this->dated($date, $what), $filter, $page),
            'agreements' => $this->agreementList(),
            'agreement_levels' => $this->agreementLevels($this->dated($date, $what), $filter),
            'payroll_items' => $this->payrollItems(),
            'referential' => $this->referentialActivities($filter),
            'modules' => ['modules' => array_map(static fn (MissionModule $module): array => ['code' => $module->value, 'label' => $module->label()], MissionModule::cases())],
            'fiction_rules' => $this->fictionRules(),
            default => throw new McpToolException(\sprintf('Liste inconnue « %s » : %s.', $what, implode(', ', self::WHAT))),
        };
    }

    /** @throws McpToolException */
    private function dated(?\DateTimeImmutable $date, string $what): \DateTimeImmutable
    {
        return $date ?? throw new McpToolException(\sprintf('La liste « %s » se lit à une date : l’argument « date » (« AAAA-MM-JJ ») est obligatoire.', $what));
    }

    /**
     * The accounts a dossier whose exercise starts on that day receives.
     *
     * @return array<string, mixed>
     */
    private function chart(\DateTimeImmutable $start, string $filter, int $page): array
    {
        $chart = $this->charts->forExerciseStartingOn($start);
        $rows = [];
        foreach ($chart->copiedAccounts() as $account) {
            if ('' === $filter || str_starts_with($account->dossierNumber(), $filter)) {
                $rows[] = ['account' => $account->dossierNumber(), 'label' => $account->label];
            }
        }

        return ['exerciseStart' => $start->format('Y-m-d'), 'note' => 'Les comptes sont à six chiffres ; `filter` garde une racine (« 411 »).', ...McpPage::of($rows, $page)];
    }

    /** @return array<string, mixed> */
    private function vatRates(\DateTimeImmutable $day): array
    {
        $value = $this->regulatory->at($day)->value('fiscal.vat.rates');

        return ['date' => $day->format('Y-m-d'), 'key' => $value->getKey(), 'unit' => $value->getUnit(), 'rates' => $value->getTree(), 'text' => $value->getValueText()];
    }

    /** @return array<string, mixed> */
    private function regulatoryValues(\DateTimeImmutable $day, string $filter, int $page): array
    {
        $snapshot = $this->regulatory->at($day);
        $rows = [];
        foreach ($snapshot->keys() as $key) {
            if ('' !== $filter && !str_contains($key, $filter)) {
                continue;
            }
            $value = $snapshot->value($key);
            // A structured value can be long: a list shows its beginning, and the key given whole as `filter` shows it all.
            $text = $value->getValueText();
            $whole = $key === $filter || \strlen($text) <= self::SHORT_VALUE;
            $rows[] = ['key' => $key, 'label' => $value->getLabel(), 'value' => $whole ? $text : mb_strcut($text, 0, self::SHORT_VALUE).'…', 'truncated' => !$whole, 'unit' => $value->getUnit(), 'verified' => $value->isVerified()];
        }

        return ['date' => $day->format('Y-m-d'), 'note' => '`filter` garde les clés qui le contiennent (« smic », « fiscal.vat ») ; une clé donnée entière en `filter` donne sa valeur entière. Ce sont les valeurs d’un dossier nouveau ; quelques modèles plus anciens et leurs copies gardent en décembre 2026 celles relevées le 30/11/2026 (SMIC de 12,31 €).', ...McpPage::of($rows, $page, 20)];
    }

    /** @return array<string, mixed> */
    private function agreementList(): array
    {
        $rows = [];
        foreach ($this->agreements->findAllByIdcc() as $agreement) {
            $rows[] = ['idcc' => $agreement->getIdcc(), 'title' => $agreement->getTitle(), 'shortTitle' => $agreement->getShortTitle(), 'scope' => $agreement->getScope()];
        }

        return ['agreements' => $rows];
    }

    /**
     * The levels of an agreement (`filter` is its IDCC) and, on the day, the monthly minimum of each when its grid has
     * one - or the minimum of an hour, when the grid gives hourly rates (1979); its modalities of the working time when it has some.
     *
     * @return array<string, mixed>
     */
    private function agreementLevels(\DateTimeImmutable $day, string $idcc): array
    {
        $agreement = null;
        foreach ('' === $idcc ? [] : $this->agreements->findAllByIdcc() as $candidate) {
            if ($candidate->getIdcc() === $idcc) {
                $agreement = $candidate;
            }
        }
        if (null === $agreement) {
            throw new McpToolException('« filter » est le code IDCC d’une convention du catalogue (voir `agreements`).');
        }
        $terms = AgreementTerms::at($agreement, $this->regulatory->at($day));
        $minimum = $terms->minimumWage();
        $levels = [];
        foreach ($agreement->getLevels() as $level) {
            $amount = $minimum?->amountFor($level->code);
            $rate = $minimum?->rateFor($level->code);
            $levels[] = ['code' => $level->code, 'category' => $level->category, 'label' => $level->label, 'coefficient' => $level->coefficient, 'monthlyMinimum' => null === $amount ? null : McpAmount::text($amount)]
                + (null === $rate ? [] : ['hourlyMinimum' => (string) $rate]);
        }

        return ['idcc' => $idcc, 'date' => $day->format('Y-m-d'), 'referenceHours' => $minimum?->referenceHours?->__toString(), 'levels' => $levels]
            + (null === $minimum?->forfaitDays ? [] : ['forfaitDays' => $minimum->forfaitDays])
            + (null === $terms->workingTimeForfaits() ? [] : ['modalities' => array_values(array_map(static fn (WorkingTimeModality $modality): array => ['code' => $modality->code, 'label' => $modality->label], $terms->workingTimeForfaits()->modalities))]);
    }

    /** @return array<string, mixed> */
    private function payrollItems(): array
    {
        $rows = [];
        foreach (PayrollPlanFile::readStandard($this->payrollPlan)['items'] as $item) {
            $rows[] = ['code' => $item['draft']->code, 'label' => $item['draft']->label, 'kind' => $item['draft']->kind];
        }

        return ['items' => $rows];
    }

    /** @return array<string, mixed> */
    private function referentialActivities(string $process): array
    {
        $rows = [];
        foreach ($this->referential->activities() as $activity) {
            if ('' === $process || $activity->process->value === $process) {
                $rows[] = ['code' => $activity->code, 'process' => $activity->process->value, 'title' => $activity->title];
            }
        }

        return ['edition' => $this->referential->edition(), 'note' => '`filter` garde un processus (« P1 »).', 'activities' => $rows];
    }

    /**
     * The rules that make an identifier fictitious (conception § 17.4.2, family 4), in words: what the validator checks
     * and refuses (`FictionalIdentifiers`).
     *
     * @return array<string, mixed>
     */
    private function fictionRules(): array
    {
        return [
            'siren' => 'Neuf chiffres commençant par 999, et qui échouent au contrôle de Luhn (un vrai SIREN le passe).',
            'siret' => 'Le SIREN suivi d’un NIC de cinq chiffres, l’ensemble échouant au contrôle de Luhn.',
            'iban' => '« FR00 » suivi de 23 chiffres ou lettres majuscules, sans espace (une clé 00 n’est jamais valide).',
            'nir' => 'Quinze caractères accordés au sexe et à la date de naissance (premier chiffre, année, mois), et finissant par la clé 00.',
            'foreign_vat' => 'Le préfixe du pays suivi de 9 seulement (« IT99999999999 », « CHE999999999TVA »). Le numéro de TVA français est calculé par Peyra.',
            'email' => 'Un domaine finissant par « .example » (RFC 2606) ; un site de même.',
            'phone' => 'Absent, ou dans les tranches que l’ARCEP réserve à la fiction : '.implode(', ', array_map(static fn (string $root): string => substr($root, 0, 2).' '.substr($root, 2, 2).' '.substr($root, 4, 2), BuildReferencesReader::phoneRoots($this->fiction))).' (puis quatre chiffres).',
            'bodies' => 'Un organisme social ou de prévoyance se nomme avec « (simulée) » ou « (fictive) ».',
            'names' => 'Les noms de personnes et d’entreprises ne se vérifient pas : ils vont au rapport (« Noms à relire ») et à l’attestation de publication ; n’emploie aucun nom réel.',
        ];
    }
}
