<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\Payroll\SocialFilingNature;
use App\Service\Payroll\Filing\Neodes\NeodesFile;

/**
 * Reads a technical file against the DSN's norm (lot 13, § 4), from an extract of the cahier technique kept apart from the
 * code that writes: the usages of each rubrique by nature, its length and its expression; the order of the blocks and
 * their parents; the count of the last block.
 */
trait NeodesNorm
{
    /** The blocks each one takes under it, in their order; '' is the root. */
    private const array CHILDREN = [
        '' => ['S10.G00.00'],
        'S10.G00.00' => ['S10.G00.01', 'S20.G00.05', 'S90.G00.90'],
        'S10.G00.01' => ['S10.G00.02'],
        'S20.G00.05' => ['S20.G00.07', 'S21.G00.06'],
        'S21.G00.06' => ['S21.G00.11'],
        'S21.G00.11' => ['S21.G00.20', 'S21.G00.30'],
        'S21.G00.30' => ['S21.G00.40', 'S21.G00.50', 'S21.G00.86'],
        'S21.G00.40' => ['S21.G00.60', 'S21.G00.62', 'S21.G00.65', 'S21.G00.71'],
        'S21.G00.62' => ['S21.G00.63'],
        'S21.G00.50' => ['S21.G00.51', 'S21.G00.52', 'S21.G00.54', 'S21.G00.58', 'S21.G00.78'],
        'S21.G00.51' => ['S21.G00.53'],
    ];

    private static function assertFollowsTheNorm(NeodesFile $file, SocialFilingNature $nature, string $what): void
    {
        $norm = self::norm();
        $rank = array_search($nature, [SocialFilingNature::Monthly, SocialFilingNature::SickLeave, SocialFilingNature::EarlyReturn, SocialFilingNature::ContractEnd], true);
        $path = [['', -1]];
        $faults = [];
        $omitted = implode(' ', array_map(static fn ($omission): string => implode(' ', $omission->rubrics), $file->omissions));
        foreach ($file->blocks as $block) {
            // The parent is the nearest open block that takes this one; its children follow each other in the norm's order.
            while ([] !== $path && !\in_array($block->block, self::CHILDREN[$path[\count($path) - 1][0]] ?? [], true)) {
                array_pop($path);
            }
            if ([] === $path) {
                $faults[] = $block->block.' has no parent there';
                break;
            }
            [$parent, $before] = array_pop($path);
            $place = (int) array_search($block->block, self::CHILDREN[$parent], true);
            if ($place < $before) {
                $faults[] = $block->block.' comes too late under '.$parent;
            }
            array_push($path, [$parent, $place], [$block->block, -1]);
            $written = array_map(static fn ($line): string => $line->rubric, $block->lines);
            $sorted = $written;
            sort($sorted, \SORT_STRING);
            if ($sorted !== $written || array_unique($written) !== $written) {
                $faults[] = $block->block.' is out of order';
            }
            foreach ($norm as $rubric => $rule) {
                if (str_starts_with($rubric, $block->block.'.') && 'O' === $rule['usages'][$rank] && !\in_array($rubric, $written, true) && !str_contains($omitted, $rubric)) {
                    $faults[] = $rubric.' is required and neither written nor said';
                }
            }
            foreach ($block->lines as $line) {
                $rule = $norm[$line->rubric] ?? null;
                if (null === $rule || '-' === $rule['usages'][$rank]) {
                    $faults[] = $line->rubric.' is not allowed';
                    continue;
                }
                $length = mb_strlen($line->written);
                if ($length < $rule['min'] || $length > $rule['max'] || ('' !== $rule['expression'] && 1 !== preg_match('/^(?:'.$rule['expression'].')$/u', $line->written))) {
                    $faults[] = $line->text().' has a wrong value';
                }
                if ($line->written !== trim($line->written) || '' === trim($line->plain)) {
                    $faults[] = $line->text().' is empty or padded';
                }
            }
        }
        self::assertSame([], array_values(array_unique($faults)), $what);
        $lines = $file->lines();
        self::assertSame(["S90.G00.90.001,'".\count($lines)."'", "S90.G00.90.002,'1'"], [$lines[\count($lines) - 2]->text(), $lines[\count($lines) - 1]->text()], $what);
        $bytes = $file->bytes();
        self::assertSame(\count($lines), substr_count($bytes, "\r\n"), 'As many lines in the file as in the preview.');
        self::assertDoesNotMatchRegularExpression('/(?<!\r)\n|\r(?!\n)|[^\r\n -~\xA0-\xFF]/', $bytes, $what);
        self::assertLessThanOrEqual(256, max(array_map(strlen(...), explode("\r\n", $bytes))), $what);
        self::assertSame(1, substr_count($bytes, "S10.G00.00.005,'01'\r\n"), 'A trial, always.');
        self::assertStringStartsWith("S10.G00.00.001,'PEYRA SIMULATION'\r\n", $bytes);
    }

    /** @return array<string, array{usages: string, min: int, max: int, expression: string}> */
    private static function norm(): array
    {
        $rules = [];
        foreach (file(__DIR__.'/../Fixtures/Payroll/dsn_p26v01.tsv', \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!str_starts_with($line, '#')) {
                [$rubric, $usages, $min, $max, $expression] = explode("\t", $line);
                $rules[$rubric] = ['usages' => $usages, 'min' => (int) $min, 'max' => (int) $max, 'expression' => $expression];
            }
        }

        return $rules;
    }
}
