<?php

declare(strict_types=1);

namespace App\Service\Payroll\Plan;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\PayrollBody;
use App\Entity\Payroll\PayrollItem;
use App\Enum\Audit\AuditAction;
use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollBodyKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Repository\Payroll\PayrollBodyRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Installs the standard plan de paie (`fixtures/payroll/standard-plan.yaml`) into a dossier whose
 * plan is empty - « Installer le plan de paie standard », and the demonstration - and, step 4.8a, adds to
 * a plan that is not empty the standard rubriques it lacks, by code: a rubrique already there, changed
 * or not, is never touched (« Ajouter les rubriques standard manquantes »). Every item is
 * checked by PayrollItemRules like the fiche; the bodies its contributions go to are the dossier's
 * first of each kind, made with the file's default name when it has none. The regulatory values
 * the items name are not read here (the dossier's date may precede what is installed):
 * StandardPayrollPlanTest reads each one in 2025 and in 2026 from the millésime files. Runs inside
 * the dossier's context; the caller flushes.
 *
 * Step 9A.6: a standard rubrique whose rate reads a clause of the collective agreement (source « agreement »)
 * is conventional. It is installed with the plan of a dossier whose agreement carries that clause, never with
 * another's, and « Ajouter les rubriques standard manquantes » does not count it: « Ajouter les rubriques de la
 * convention » adds those of the dossier's agreement that the plan lacks, by code, the same way.
 * Step 9C.3: the contributions of a branch's provident scheme come with their split at half each; a dossier whose own
 * rubriques name their code brings its own split instead.
 */
final readonly class PayrollPlanInstaller
{
    /** The value of a meal for everybody but the staff of hotels, cafés and restaurants. */
    private const string COMMON_MEAL = 'social.benefit_in_kind.meal';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PayrollItemRepository $items,
        private PayrollBodyRepository $bodies,
        private PayrollEstablishmentRepository $establishments,
        private RegulatoryReader $regulatory,
        private AuditTrail $auditTrail,
        #[Autowire('%kernel.project_dir%/fixtures/payroll/standard-plan.yaml')]
        private string $path,
    ) {
    }

    /**
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> $own the dossier's own rubriques, installed next
     *
     * @return int the number of items installed
     */
    public function installStandard(Dossier $dossier, User|string $by, array $own = []): int
    {
        if ($this->items->countInDossier($dossier) > 0) {
            throw new \LogicException('The plan de paie is not empty.');
        }
        $plan = PayrollPlanFile::readStandard($this->path);
        $items = $this->standardOf($dossier, $plan['items'], $own);
        $count = $this->install($dossier, $items, $plan['bodies'], 'standard-plan.yaml');
        $this->auditTrail->inDossier($dossier, AuditAction::PayrollPlanInstalled, $by, \sprintf('Plan de paie standard installé (%d rubriques)', $count), ['dossier' => $dossier->getId(), 'items' => $count]);

        return $count;
    }

    /**
     * The standard plan's items a dossier receives: every item, its conventional ones only for a clause its agreement
     * carries - and, for overtime, only for a band of the convention's own (step 9B.5b: 3222 keeps the legal ones), the structural hours for a collective
     * time above the legal one (step 9D.2); for the
     * provident scheme, only when the branch has one (step 9C.3) and the dossier does not bring its own split of it;
     * for a public holiday worked, only when the clause gives it a premium (not 1979's guaranteed days, which have a rubrique of their own, step 9D.4). Under an agreement that values
     * the meals itself (1979, step 9D.3), the rubrique of the common value (1410) is left out: it would pay a meal at another price.
     *
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> $items
     * @param ?CollectiveAgreement                                        $agreement    the dossier's
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot            $regulatoryAt
     * @param \DateTimeImmutable                                          $day          the dossier's date
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> $own          the dossier's own rubriques
     *
     * @return list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>
     */
    public static function standardFor(array $items, ?CollectiveAgreement $agreement, \Closure $regulatoryAt, \DateTimeImmutable $day, array $own = []): array
    {
        $clauses = array_values($agreement?->getClauses() ?? []);
        $terms = null !== $agreement && [] !== array_intersect([AgreementClauseType::OvertimeBands->value, AgreementClauseType::PublicHolidays->value, AgreementClauseType::Provident->value], array_map(static fn (AgreementClauseType $clause): string => $clause->value, $clauses)) ? AgreementTerms::at($agreement, $regulatoryAt($day)) : null;
        $ownCodes = array_map(static fn (array $item): string => trim($item['draft']->code), $own);

        return array_values(array_filter($items, static function (array $item) use ($clauses, $terms, $ownCodes): bool {
            $clause = self::clauseOf($item['draft']);
            if (self::COMMON_MEAL === $item['draft']->employeeKey && \in_array(AgreementClauseType::MealBenefit, $clauses, true)) {
                return false;
            }

            return !self::isConventional($item['draft']) || (null !== $clause && \in_array($clause, $clauses, true) && match ($clause) {
                AgreementClauseType::OvertimeBands => null !== $terms?->overtimeBands()?->rateOf($item['draft']->employeePath) && (PayrollBase::StructuralHours->value !== $item['draft']->base || null !== $terms->overtimeBands()->structuralHours),
                AgreementClauseType::PublicHolidays => PayrollBase::PublicHolidayDays->value === $item['draft']->base ? null !== $terms?->publicHolidays()?->guaranteed : null !== $terms?->publicHolidays()?->workedPremiumRate,
                AgreementClauseType::Provident => null !== $terms?->provident()?->percentOf($item['draft']->employerPath) && !\in_array($item['draft']->code, $ownCodes, true),
                // A sick pay Peyra only shows yet has no rubrique to pay it (step 9E.1).
                AgreementClauseType::SickPay => null === $terms || !$terms->has($clause) || null !== $terms->sickPay(),
                default => true,
            });
        }));
    }

    /**
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> $items
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> $own
     *
     * @return list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>
     */
    private function standardOf(Dossier $dossier, array $items, array $own = []): array
    {
        return self::standardFor($items, $this->establishments->findOfDossier($dossier)?->getAgreement(), $this->regulatory->of($dossier)->at(...), $dossier->getDossierDate(), $own);
    }

    /**
     * The standard rubriques whose code the dossier's plan lacks (none when the plan is empty: that is the
     * whole installation).
     *
     * @return list<string> their codes, in the file's order
     */
    public function missingStandard(Dossier $dossier): array
    {
        $codes = [];
        foreach ($this->items->findPlan($dossier) as $existing) {
            $codes[$existing->getCode()] = true;
        }
        if ([] === $codes) {
            return [];
        }

        return array_values(array_map(
            static fn (array $item): string => $item['draft']->code,
            array_filter($this->standardOf($dossier, PayrollPlanFile::readStandard($this->path)['items']), static fn (array $item): bool => !isset($codes[$item['draft']->code]) && !self::isConventional($item['draft'])),
        ));
    }

    /**
     * The conventional rubriques of the dossier's collective agreement whose code its plan lacks (none without an
     * agreement, nor when the plan is empty: the standard installation brings them).
     *
     * @return list<string> their codes, in the file's order
     */
    public function missingAgreement(Dossier $dossier): array
    {
        return array_map(static fn (array $item): string => $item['draft']->code, $this->missingAgreementItems($dossier));
    }

    /** @return int the number of items added */
    public function installAgreement(Dossier $dossier, User|string $by): int
    {
        $items = $this->missingAgreementItems($dossier);
        if ([] === $items) {
            return 0;
        }
        $codes = array_map(static fn (array $item): string => $item['draft']->code, $items);
        $count = $this->install($dossier, $items, PayrollPlanFile::readStandard($this->path)['bodies'], 'standard-plan.yaml');
        $this->auditTrail->inDossier($dossier, AuditAction::PayrollPlanInstalled, $by, \sprintf('Rubriques de la convention collective ajoutées au plan de paie : %s', implode(', ', $codes)), ['dossier' => $dossier->getId(), 'items' => $count, 'codes' => $codes]);

        return $count;
    }

    /** @return list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> */
    private function missingAgreementItems(Dossier $dossier): array
    {
        $codes = [];
        foreach ($this->items->findPlan($dossier) as $existing) {
            $codes[$existing->getCode()] = true;
        }
        if ([] === $codes) {
            return [];
        }

        return array_values(array_filter(
            $this->standardOf($dossier, PayrollPlanFile::readStandard($this->path)['items']),
            static fn (array $item): bool => self::isConventional($item['draft']) && !isset($codes[$item['draft']->code]),
        ));
    }

    /** A rate of the item reads a clause of the collective agreement. */
    private static function isConventional(PayrollItemDraft $draft): bool
    {
        return PayrollRateSource::Agreement->value === $draft->employeeSource || PayrollRateSource::Agreement->value === $draft->employerSource;
    }

    /** The clause a conventional item reads (its rate's key), null for any other item. */
    private static function clauseOf(PayrollItemDraft $draft): ?AgreementClauseType
    {
        return match (PayrollRateSource::Agreement->value) {
            $draft->employeeSource => AgreementClauseType::tryFrom($draft->employeeKey),
            $draft->employerSource => AgreementClauseType::tryFrom($draft->employerKey),
            default => null,
        };
    }

    /** @return int the number of items added */
    public function installMissing(Dossier $dossier, User|string $by): int
    {
        $missing = array_flip($this->missingStandard($dossier));
        if ([] === $missing) {
            return 0;
        }
        $plan = PayrollPlanFile::readStandard($this->path);
        $items = array_values(array_filter($plan['items'], static fn (array $item): bool => isset($missing[$item['draft']->code])));
        $count = $this->install($dossier, $items, $plan['bodies'], 'standard-plan.yaml');
        $this->auditTrail->inDossier($dossier, AuditAction::PayrollPlanInstalled, $by, \sprintf('Rubriques standard ajoutées au plan de paie : %s', implode(', ', array_keys($missing))), ['dossier' => $dossier->getId(), 'items' => $count, 'codes' => array_keys($missing)]);

        return $count;
    }

    /**
     * Items read by PayrollPlanFile, each checked by PayrollItemRules; a fault names the item and stops.
     *
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}> $items
     * @param array<string, string>                                         $bodyNames the name of a body made for a kind the dossier lacks
     *
     * @return int the number of items installed
     */
    public function install(Dossier $dossier, array $items, array $bodyNames, string $where): int
    {
        /** @var array<string, PayrollBody> $bodies */
        $bodies = [];
        $codes = [];
        foreach ($this->items->findPlan($dossier) as $existing) {
            $codes[$existing->getCode()] = true;
        }
        foreach ($items as $item) {
            $body = null === $item['body'] ? null : ($bodies[$item['body']->value] ??= $this->body($dossier, $item['body'], $bodyNames, $where));
            $spec = PayrollItemRules::check($item['draft'], $body);
            if (null === $spec) {
                throw new \InvalidArgumentException(\sprintf('%s : rubrique %s : %s', $where, $item['draft']->code, implode(' ', $item['draft']->errors)));
            }
            if (isset($codes[$spec->code])) {
                throw new \InvalidArgumentException(\sprintf('%s : la rubrique %s existe déjà.', $where, $spec->code));
            }
            $codes[$spec->code] = true;
            $this->entityManager->persist(new PayrollItem($dossier, $spec));
        }

        return \count($items);
    }

    /** @param array<string, string> $bodyNames */
    private function body(Dossier $dossier, PayrollBodyKind $kind, array $bodyNames, string $where): PayrollBody
    {
        $body = $this->bodies->findFirstOfKind($dossier, $kind);
        if (null !== $body) {
            return $body;
        }
        $name = $bodyNames[$kind->value] ?? throw new \InvalidArgumentException(\sprintf('%s : aucun organisme « %s » au dossier.', $where, $kind->label()));
        $body = new PayrollBody($dossier, $kind, $name, '');
        $this->entityManager->persist($body);

        return $body;
    }
}
