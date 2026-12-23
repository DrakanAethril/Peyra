<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SocialFilingNature;
use App\Service\Shared\DateValue;

/**
 * An event as a person typed it (lot 13, § 6.6), before EventDraftRules checks it: whose, the dates its nature asks for
 * - « 2026-05-31 » (Px:DateInput) -, who broke the contract when the fiche does not say. `leave` is the number of the
 * leave a return ends; `filing`, a filing it takes up again: the one in force it replaces, or a rejected one.
 */
final class EventDraft
{
    /** What each nature takes besides the employee. */
    public const array FIELDS = [
        SocialFilingNature::SickLeave->value => ['firstDay', 'lastWorkedOn', 'workedOnFirstDay', 'expectedEnd', 'noticedOn'],
        SocialFilingNature::EarlyReturn->value => ['returnOn'],
        SocialFilingNature::ContractEnd->value => ['lastWorkedOn', 'interviewOn', 'endedBy'],
    ];

    /** @var array<string, string> by field */
    public array $values = [];

    /** @var array<string, string> by field */
    public array $errors = [];

    public function __construct(public readonly SocialFilingNature $nature, public string $employee = '', public string $leave = '', public string $filing = '')
    {
    }

    /** @param callable(string): string $value what was typed in a field, trimmed */
    public static function typed(SocialFilingNature $nature, callable $value, string $leave = ''): self
    {
        $draft = new self($nature, $value('employee'), $leave, $value('filing'));
        foreach (self::FIELDS[$nature->value] as $field) {
            $draft->values[$field] = $value($field);
        }

        return $draft;
    }

    /** The dates a filing declared, to correct them: the person's own, as they typed them. */
    public static function again(SocialFiling $filing): self
    {
        $content = $filing->getEvent();
        $draft = new self($filing->getNature(), $content->person->number, $content instanceof FiledReturn ? $content->leaveNumber : '', $filing->getNumber());
        $day = static fn (?\DateTimeImmutable $day): string => $day?->format('Y-m-d') ?? '';
        $draft->values = match (true) {
            $content instanceof FiledSickLeave => [
                'firstDay' => $day($content->leave->firstDay), 'lastWorkedOn' => $day($content->leave->lastWorkedOn), 'workedOnFirstDay' => $content->leave->workedOnFirstDay ? '1' : '',
                'expectedEnd' => $day($content->leave->expectedEnd), 'noticedOn' => $day($content->leave->noticedOn),
            ],
            $content instanceof FiledReturn => ['returnOn' => $day($content->returnOn)],
            $content instanceof FiledContractEnd => ['lastWorkedOn' => $day($content->end->lastWorkedOn), 'interviewOn' => $day($content->end->interviewOn), 'endedBy' => $content->end->endedBy->value ?? ''],
            default => [],
        };

        return $draft;
    }

    public function value(string $field): string
    {
        return $this->values[$field] ?? '';
    }

    /** A date field, null when empty or unreadable. */
    public function date(string $field): ?\DateTimeImmutable
    {
        return DateValue::parse($this->value($field));
    }

    public function isTicked(string $field): bool
    {
        return '1' === $this->value($field);
    }

    public function error(string $field): ?string
    {
        return $this->errors[$field] ?? null;
    }

    /** @return array<string, string> the filled fields, as a page carries them to the next */
    public function carried(): array
    {
        return array_filter(['employee' => $this->employee, 'filing' => $this->filing, ...$this->values], static fn (string $value): bool => '' !== $value);
    }
}
