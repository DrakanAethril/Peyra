<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Regulatory\InvalidRegulatoryFile;
use App\Service\Regulatory\RegulatoryFile;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a convention's file (config/regulatory/conventions/idcc-<idcc>.yaml) and checks it whole:
 * a file with one fault is refused, every fault named with its key and its field, and nothing of
 * it is read. Pure.
 *
 * The schema is the prepared data's (plan, donnees/conventions/LISEZ-MOI.md): a header (`idcc`,
 * `title`, `short_title`, `signed_on`, `legifrance`, `consulted_on`, `scope`, `scope_source`,
 * `scope_verified`), the `categories` (code, label, executive), the grid's `levels` (code,
 * category, label, coefficient or null, and what it `becomes` after some months) and the `entries`: a millésime file's entries
 * (RegulatoryFile) with a key `agreement.idcc_<idcc>.<name>` and a `clause`, the type of the closed
 * catalogue whose forms check the value (AgreementClauseForms). A type or a form not built yet
 * refuses the file.
 *
 * @phpstan-import-type NextLevel from AgreementLevel
 */
final class AgreementFile
{
    private const array HEADER_FIELDS = ['idcc', 'title', 'short_title', 'signed_on', 'legifrance', 'consulted_on', 'scope', 'scope_source', 'scope_verified', 'categories', 'levels', 'entries'];

    private const string URL = '#^https?://\S+$#';

    /** @throws InvalidRegulatoryFile */
    public static function parse(string $yaml, string $fileName): AgreementDefinition
    {
        try {
            $document = Yaml::parse($yaml, Yaml::PARSE_DATETIME | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $error) {
            throw new InvalidRegulatoryFile($fileName, ['YAML illisible : '.$error->getMessage()]);
        }
        if (!\is_array($document) || array_is_list($document)) {
            throw new InvalidRegulatoryFile($fileName, ['le fichier ne contient pas d’en-tête « idcc », « categories », « levels », « entries ».']);
        }

        $problems = [];
        foreach (array_diff(array_map(strval(...), array_keys($document)), self::HEADER_FIELDS) as $unknown) {
            $problems[] = \sprintf('champ inconnu en tête de fichier : « %s ».', $unknown);
        }

        $idcc = $document['idcc'] ?? null;
        if (!\is_string($idcc) || 1 !== preg_match('/^\d{4}$/', $idcc)) {
            $problems[] = '« idcc » : quatre chiffres, entre guillemets (« \'3222\' »).';
            $idcc = null;
        } elseif (1 === preg_match('/^idcc-(\d{4})\.yaml$/', $fileName, $match) && $match[1] !== $idcc) {
            $problems[] = \sprintf('« idcc » doit valoir « %s », comme le nom du fichier.', $match[1]);
        }
        $title = self::text($document, 'title', $problems);
        $shortTitle = self::text($document, 'short_title', $problems);
        $scope = self::text($document, 'scope', $problems);
        $legifrance = self::url($document, 'legifrance', $problems, required: true);
        $scopeSource = self::url($document, 'scope_source', $problems, required: false);
        $consultedOn = RegulatoryFile::date($document['consulted_on'] ?? null);
        if (null === $consultedOn) {
            $problems[] = '« consulted_on » : une date AAAA-MM-JJ.';
        }
        $signedOn = null;
        if (null !== ($document['signed_on'] ?? null)) {
            $signedOn = RegulatoryFile::date($document['signed_on']);
            if (null === $signedOn) {
                $problems[] = '« signed_on » : une date AAAA-MM-JJ.';
            }
        }
        $scopeVerified = $document['scope_verified'] ?? null;
        if (!\is_bool($scopeVerified)) {
            $problems[] = '« scope_verified » : true ou false.';
        }

        $categories = self::categories($document['categories'] ?? null, $problems);
        $categoryCodes = array_map(static fn (AgreementCategory $category): string => $category->code, $categories);
        $levels = self::levels($document['levels'] ?? null, $categoryCodes, $problems);
        $levelCodes = array_map(static fn (AgreementLevel $level): string => $level->code, $levels);
        $withoutCoefficient = array_values(array_map(static fn (AgreementLevel $level): string => $level->code, array_filter($levels, static fn (AgreementLevel $level): bool => null === $level->coefficient)));
        $entries = self::entries($document['entries'] ?? null, $idcc, $categoryCodes, $levelCodes, $withoutCoefficient, $problems);

        if ([] !== $problems || null === $idcc || null === $title || null === $shortTitle || null === $scope || null === $legifrance || null === $consultedOn || !\is_bool($scopeVerified)) {
            throw new InvalidRegulatoryFile($fileName, [] !== $problems ? $problems : ['en-tête incomplet.']);
        }

        return new AgreementDefinition($idcc, $title, $shortTitle, $signedOn, $legifrance, $consultedOn, $scope, $scopeSource, $scopeVerified, $categories, $levels, $entries);
    }

    /**
     * @param list<string> $problems
     *
     * @return list<AgreementCategory>
     */
    private static function categories(mixed $node, array &$problems): array
    {
        if (!\is_array($node) || [] === $node || !array_is_list($node)) {
            $problems[] = '« categories » : une liste non vide.';

            return [];
        }
        $read = [];
        foreach ($node as $index => $raw) {
            $where = \sprintf('catégorie %d', $index + 1);
            if (!\is_array($raw) || [] !== array_diff(array_map(strval(...), array_keys($raw)), ['code', 'label', 'executive'])) {
                $problems[] = $where.' : les champs « code », « label », « executive », sans autre.';
                continue;
            }
            $code = $raw['code'] ?? null;
            $label = $raw['label'] ?? null;
            $executive = $raw['executive'] ?? null;
            if (!\is_string($code) || 1 !== preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
                $problems[] = $where.' : « code » en snake_case.';
                continue;
            }
            $where .= ' ('.$code.')';
            if (!\is_string($label) || '' === trim($label)) {
                $problems[] = $where.' : « label » est obligatoire.';
                continue;
            }
            if (!\is_bool($executive)) {
                $problems[] = $where.' : « executive » vaut true ou false.';
                continue;
            }
            foreach ($read as $category) {
                if ($category->code === $code) {
                    $problems[] = $where.' : code déjà employé.';
                    continue 2;
                }
            }
            $read[] = new AgreementCategory($code, trim($label), $executive);
        }

        return $read;
    }

    /**
     * @param list<string> $categories
     * @param list<string> $problems
     *
     * @return list<AgreementLevel>
     */
    private static function levels(mixed $node, array $categories, array &$problems): array
    {
        if (!\is_array($node) || [] === $node || !array_is_list($node)) {
            $problems[] = '« levels » : une liste non vide.';

            return [];
        }
        $read = [];
        foreach ($node as $index => $raw) {
            $where = \sprintf('niveau %d', $index + 1);
            if (!\is_array($raw) || [] !== array_diff(array_map(strval(...), array_keys($raw)), ['code', 'category', 'label', 'coefficient', 'becomes'])) {
                $problems[] = $where.' : les champs « code », « category », « label », « coefficient », et « becomes » s’il y a lieu, sans autre.';
                continue;
            }
            $code = $raw['code'] ?? null;
            if (!\is_string($code) || 1 !== preg_match('/^[A-Z0-9][A-Z0-9.-]*$/', $code)) {
                $problems[] = $where.' : « code » en majuscules, chiffres, tirets et points (« TAM-N5E3 », « IC2.3 »).';
                continue;
            }
            $where .= ' ('.$code.')';
            $category = $raw['category'] ?? null;
            $label = $raw['label'] ?? null;
            if (!\array_key_exists('coefficient', $raw)) {
                $problems[] = $where.' : « coefficient » est obligatoire (null sans coefficient).';
                continue;
            }
            $coefficient = $raw['coefficient'];
            if (!\is_string($category) || !\in_array($category, $categories, true)) {
                $problems[] = $where.' : « category » doit être une des catégories du fichier.';
                continue;
            }
            if (!\is_string($label) || '' === trim($label)) {
                $problems[] = $where.' : « label » est obligatoire.';
                continue;
            }
            if (null !== $coefficient && (!\is_int($coefficient) || $coefficient <= 0)) {
                $problems[] = $where.' : « coefficient » est un entier positif, ou null.';
                continue;
            }
            foreach ($read as $level) {
                if ($level->code === $code) {
                    $problems[] = $where.' : code déjà employé.';
                    continue 2;
                }
            }
            $becomes = null;
            if (\array_key_exists('becomes', $raw)) {
                $becomes = self::becomes($raw['becomes']);
                if (null === $becomes) {
                    $problems[] = $where.' : « becomes » : le niveau suivant et ses mois (level, after_months), et ceux d’une promotion s’il y a lieu (after_promotion : from, after_months).';
                    continue;
                }
            }
            $read[] = new AgreementLevel($code, $category, trim($label), $coefficient, $becomes);
        }
        $categoryOf = array_column($read, 'category', 'code');
        foreach ($read as $level) {
            $next = $level->becomes['level'] ?? null;
            if (null !== $next && ($next === $level->code || ($categoryOf[$next] ?? null) !== $level->category)) {
                $problems[] = \sprintf('niveau (%s) : « becomes » nomme un autre niveau de sa catégorie.', $level->code);
            }
            $from = $level->becomes['after_promotion']['from'] ?? null;
            if (null !== $from && !isset($categoryOf[$from])) {
                $problems[] = \sprintf('niveau (%s) : « after_promotion » nomme un niveau de la grille.', $level->code);
            }
        }

        return $read;
    }

    /** @return NextLevel|null null when it does not hold its form */
    private static function becomes(mixed $node): ?array
    {
        $next = self::months($node, 'level', ['after_promotion']);
        if (null === $next || !\is_array($node)) {
            return null;
        }
        $becomes = ['level' => $next[0], 'after_months' => $next[1]];
        if (!\array_key_exists('after_promotion', $node)) {
            return $becomes;
        }
        $promotion = self::months($node['after_promotion'], 'from');

        return null === $promotion ? null : $becomes + ['after_promotion' => ['from' => $promotion[0], 'after_months' => $promotion[1]]];
    }

    /**
     * A level under `$field` and a number of months, no other field than the optional ones.
     *
     * @param list<string> $optional
     *
     * @return array{string, int}|null
     */
    private static function months(mixed $node, string $field, array $optional = []): ?array
    {
        if (!\is_array($node) || [] !== array_diff(array_map(strval(...), array_keys($node)), [$field, 'after_months', ...$optional])) {
            return null;
        }
        $level = $node[$field] ?? null;
        $months = $node['after_months'] ?? null;

        return \is_string($level) && \is_int($months) && $months > 0 ? [$level, $months] : null;
    }

    /**
     * @param list<string> $categories
     * @param list<string> $levels
     * @param list<string> $withoutCoefficient
     * @param list<string> $problems
     *
     * @return list<AgreementFileEntry>
     */
    private static function entries(mixed $node, ?string $idcc, array $categories, array $levels, array $withoutCoefficient, array &$problems): array
    {
        if (!\is_array($node) || [] === $node || !array_is_list($node)) {
            $problems[] = '« entries » : une liste non vide.';

            return [];
        }
        $prefix = null === $idcc ? null : 'agreement.idcc_'.$idcc.'.';
        $keyProblem = static fn (string $key): ?string => null !== $prefix && (!str_starts_with($key, $prefix) || 3 !== \count(explode('.', $key)))
            ? \sprintf('« key » doit être de la forme %s<nom>.', $prefix)
            : null;

        $read = [];
        $seen = [];
        $clauseOf = [];
        foreach ($node as $index => $raw) {
            $where = \sprintf('entrée %d', $index + 1);
            if (!\is_array($raw)) {
                $problems[] = $where.' : ce n’est pas un tableau de champs.';
                continue;
            }
            $key = \is_string($raw['key'] ?? null) ? $raw['key'] : null;
            if (null !== $key) {
                $where .= ' ('.$key.')';
            }
            $entryProblems = [];
            $entry = RegulatoryFile::readEntry($raw, $entryProblems, ['clause'], $keyProblem);
            $clauseName = $raw['clause'] ?? null;
            $clause = \is_string($clauseName) ? AgreementClauseType::tryFrom($clauseName) : null;
            if (!\is_string($clauseName) || '' === $clauseName) {
                $entryProblems[] = '« clause » est obligatoire : le type de la clause dans le catalogue.';
            } elseif (null === $clause) {
                $entryProblems[] = \sprintf('« clause » : type pas encore construit « %s ».', $clauseName);
            } elseif (null !== $entry) {
                foreach (AgreementClauseForms::problems($clause, $entry->tree, $categories, $levels, $withoutCoefficient) as $problem) {
                    $entryProblems[] = $problem;
                }
            }
            foreach ($entryProblems as $problem) {
                $problems[] = $where.' : '.$problem;
            }
            if (null === $entry || null === $clause || [] !== $entryProblems) {
                continue;
            }
            if (isset($clauseOf[$entry->key]) && $clauseOf[$entry->key] !== $clause) {
                $problems[] = $where.' : la même clé porte un autre type de clause plus haut.';
                continue;
            }
            $identity = $entry->key.'@'.$entry->effectiveFrom->format('Y-m-d');
            if (isset($seen[$identity])) {
                $problems[] = \sprintf('%s : même clé et même date d’effet que l’entrée %d.', $where, $seen[$identity]);
                continue;
            }
            $seen[$identity] = $index + 1;
            $clauseOf[$entry->key] = $clause;
            $read[] = new AgreementFileEntry($clause, $entry);
        }

        return $read;
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<string>            $problems
     */
    private static function text(array $document, string $field, array &$problems): ?string
    {
        $value = $document[$field] ?? null;
        if (!\is_string($value) || '' === trim($value)) {
            $problems[] = \sprintf('« %s » est obligatoire.', $field);

            return null;
        }

        return trim($value);
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<string>            $problems
     */
    private static function url(array $document, string $field, array &$problems, bool $required): ?string
    {
        $value = $document[$field] ?? null;
        if (null === $value && !$required) {
            return null;
        }
        if (!\is_string($value) || 1 !== preg_match(self::URL, $value) || \strlen($value) > 500) {
            $problems[] = \sprintf('« %s » : une adresse http(s).', $field);

            return null;
        }

        return $value;
    }
}
