<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Service\Mission\Sage\SageBatchCandidate;
use App\Service\Mission\Sage\SageDepositBatchRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whose export a file of a class batch is, from its name alone (lot 8, step 8.6). */
final class SageDepositBatchRulesTest extends TestCase
{
    /** @return list<SageBatchCandidate> */
    private static function class(): array
    {
        return [
            new SageBatchCandidate(1, 'ines.morel', 'Inès Morel', 'Morel Inès'),
            new SageBatchCandidate(2, 'lucas.bernard', 'Lucas Bernard', 'Bernard Lucas'),
            new SageBatchCandidate(3, 'jean.martin', 'Jean Martin', 'Martin Jean'),
            new SageBatchCandidate(4, 'marie.martin', 'Marie Martin', 'Martin Marie'),
            new SageBatchCandidate(5, 'anne.dupont-leroy', 'Anne Dupont Leroy', 'Dupont Leroy Anne'),
            // A group's copy: its two members.
            new SageBatchCandidate(6, 'paul.roux', 'Paul Roux', 'Roux Paul'),
            new SageBatchCandidate(6, 'zoe.vidal', 'Zoé Vidal', 'Vidal Zoé'),
        ];
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function names(): iterable
    {
        yield 'the login' => ['ines.morel.txt', 1];
        yield 'case and accents do not count' => ['INES_MOREL_avril.TXT', 1];
        yield 'name then first name, any separator' => ['MOREL-Inès export.csv', 1];
        yield 'first name then name' => ['Copie de Lucas Bernard.txt', 2];
        yield 'the surname alone, when nobody else bears it' => ['export_bernard.txt', 2];
        yield 'a surname borne twice guesses nobody' => ['martin.txt', null];
        yield 'both homonyms named: the full name decides' => ['martin_marie.txt', 4];
        yield 'a compound surname' => ['DUPONT LEROY.txt', 5];
        yield 'a member of a group points at the group copy' => ['vidal.txt', 6];
        yield 'two students in one name guess nobody' => ['morel-bernard.txt', null];
        yield 'nobody named' => ['fec-avril.txt', null];
        yield 'a surname too short to be sure is not enough' => ['ro.txt', null];
        yield 'an empty name' => ['.txt', null];
    }

    #[DataProvider('names')]
    public function testGuess(string $fileName, ?int $expected): void
    {
        self::assertSame($expected, SageDepositBatchRules::guess($fileName, self::class()));
    }

    public function testNobodyToGuessAmong(): void
    {
        self::assertNull(SageDepositBatchRules::guess('ines.morel.txt', []));
    }
}
