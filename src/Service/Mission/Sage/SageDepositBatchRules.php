<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * Whose export a file of a class batch is (lot 8, step 8.6; conception § 15), guessed from its name
 * alone: pure, on primitives. Case, accents and separators do not count (« Copie de MOREL_Inès.txt »
 * reads as « moreliness »). In two tiers: the file name holds a student's login, or their name and
 * first name (in either order) - or else only their surname, when no other student of the
 * distribution bears it. A tier that points at two copies, or none, guesses nobody: a wrong guess
 * would put a deposit in somebody else's dossier, an empty one only asks the teacher to choose.
 */
final class SageDepositBatchRules
{
    /** A surname shorter than this is too likely to sit inside another word. */
    private const int MIN_SURNAME = 3;

    /** @param list<SageBatchCandidate> $candidates the members of every copy of the distribution */
    public static function guess(string $fileName, array $candidates): ?int
    {
        $name = self::compact(pathinfo($fileName, \PATHINFO_FILENAME));
        if ('' === $name) {
            return null;
        }

        $full = [];
        foreach ($candidates as $candidate) {
            foreach ([$candidate->login, $candidate->displayName, $candidate->sortName] as $form) {
                $compact = self::compact($form);
                if ('' !== $compact && str_contains($name, $compact)) {
                    $full[$candidate->copyId] = true;
                }
            }
        }
        if ([] !== $full) {
            return 1 === \count($full) ? array_key_first($full) : null;
        }

        $bearers = [];
        foreach ($candidates as $candidate) {
            $surname = self::compact(self::surname($candidate));
            if ('' !== $surname) {
                $bearers[$surname][$candidate->copyId] = true;
            }
        }
        $sole = [];
        foreach ($bearers as $surname => $copies) {
            if (1 === \count($copies) && mb_strlen($surname) >= self::MIN_SURNAME && str_contains($name, $surname)) {
                $sole[array_key_first($copies)] = true;
            }
        }

        return 1 === \count($sole) ? array_key_first($sole) : null;
    }

    /** The two spellings share the surname: the leading words of « Nom Prénom » that end « Prénom Nom ». */
    private static function surname(SageBatchCandidate $candidate): string
    {
        $display = self::words($candidate->displayName);
        $sort = self::words($candidate->sortName);
        for ($length = 1; $length < \count($sort); ++$length) {
            if (\array_slice($sort, 0, $length) === \array_slice($display, -$length)) {
                return implode('', \array_slice($sort, 0, $length));
            }
        }

        return '';
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::fold($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $words[] = $word;
        }

        return $words;
    }

    private static function compact(string $text): string
    {
        return implode('', self::words($text));
    }

    private static function fold(string $text): string
    {
        $text = mb_strtolower($text);
        $plain = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC')?->transliterate($text);

        return \is_string($plain) ? $plain : $text;
    }
}
