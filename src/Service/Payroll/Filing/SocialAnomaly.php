<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\SocialAnomalyCode;

/**
 * One anomaly of a filing on the simulated social portal (lot 13, § 3): its code, the sentence that names what is wrong -
 * never the value expected -, the rule level G adds, and the matricules it is about, which « Corriger » opens. Kept on
 * the filing as it was said that day.
 */
final readonly class SocialAnomaly
{
    /** @param list<string> $employees matricules */
    public function __construct(public SocialAnomalyCode $code, public string $motive, public string $explanation, public array $employees = [])
    {
    }

    /** @param list<string> $employees */
    public static function of(SocialAnomalyCode $code, string $motive, array $employees = []): self
    {
        return new self($code, $motive, $code->explanation(), $employees);
    }

    /** @return array{code: string, motive: string, explanation: string, employees: list<string>} */
    public function toArray(): array
    {
        return ['code' => $this->code->value, 'motive' => $this->motive, 'explanation' => $this->explanation, 'employees' => $this->employees];
    }

    /** @param array{code: string, motive: string, explanation: string, employees: list<string>} $data */
    public static function fromArray(array $data): self
    {
        return new self(SocialAnomalyCode::from($data['code']), $data['motive'], $data['explanation'], $data['employees']);
    }
}
