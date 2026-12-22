<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Payroll\PayrollBodyKind;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\BuildFormat;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\BuildShapeError;
use App\Service\Dossier\Build\Format\FormatReader;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Plan\PayrollItemDraft;
use App\Service\Payroll\Settings\PayrollEstablishmentDraft;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * What a prolonged construction starts from (conception § 17.5.7): the copy of a template, read once when the
 * construction is created (BuildBaseReader) and kept on it (`dossier_build.base`), since the same template changes as
 * the chunks are installed. Its company is a chunk `societe` in the format's own shape, read by the format's reader,
 * which each family of the validator plays as it plays a received one; the rest is what the copy holds at its date -
 * the payroll's settings and employees (as the screens' drafts), the year to date of the payslips validated, the
 * end of its first bank statement left to reconcile, the treasury, the dues, the stock, the subscriptions, the fixed assets, the result to allocate - which each family takes
 * where the chunk `ouverture` and the months would have left it. Its loans are those of the constructions the template
 * comes from: Peyra keeps no fiche of a loan (A-VERIFIER).
 *
 * Stored as the array `toArray()` gives (amounts in cents, days as « Y-m-d »), read back whole by `fromArray()`.
 */
final readonly class BuildBase
{
    public const int VERSION = 1;

    /**
     * @param ?array{agreement: ?string, establishment: PayrollEstablishmentDraft, bodies: list<array{kind: PayrollBodyKind, name: string, reference: string, account: ?string}>, items: list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>} $payroll
     * @param list<list<EmployeeDraft>>                                                        $employees each employee's hire, then its later terms
     * @param list<array{number: string, draft: ExitDraft}>                                   $exits
     * @param array<array-key, list<array{month: \DateTimeImmutable, figures: array<string, int>, charged: ?array<array-key, BigDecimal>}>> $payslips by registration number, the figures of each month validated and the bases its contributions were charged on (null in a base read before step 9B.10b)
     * @param array<array-key, Money>                                                          $treasury  the banks' and tills' balances at the date
     * @param array<array-key, BigDecimal>                                                     $stock     the articles followed, their quantity at the date
     * @param array<array-key, array{due: Money, receivable: bool}>                           $dues      what is left to settle, by « third party|number »
     * @param array<array-key, list<array{amount: Money, rate: ?string}>>                     $advances  each third party's advances not imputed yet
     * @param list<array{supplier: string, first: \DateTimeImmutable, day: int, count: int, pattern: string, gross: Money, rate: string, registered: int}> $subscriptions
     * @param array<array-key, array{inService: \DateTimeImmutable, disposed: bool}>          $assets
     * @param list<string>                                                                     $purchases « supplier|number » of the purchases booked
     * @param list<BuildRecord>                                                                $loans     each loan, its `released_on` given
     * @param array<string, mixed>                                                             $raw       what `toArray()` gives back
     */
    private function __construct(
        public \DateTimeImmutable $date,
        public BuildDocument $company,
        public ?array $payroll,
        public array $employees,
        public array $exits,
        public array $payslips,
        public ?\DateTimeImmutable $payrollTo,
        public array $treasury,
        public array $stock,
        public array $dues,
        public array $advances,
        public array $subscriptions,
        public array $assets,
        public Money $result,
        public Money $retained,
        public bool $allocated,
        public array $purchases,
        public array $loans,
        public Money $corporateTaxOwed,
        public ?\DateTimeImmutable $openStatementEnd,
        private array $raw,
    ) {
    }

    /**
     * Reads a base the way BuildBaseReader wrote it.
     *
     * @throws BuildShapeError when its company does not read as a chunk `societe` (the copy cannot be prolonged)
     */
    public static function fromArray(array $raw): self
    {
        $map = static fn (mixed $value): array => \is_array($value) ? $value : [];
        $text = static fn (mixed $value): string => \is_string($value) ? $value : (\is_int($value) ? (string) $value : '');
        $cents = static fn (mixed $value): Money => Money::cents(\is_int($value) ? $value : 0);
        $day = static fn (mixed $value): \DateTimeImmutable => new \DateTimeImmutable($text($value));
        $date = $day($raw['date'] ?? null);

        $company = BuildDocumentReader::fromData(['format' => BuildFormat::current(), 'chunk' => BuildChunkKind::Company->value] + $map($raw['societe'] ?? null));

        $payroll = null;
        if (\is_array($raw['payroll'] ?? null)) {
            $settings = $raw['payroll'];
            $bodies = [];
            foreach ($map($settings['bodies'] ?? null) as $body) {
                $body = $map($body);
                $bodies[] = ['kind' => PayrollBodyKind::from($text($body['kind'] ?? null)), 'name' => $text($body['name'] ?? null), 'reference' => $text($body['reference'] ?? null), 'account' => '' === $text($body['account'] ?? null) ? null : $text($body['account'])];
            }
            $items = [];
            foreach ($map($settings['items'] ?? null) as $item) {
                $item = $map($item);
                $items[] = ['draft' => self::fill(new PayrollItemDraft(), $map($item['draft'] ?? null)), 'body' => PayrollBodyKind::tryFrom($text($item['body'] ?? null))];
            }
            $payroll = [
                'agreement' => '' === $text($settings['agreement'] ?? null) ? null : $text($settings['agreement']),
                'establishment' => self::fill(new PayrollEstablishmentDraft(), $map($settings['establishment'] ?? null)),
                'bodies' => $bodies,
                'items' => $items,
            ];
        }
        $employees = [];
        foreach ($map($raw['employees'] ?? null) as $drafts) {
            $employees[] = array_values(array_map(static fn (mixed $draft): EmployeeDraft => self::fill(new EmployeeDraft(), $map($draft)), $map($drafts)));
        }
        $exits = [];
        foreach ($map($raw['exits'] ?? null) as $exit) {
            $exit = $map($exit);
            $exits[] = ['number' => $text($exit['number'] ?? null), 'draft' => self::fill(new ExitDraft(), $map($exit['draft'] ?? null))];
        }
        $payslips = [];
        foreach ($map($raw['payslips'] ?? null) as $number => $months) {
            foreach ($map($months) as $month) {
                $month = $map($month);
                $figures = [];
                foreach ($map($month['figures'] ?? null) as $figure => $value) {
                    $figures[(string) $figure] = \is_int($value) ? $value : 0;
                }
                $charged = \is_array($month['charged'] ?? null) ? array_map(static fn (mixed $base): BigDecimal => BigDecimal::of($text($base)), $month['charged']) : null;
                $payslips[$number][] = ['month' => $day($text($month['month'] ?? null).'-01'), 'figures' => $figures, 'charged' => $charged];
            }
        }
        $treasury = [];
        foreach ($map($raw['treasury'] ?? null) as $account => $balance) {
            $treasury[$account] = $cents($balance);
        }
        $stock = [];
        foreach ($map($raw['stock'] ?? null) as $article => $quantity) {
            $stock[$article] = BigDecimal::of($text($quantity));
        }
        $dues = [];
        foreach ($map($raw['dues'] ?? null) as $due) {
            $due = $map($due);
            $dues[$text($due['key'] ?? null)] = ['due' => $cents($due['due'] ?? null), 'receivable' => true === ($due['receivable'] ?? null)];
        }
        $advances = [];
        foreach ($map($raw['advances'] ?? null) as $third => $list) {
            foreach ($map($list) as $advance) {
                $advance = $map($advance);
                $advances[$third][] = ['amount' => $cents($advance['amount'] ?? null), 'rate' => '' === $text($advance['rate'] ?? null) ? null : $text($advance['rate'])];
            }
        }
        $subscriptions = [];
        foreach ($map($raw['subscriptions'] ?? null) as $subscription) {
            $subscription = $map($subscription);
            $subscriptions[] = [
                'supplier' => $text($subscription['supplier'] ?? null),
                'first' => $day($subscription['first'] ?? null),
                'day' => \is_int($subscription['day'] ?? null) ? $subscription['day'] : 1,
                'count' => \is_int($subscription['count'] ?? null) ? $subscription['count'] : 0,
                'pattern' => $text($subscription['pattern'] ?? null),
                'gross' => $cents($subscription['gross'] ?? null),
                'rate' => $text($subscription['rate'] ?? null),
                'registered' => \is_int($subscription['registered'] ?? null) ? $subscription['registered'] : 0,
            ];
        }
        $assets = [];
        foreach ($map($raw['assets'] ?? null) as $code => $asset) {
            $asset = $map($asset);
            $assets[$code] = ['inService' => $day($asset['in_service'] ?? null), 'disposed' => true === ($asset['disposed'] ?? null)];
        }
        $loans = [];
        foreach ($map($raw['loans'] ?? null) as $loan) {
            $record = FormatReader::read(BuildFormat::loan(), $loan);
            $loans[] = $record instanceof BuildRecord ? $record : throw new \LogicException('A loan reads as a record.');
        }
        $payrollTo = $text($raw['payroll_to'] ?? null);
        $openStatementEnd = $text($raw['open_statement_end'] ?? null);

        return new self(
            $date,
            $company,
            $payroll,
            $employees,
            $exits,
            $payslips,
            '' === $payrollTo ? null : $day($payrollTo),
            $treasury,
            $stock,
            $dues,
            $advances,
            $subscriptions,
            $assets,
            $cents($raw['result'] ?? null),
            $cents($raw['retained'] ?? null),
            true === ($raw['allocated'] ?? null),
            array_values(array_map($text, $map($raw['purchases'] ?? null))),
            $loans,
            $cents($raw['corporate_tax_owed'] ?? null),
            '' === $openStatementEnd ? null : $day($openStatementEnd),
            $raw,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->raw;
    }

    /** The template's own payroll, or none. */
    public function hasPayroll(): bool
    {
        return null !== $this->payroll;
    }

    /** The open exercise of the copy: its first and last days. */
    public function exercise(): array
    {
        $start = null;
        $end = null;
        foreach ($this->company->record->records('exercises') as $exercise) {
            if (!$exercise->bool('closed')) {
                $start = $exercise->date('start');
                $end = $exercise->date('end');
            }
        }

        return [$start ?? $this->date, $end ?? $this->date];
    }

    /** A draft's fields, as stored (its errors left out). */
    public static function props(object $draft): array
    {
        $props = get_object_vars($draft);
        unset($props['errors']);

        return $props;
    }

    /**
     * @template T of object
     *
     * @param T                   $draft
     * @param array<array-key, mixed> $props
     *
     * @return T
     */
    private static function fill(object $draft, array $props): object
    {
        foreach ($props as $name => $value) {
            if (\is_string($name) && 'errors' !== $name && property_exists($draft, $name)) {
                $draft->{$name} = $value;
            }
        }

        return $draft;
    }
}
