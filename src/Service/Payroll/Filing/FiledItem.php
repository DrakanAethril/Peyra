<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\PayrollRate;
use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\FiledHours;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollCeiling;
use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Payroll\Plan\PayrollItemSpec;

/**
 * What a rubrique of the plan de paie meant when a filing was made (lot 13, § 4.1), frozen: a payslip's line keeps its
 * code and amounts, the plan alone says that its base is the gross capped, or that its rate is the CSG's - what the
 * technical file declares the bases from, and the plan may change afterwards. `body` is a rank among the content's bodies;
 * `hours`, what its quantity counts, null when it counts no hours.
 */
final readonly class FiledItem
{
    public function __construct(
        public string $code,
        public PayrollBase $base,
        public PayrollCeiling $ceiling,
        public ?string $employeeRateKey,
        public ?string $employerRateKey,
        public ?int $body,
        public ?FiledHours $hours = null,
    ) {
    }

    public static function of(PayrollItemSpec $spec, ?int $body): self
    {
        $key = static fn (PayrollRate $rate): ?string => null === $rate->getReferenceKey() ? null : $rate->getReferenceKey().(null === $rate->getReferencePath() ? '' : '#'.$rate->getReferencePath());

        return new self($spec->code, $spec->base, $spec->ceiling, $key($spec->employeeRate), $key($spec->employerRate), $body, FiledHours::of($spec));
    }

    /** The meals an agreement's clause values and the employer provides (step 9D.3), read on the frozen key of the rate. */
    public function isMealProvided(): bool
    {
        return PayrollBase::EnteredCount === $this->base && AgreementClauseType::MealBenefit->value === $this->employeeRateKey;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['code' => $this->code, 'base' => $this->base->value, 'ceiling' => $this->ceiling->value, 'employeeRateKey' => $this->employeeRateKey, 'employerRateKey' => $this->employerRateKey, 'body' => $this->body, 'hours' => $this->hours?->value];
    }

    public static function read(SnapshotReader $read): self
    {
        $hours = $read->nullableString('hours');

        return new self($read->string('code'), PayrollBase::from($read->string('base')), PayrollCeiling::from($read->string('ceiling')), $read->nullableString('employeeRateKey'), $read->nullableString('employerRateKey'), $read->nullableInt('body'), null === $hours ? null : FiledHours::from($hours));
    }
}
