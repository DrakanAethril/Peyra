<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\PayrollMonthClosure;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\EntrySide;
use App\Enum\Accounting\JournalType;
use App\Enum\Accounting\SubscriptionTarget;
use App\Enum\Accounting\TemplateAmount;
use App\Enum\Accounting\TemplateBase;
use App\Enum\Audit\AuditAction;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Subscription\SubscriptionDraft;
use App\Service\Accounting\Subscription\SubscriptionSheet;
use App\Service\Accounting\Template\TemplateDraft;
use App\Service\Accounting\Template\TemplateLineDraft;
use App\Service\Accounting\Template\TemplateSheet;
use App\Service\Accounting\Template\VatRate;
use App\Service\Assets\FixedAssetRules;
use App\Service\Assets\FixedAssetSheet;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildRehearsal;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Inventory\Stock\StockMovements;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Payroll\Settings\PayrollBodyDraft;
use App\Service\Payroll\Settings\PayrollBodySheet;
use App\Service\Payroll\Settings\PayrollEstablishmentRules;
use App\Service\Payroll\Settings\PayrollEstablishmentSheet;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Installs a chunk `ouverture` (conception § 17.3.3, step 10.6b) into the template, in its author's name, through the
 * doors of the screens, inside the template's context. Nothing here computes an amount: the payslips are the payroll's
 * (PayslipBook), and the opening balance is written from the preview the validator computed - the derived accounts and
 * what it carries to the balancing account - beside the lines the document gives.
 *
 * In order: the payroll's settings (establishment, bodies, the standard plan with the agreement's rubriques, the
 * dossier's own rubriques), the employees, each month of pay before the dossier - its payslips recorded and validated on
 * the month's last day, the month closed, never posted: its social debts are in the opening balance (DECISIONS 10.4b) -,
 * the fixed assets, the opening stock (an entry on the opening day for each line), the subscriptions (an entry template
 * each, called by a subscription that writes into the brouillard, generated with each chunk `operations`), then the
 * entry of the à-nouveaux, into the brouillard - validated with its month at assembly (§ 17.5.2, step 10.8) -: the
 * lines given, the derived accounts (an open invoice on its third party with its due date) and the balancing line.
 *
 * The income statement of N-1 is not posted: its result is in the opening balance (120 or 129).
 *
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 */
final readonly class DossierBuildOpening
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CollectiveAgreementRepository $agreements,
        private PayrollEstablishmentSheet $establishmentSheet,
        private PayrollBodySheet $bodySheet,
        private PayrollPlanInstaller $payrollPlan,
        private EmployeeSheet $employees,
        private PayslipBook $book,
        private SickPayProposals $sickPay,
        private FixedAssetSheet $fixedAssets,
        private AccountRepository $accounts,
        private StockMovements $stockMovements,
        private JournalRepository $journals,
        private ThirdPartyRepository $thirdParties,
        private TemplateSheet $templateSheet,
        private SubscriptionSheet $subscriptionSheet,
        private ExerciseRepository $exercises,
        private Ledger $ledger,
        private AuditTrail $auditTrail,
    ) {
    }

    /** @throws DossierBuildInstallFailed */
    public function install(Dossier $template, OpeningChunk $chunk, BuildPreview $preview, User $by): void
    {
        $start = $this->exercises->findAt($template, $template->getDossierDate())?->getStartsOn()
            ?? throw DossierBuildInstallFailed::door('L’ouverture', ['le modèle n’a pas d’exercice à la date du dossier.']);
        if (null !== $chunk->payroll) {
            $this->payroll($template, $chunk, $by);
        }
        $this->fixedAssets($template, $chunk, $by);
        $this->stock($template, $chunk, $start, $by);
        $this->subscriptions($template, $chunk, $by);
        $this->balance($template, $chunk, $preview, $start, $by);
    }

    private function payroll(Dossier $template, OpeningChunk $chunk, User $by): void
    {
        $file = $chunk->payroll ?? throw new \LogicException('A payroll.');
        $draft = clone $file->establishment;
        $idccs = array_map(static fn ($agreement): string => $agreement->getIdcc(), $this->agreements->findAllByIdcc());
        $fields = PayrollEstablishmentRules::check($draft, $idccs) ?? throw DossierBuildInstallFailed::door('L’établissement de paie', $draft->errors);
        $this->establishmentSheet->save($template, $fields, $by);
        foreach ($file->bodies as $body) {
            $bodyDraft = new PayrollBodyDraft();
            $bodyDraft->kind = $body['kind']->value;
            $bodyDraft->name = $body['name'];
            $bodyDraft->reference = $body['reference'];
            $bodyDraft->account = $body['account'] ?? '';
            $kind = $this->bodySheet->check($bodyDraft, null, $template) ?? throw DossierBuildInstallFailed::door('L’organisme '.$body['name'], $bodyDraft->errors);
            $this->bodySheet->create($template, $bodyDraft, $kind, $by);
        }
        $this->entityManager->flush();
        $this->payrollPlan->installStandard($template, $by);
        try {
            $this->payrollPlan->install($template, $file->items, [], 'Les rubriques du dossier');
        } catch (\InvalidArgumentException $refused) {
            throw DossierBuildInstallFailed::door('Le plan de paie', [$refused->getMessage()]);
        }
        $this->entityManager->flush();

        foreach ($chunk->employees->employees as $drafts) {
            $employee = null;
            foreach ($drafts as $typed) {
                $draft = clone $typed;
                $fields = $this->employees->check($draft, $template, $employee) ?? throw DossierBuildInstallFailed::door('Le salarié '.$draft->registrationNumber, $draft->errors);
                if (null === $employee) {
                    $employee = $this->employees->create($template, $fields, $by);
                } else {
                    $this->employees->update($employee, $fields, $by);
                }
                $this->entityManager->flush();
            }
        }

        $months = $chunk->payrollMonths;
        usort($months, static fn (array $a, array $b): int => $a['month'] <=> $b['month']);
        foreach ($months as $month) {
            $this->month($template, $month, $by);
        }
    }

    /**
     * A month of pay before the dossier, as AnswerGestures plays one: each card read by its rules (the maintien proposed),
     * the payslip recorded and validated on the month's last day, the month closed as « Clore le mois » leaves it.
     *
     * @param PayrollMonth $gesture
     */
    private function month(Dossier $template, array $gesture, User $by): void
    {
        $month = $gesture['month'];
        $what = 'La paie de '.FrenchFormat::ofPeriod($month);
        $plan = $this->book->plan($template);
        $payDay = PayslipBook::payDay($month);
        foreach ($this->book->employeesOf($template, $month) as $employee) {
            $number = $employee->getRegistrationNumber();
            $last = PayslipBook::lastEntries($employee, $month, $plan);
            $read = PayslipElementsRules::read(PayslipElementFields::of($plan, $last), PayslipElementFields::takesPaidLeave($plan), $gesture['typed'][$number] ?? [], $last);
            $elements = $read['elements'] ?? throw DossierBuildInstallFailed::door($what.' ('.$number.')', $read['errors']);
            if (\in_array($number, $gesture['propose'], true)) {
                $elements = $this->proposed($employee, $month, $elements, $plan, $what.' ('.$number.')');
            }
            $payslip = $this->book->record($employee, $month, $elements, new PayslipAdjustments($gesture['removed'][$number] ?? []));
            $this->entityManager->flush();
            $refusal = $this->book->validate($payslip, $by, null, $payDay);
            if (null !== $refusal) {
                throw DossierBuildInstallFailed::door($what.' ('.$number.')', [$refusal]);
            }
            $this->entityManager->flush();
        }
        $this->entityManager->persist(new PayrollMonthClosure($template, $month, $payDay));
        $this->auditTrail->inDossier($template, AuditAction::PayrollMonthClosed, $by, \sprintf('Paie %s close', FrenchFormat::ofPeriod($month)), ['month' => $month->format('Y-m')]);
        $this->entityManager->flush();
    }

    /** @param list<PayrollItemSpec> $plan */
    private function proposed(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, string $what): PayslipElements
    {
        $leave = $elements->sickLeave ?? throw DossierBuildInstallFailed::door($what, ['le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.']);
        try {
            $proposal = $this->sickPay->propose($employee, $month, $leave);
        } catch (\LogicException $error) {
            throw DossierBuildInstallFailed::door($what, [$error->getMessage()]);
        }
        $filled = SickPayProposals::hoursByCode($proposal['month'], $plan);

        return $elements->withSickPayHours($filled['codes'], $filled['hours']);
    }

    private function fixedAssets(Dossier $template, OpeningChunk $chunk, User $by): void
    {
        foreach ($chunk->fixedAssets->drafts as $typed) {
            $draft = clone $typed;
            if ('' === trim($draft->depreciationAccount) && 'none' !== $draft->method) {
                // `depreciation_account` is optional in the format: the fiche's proposal, as the validator played it.
                $draft->depreciationAccount = FixedAssetRules::proposedDepreciationAccount(AccountNumber::normalize($draft->account), fn (string $number) => $this->accounts->findOneByNumber($template, $number)) ?? '';
            }
            $values = $this->fixedAssets->check($draft, $template) ?? throw DossierBuildInstallFailed::door('L’immobilisation '.$draft->code, $draft->errors);
            $this->fixedAssets->create($template, $values, $by);
            $this->entityManager->flush();
        }
    }

    private function stock(Dossier $template, OpeningChunk $chunk, \DateTimeImmutable $start, User $by): void
    {
        foreach ($chunk->stock as $line) {
            $draft = BuildRehearsal::stockEntry($line, $start);
            $fields = $this->stockMovements->check($draft, $template) ?? throw DossierBuildInstallFailed::door('Le stock d’ouverture de '.$draft->article, $draft->errors);
            $this->stockMovements->record($template, $fields, $by);
            $this->entityManager->flush();
        }
    }

    /**
     * Each subscription with the entry template it calls (DECISIONS 10.2): ABO1, ABO2… in the purchases journal, the
     * charge excluding tax, the deductible VAT when there is any, the supplier's collective for the total.
     */
    private function subscriptions(Dossier $template, OpeningChunk $chunk, User $by): void
    {
        if ([] === $chunk->subscriptions) {
            return;
        }
        $journal = $this->journals->findByType($template, JournalType::Purchases)[0] ?? throw DossierBuildInstallFailed::door('Les abonnements', ['le modèle n’a pas de journal des achats.']);
        foreach ($chunk->subscriptions as $i => $subscription) {
            $label = $subscription->text('label');
            $supplier = $this->thirdParties->findOneByCode($template, $subscription->text('supplier'));
            $collective = $supplier?->getAccount()?->getNumber() ?? throw DossierBuildInstallFailed::door('L’abonnement « '.$label.' »', [\sprintf('le fournisseur %s n’est tenu sur aucun compte.', $subscription->text('supplier'))]);
            $rate = VatRate::canonical($subscription->decimal('rate'));
            $draft = new TemplateDraft();
            $draft->code = 'ABO'.($i + 1);
            $draft->label = $label;
            $draft->journal = $journal->getCode();
            $draft->base = TemplateBase::Net->value;
            $draft->rate = $rate;
            $draft->lines[] = new TemplateLineDraft($subscription->text('account'), '', $label, EntrySide::Debit->value, TemplateAmount::Net->value);
            if (!$subscription->decimal('rate')->isZero()) {
                $draft->lines[] = new TemplateLineDraft('445660', '', $label, EntrySide::Debit->value, TemplateAmount::Vat->value);
            }
            $draft->lines[] = new TemplateLineDraft($collective, $subscription->text('supplier'), $label, EntrySide::Credit->value, TemplateAmount::Gross->value);
            $fields = $this->templateSheet->check($draft, $template) ?? throw DossierBuildInstallFailed::door('Le modèle d’écriture de « '.$label.' »', $draft->errors);
            $this->templateSheet->create($template, $fields, $by);
            $this->entityManager->flush();

            $call = new SubscriptionDraft();
            $call->label = $label;
            $call->template = $draft->code;
            $call->amount = $subscription->money('amount')->cents;
            $call->rate = $rate;
            $call->day = (string) $subscription->int('day');
            $call->firstMonth = $subscription->date('first_month')->format('Y-m-01');
            $call->occurrences = (string) $subscription->int('occurrences');
            $call->pattern = $subscription->text('pattern');
            $call->target = SubscriptionTarget::Draft->value;
            $called = $this->subscriptionSheet->check($call, $template) ?? throw DossierBuildInstallFailed::door('L’abonnement « '.$label.' »', $call->errors);
            $this->subscriptionSheet->create($template, $called, $by);
            $this->entityManager->flush();
        }
    }

    /** The entry of the à-nouveaux, into the brouillard: the lines given, the derived accounts, the balancing line. */
    private function balance(Dossier $template, OpeningChunk $chunk, BuildPreview $preview, \DateTimeImmutable $start, User $by): void
    {
        $journal = $this->journals->findByType($template, JournalType::Opening)[0] ?? throw DossierBuildInstallFailed::door('La balance d’ouverture', ['le modèle n’a pas de journal d’à-nouveaux.']);
        $lines = [];
        foreach ($chunk->opening->records('lines') as $line) {
            $lines[] = self::given($line);
        }
        foreach ($preview->derived as $line) {
            $lines[] = new EntryLineDraft($line['account'], $line['thirdParty'] ?? '', $line['label'], $line['debit'], $line['credit'], $line['due'] ?? null);
        }
        $balancing = $preview->balancing;
        if (null !== $balancing && !($balancing['debit']->isZero() && $balancing['credit']->isZero())) {
            $lines[] = new EntryLineDraft($balancing['account'], '', 'Écart d’ouverture', $balancing['debit'], $balancing['credit']);
        }
        $draft = new EntryDraft($journal->getCode(), $start, 'AN-'.$start->format('Y'), 'À-nouveaux au '.$start->format('d/m/Y'), $lines);
        try {
            $this->ledger->draft($template, $draft, $by, EntryOrigin::Opening);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door('La balance d’ouverture', $refused->errors);
        }
        $this->entityManager->flush();
    }

    private static function given(BuildRecord $line): EntryLineDraft
    {
        return new EntryLineDraft(
            $line->text('account'),
            $line->optionalText('third_party') ?? '',
            $line->optionalText('label') ?? '',
            $line->optionalMoney('debit') ?? Money::zero(),
            $line->optionalMoney('credit') ?? Money::zero(),
            $line->optionalDate('due'),
        );
    }
}
