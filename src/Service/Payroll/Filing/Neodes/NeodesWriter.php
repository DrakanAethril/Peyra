<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

use App\Enum\Payroll\SocialFilingNature;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Writes the rubriques of one technical file in the order they are handed over (lot 13, § 4), and refuses what the norm
 * does: a rubrique outside NeodesRubrics, one its table of usages forbids for this nature, a value too long, one written
 * out of order inside its block. An empty value writes nothing. What cannot be written is said through omit(). One
 * writer, one file.
 */
final class NeodesWriter
{
    /** @var list<array{block: string, employee: ?string, lines: list<NeodesLine>}> */
    private array $blocks = [];
    /** @var array<string, array{text: string, rubrics: non-empty-list<string>, names: array<string, string>}> */
    private array $omissions = [];
    private ?string $employee = null;

    public function __construct(public readonly SocialFilingNature $nature)
    {
    }

    /** The employee the blocks opened from now on are about, null for the employer's. */
    public function about(?string $employee): void
    {
        $this->employee = $employee;
    }

    public function open(string $block): void
    {
        $this->blocks[] = ['block' => $block, 'employee' => $this->employee, 'lines' => []];
    }

    /** A rubrique of the block opened last, by its last three digits: the value of the file, then its meaning - the value itself when none is given. */
    public function put(string $rubric, ?string $written, ?string $plain = null): void
    {
        if (null === $written || '' === $written) {
            return;
        }
        $last = array_key_last($this->blocks) ?? throw new \LogicException('No block is open.');
        $number = $this->blocks[$last]['block'].'.'.$rubric;
        $previous = array_last($this->blocks[$last]['lines'])?->rubric;
        match (true) {
            !NeodesRubrics::allows($number, $this->nature) => throw new \LogicException(\sprintf('Rubrique %s is forbidden in « %s ».', $number, $this->nature->label())),
            mb_strlen($written) > NeodesRubrics::length($number) => throw new \LogicException(\sprintf('Rubrique %s is too long: « %s ».', $number, $written)),
            null !== $previous && $previous >= $number => throw new \LogicException(\sprintf('Rubrique %s comes after %s.', $number, $previous)),
            default => $this->blocks[$last]['lines'][] = new NeodesLine($number, $written, $plain ?? $written),
        };
    }

    public function date(string $rubric, ?\DateTimeImmutable $day): void
    {
        $this->put($rubric, $day?->format('dmY'), null === $day ? null : FrenchFormat::date($day));
    }

    /** The first day of a month, said as the month. */
    public function month(string $rubric, \DateTimeImmutable $month): void
    {
        $this->put($rubric, $month->format('01mY'), mb_ucfirst(FrenchFormat::period($month)));
    }

    public function amount(string $rubric, Money $amount): void
    {
        $this->put($rubric, (string) $amount->toDecimal()->toScale(2), FrenchFormat::amountInEuros($amount));
    }

    /** A quantity with two decimals; `$plain` turns « 151,67 » into « 151,67 heures ». */
    public function quantity(string $rubric, BigDecimal|string $value, string $plain = '%s'): void
    {
        $value = BigDecimal::of($value)->toScale(2, RoundingMode::HalfUp);
        $this->put($rubric, (string) $value, \sprintf($plain, FrenchFormat::quantity($value)));
    }

    /**
     * Says what the file leaves out: once for everybody, or with the employee's name each time it is about one of them.
     *
     * @param non-empty-list<string> $rubrics
     */
    public function omit(string $text, array $rubrics, ?string $name = null): void
    {
        $this->omissions[$text] ??= ['text' => $text, 'rubrics' => $rubrics, 'names' => []];
        if (null !== $name) {
            $this->omissions[$text]['names'][$name] = $name;
        }
    }

    /** The file, its total written. */
    public function file(string $name): NeodesFile
    {
        $this->about(null);
        $this->blocks = array_values(array_filter($this->blocks, static fn (array $block): bool => [] !== $block['lines']));
        $this->open('S90.G00.90');
        $count = 2 + array_sum(array_map(static fn (array $block): int => \count($block['lines']), $this->blocks));
        $this->put('001', (string) $count, \sprintf('%d rubriques', $count));
        $this->put('002', '1', '1 déclaration');
        $blocks = [];
        $first = 1;
        foreach ($this->blocks as $block) {
            if ([] !== $block['lines']) {
                $blocks[] = new NeodesBlock($block['block'], $block['employee'], $first, $block['lines']);
                $first += \count($block['lines']);
            }
        }

        return new NeodesFile($name, $blocks, array_values(array_map(static fn (array $omission): NeodesOmission => new NeodesOmission($omission['text'], $omission['rubrics'], array_values($omission['names'])), $this->omissions)));
    }
}
