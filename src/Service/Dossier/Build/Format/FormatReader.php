<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Reads a decoded JSON value against its FormatNode and converts it (BuildRecord), or throws the first fault of shape
 * with its path (BuildShapeError). Pure: no database, no clock. In an object, a key the shape does not declare is
 * refused first - « Peyra calcule ce montant » when it carries what Peyra computes, else the closest key named - then
 * the declared keys are read in their declared order.
 */
final class FormatReader
{
    private const string AMOUNT = '/^\d{1,13}\.\d{2}$/';
    private const string SIGNED_AMOUNT = '/^-?\d{1,13}\.\d{2}$/';
    private const string QUANTITY = '/^\d{1,9}(\.\d{1,3})?$/';
    private const string RATE = '/^\d{1,3}(\.\d{1,4})?$/';
    private const string CODE = '/^[A-Za-z0-9][A-Za-z0-9_.\-]*$/';

    public static function read(FormatNode $node, mixed $value, string $path = ''): mixed
    {
        return match ($node->kind) {
            FormatNodeKind::Object => self::object($node->fields, $node->required, $node->computed, $value, $path),
            FormatNodeKind::Union => self::union($node, $value, $path),
            FormatNodeKind::List => self::list($node, $value, $path),
            FormatNodeKind::Map => self::map($node, $value, $path),
            FormatNodeKind::Text => self::text($node, $value, $path),
            FormatNodeKind::Code => self::code($node, $value, $path),
            FormatNodeKind::Amount, FormatNodeKind::SignedAmount => self::amount($node, $value, $path),
            FormatNodeKind::Quantity, FormatNodeKind::Rate => self::decimal($node, $value, $path),
            FormatNodeKind::Date => self::date($value, $path),
            FormatNodeKind::Month => self::month($value, $path),
            FormatNodeKind::Integer => self::integer($node, $value, $path),
            FormatNodeKind::Boolean => \is_bool($value) ? $value : throw self::type($path, $value, 'true ou false (sans guillemets)'),
            FormatNodeKind::Choice => self::choice($node, $value, $path),
            FormatNodeKind::Account => self::account($node, $value, $path),
        };
    }

    public static function at(string $path, string $key): string
    {
        return '' === $path ? $key : $path.'.'.$key;
    }

    /**
     * @param array<string, FormatNode> $fields
     * @param list<string>              $required
     * @param array<string, string>     $computed
     */
    private static function object(array $fields, array $required, array $computed, mixed $value, string $path): BuildRecord
    {
        if (!\is_array($value) || ([] !== $value && array_is_list($value))) {
            throw self::type($path, $value, 'un objet JSON entre accolades');
        }
        foreach (array_keys($value) as $key) {
            $key = (string) $key;
            if (isset($fields[$key])) {
                continue;
            }
            $at = self::at($path, $key);
            if (isset($computed[$key]) || \in_array($key, ComputedByPeyra::KEYS, true)) {
                throw new BuildShapeError(BuildRefusalCode::ComputedKey, $at, \sprintf('Peyra calcule « %s » : %s', $key, $computed[$key] ?? 'ce montant ne s’écrit jamais dans un document.'), \sprintf('Retire « %s » : Peyra le calcule à partir des faits du document, et dossier_get le montre.', $key));
            }
            $closest = self::closest($key, array_keys($fields));
            throw new BuildShapeError(BuildRefusalCode::UnknownKey, $at, \sprintf('La clé « %s » n’existe pas ici.%s', $key, null === $closest ? '' : ' La clé connue la plus proche est « '.$closest.' ».'), \sprintf('Clés permises ici : %s. Relis format_guide pour cette partie.', implode(', ', array_keys($fields))));
        }
        $values = [];
        foreach ($fields as $key => $node) {
            $item = $value[$key] ?? null;
            if (null === $item) {
                if (\in_array($key, $required, true)) {
                    throw new BuildShapeError(BuildRefusalCode::MissingKey, self::at($path, $key), \sprintf('La clé « %s » est obligatoire ici.', $key), 'Ajoute-la : format_guide dit ce qu’elle porte.');
                }
                continue;
            }
            $values[$key] = self::read($node, $item, self::at($path, $key));
        }

        return new BuildRecord($values, $value);
    }

    private static function union(FormatNode $node, mixed $value, string $path): BuildRecord
    {
        if (!\is_array($value) || array_is_list($value)) {
            throw self::type($path, $value, 'un objet JSON entre accolades');
        }
        $choice = $value[$node->discriminator] ?? null;
        if (null === $choice) {
            throw new BuildShapeError(BuildRefusalCode::MissingKey, self::at($path, $node->discriminator), \sprintf('La clé « %s » est obligatoire ici.', $node->discriminator), \sprintf('Ajoute-la : une valeur parmi %s.', implode(', ', array_keys($node->variants))));
        }
        $variant = \is_string($choice) ? ($node->variants[$choice] ?? null) : null;
        if (null === $variant) {
            throw self::choiceError(self::at($path, $node->discriminator), $choice, array_keys($node->variants));
        }
        $fields = [$node->discriminator => FormatNode::choice(array_keys($node->variants))] + $node->fields + $variant->fields;
        $required = [$node->discriminator, ...$node->required, ...$variant->required];

        return self::object($fields, $required, $variant->computed, $value, $path);
    }

    /** @return list<mixed> */
    private static function list(FormatNode $node, mixed $value, string $path): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw self::type($path, $value, 'une liste JSON entre crochets');
        }
        if (\count($value) > $node->maxItems) {
            throw new BuildShapeError(BuildRefusalCode::TooMany, $path, \sprintf('Cette liste compte %d éléments ; %d au plus sont permis.', \count($value), $node->maxItems), 'Découpe : envoie le reste dans un morceau suivant, ou retire des éléments.');
        }
        $out = [];
        foreach ($value as $index => $item) {
            $out[] = self::read($node->item ?? throw new \LogicException('A list declares its item.'), $item, $path.'['.$index.']');
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function map(FormatNode $node, mixed $value, string $path): array
    {
        if (!\is_array($value) || ([] !== $value && array_is_list($value))) {
            throw self::type($path, $value, 'un objet JSON dont chaque clé est '.$node->keyLabel);
        }
        if (\count($value) > $node->maxItems) {
            throw new BuildShapeError(BuildRefusalCode::TooMany, $path, \sprintf('Cette table compte %d entrées ; %d au plus sont permises.', \count($value), $node->maxItems), 'Retire des entrées.');
        }
        $out = [];
        foreach ($value as $key => $item) {
            $key = (string) $key;
            if (1 !== preg_match($node->keyPattern, $key)) {
                throw new BuildShapeError(BuildRefusalCode::CodeFormat, self::at($path, $key), \sprintf('« %s » n’est pas %s.', $key, $node->keyLabel), \sprintf('Chaque clé de cette table est %s.', $node->keyLabel));
            }
            $out[$key] = self::read($node->item ?? throw new \LogicException('A table declares its item.'), $item, self::at($path, $key));
        }

        return $out;
    }

    private static function text(FormatNode $node, mixed $value, string $path): string
    {
        if (!\is_string($value)) {
            throw self::type($path, $value, 'un texte entre guillemets');
        }
        $text = trim($value);
        if ('' === $text) {
            throw new BuildShapeError(BuildRefusalCode::EmptyText, $path, 'Ce texte est vide.', 'Écris une valeur, ou retire la clé si elle est facultative.');
        }
        if (mb_strlen($text) > $node->max) {
            throw new BuildShapeError(BuildRefusalCode::TooLong, $path, \sprintf('Ce texte compte %d caractères ; %d au plus sont permis.', mb_strlen($text), $node->max), 'Raccourcis-le.');
        }

        return $text;
    }

    private static function code(FormatNode $node, mixed $value, string $path): string
    {
        if (!\is_string($value) || 1 !== preg_match(self::CODE, $value) || \strlen($value) > $node->max) {
            $message = \is_string($value) && 1 === preg_match(self::CODE, $value)
                ? \sprintf('%s a %d caractères : ce code en prend %d au plus.', self::shown($value), \strlen($value), $node->max)
                : \sprintf('%s n’est pas un code.', self::shown($value));
            throw new BuildShapeError(BuildRefusalCode::CodeFormat, $path, $message, \sprintf('Un code s’écrit entre guillemets, en lettres sans accent, chiffres, « - », « _ » ou « . », %d caractères au plus (« C0003 », « MP001 », « S001 »).', $node->max));
        }

        return $value;
    }

    private static function amount(FormatNode $node, mixed $value, string $path): Money
    {
        if (\is_int($value) || \is_float($value)) {
            throw new BuildShapeError(BuildRefusalCode::AmountNotText, $path, \sprintf('Le montant %s est un nombre JSON : un flottant est déjà une erreur d’arrondi.', self::shown($value)), 'Écris le montant en texte, euros, point décimal, deux décimales : "1234.50".');
        }
        $signed = FormatNodeKind::SignedAmount === $node->kind;
        if (!\is_string($value) || 1 !== preg_match($signed ? self::SIGNED_AMOUNT : self::AMOUNT, $value)) {
            throw new BuildShapeError(BuildRefusalCode::AmountFormat, $path, \sprintf('%s n’est pas un montant%s.', self::shown($value), $signed ? '' : ' positif'), $signed ? 'Écris "1234.50" ou "-177.90" : euros, point décimal, deux décimales, sans espace ni symbole.' : 'Écris "1234.50" : euros, point décimal, deux décimales, sans signe, sans espace ni symbole.');
        }

        return Money::euros($value);
    }

    private static function decimal(FormatNode $node, mixed $value, string $path): BigDecimal
    {
        $rate = FormatNodeKind::Rate === $node->kind;
        if (\is_int($value) || \is_float($value)) {
            throw new BuildShapeError(BuildRefusalCode::NumberNotText, $path, \sprintf('%s est un nombre JSON.', self::shown($value)), $rate ? 'Écris le taux en pourcentage, en texte : "20", "5.5".' : 'Écris la quantité en texte, point décimal, trois décimales au plus : "12.5".');
        }
        if (!\is_string($value) || 1 !== preg_match($rate ? self::RATE : self::QUANTITY, $value)) {
            throw new BuildShapeError(BuildRefusalCode::NumberFormat, $path, \sprintf('%s n’est pas %s.', self::shown($value), $rate ? 'un taux' : 'une quantité'), $rate ? 'Écris le taux en pourcentage, en texte, point décimal : "20", "5.5", "0".' : 'Écris la quantité en texte, positive, point décimal, trois décimales au plus : "12", "1.25".');
        }

        return BigDecimal::of($value);
    }

    private static function date(mixed $value, string $path): \DateTimeImmutable
    {
        $date = \is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new BuildShapeError(BuildRefusalCode::DateFormat, $path, \sprintf('%s n’est pas une date.', self::shown($value)), 'Écris une date ISO qui existe, en texte : "2026-03-31".');
        }

        return $date;
    }

    private static function month(mixed $value, string $path): \DateTimeImmutable
    {
        $date = \is_string($value) && 1 === preg_match('/^\d{4}-\d{2}$/', $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value.'-01') : false;
        if (false === $date || $date->format('Y-m') !== $value) {
            throw new BuildShapeError(BuildRefusalCode::MonthFormat, $path, \sprintf('%s n’est pas un mois.', self::shown($value)), 'Écris un mois en texte : "2026-03".');
        }

        return $date;
    }

    private static function integer(FormatNode $node, mixed $value, string $path): int
    {
        if (!\is_int($value)) {
            throw self::type($path, $value, 'un nombre entier sans guillemets');
        }
        if ($value < $node->min || $value > $node->max) {
            throw new BuildShapeError(BuildRefusalCode::IntegerRange, $path, \sprintf('%d est hors des bornes : de %d à %d.', $value, $node->min, $node->max), \sprintf('Écris un entier de %d à %d.', $node->min, $node->max));
        }

        return $value;
    }

    private static function choice(FormatNode $node, mixed $value, string $path): string
    {
        if (!\is_string($value) || !\in_array($value, $node->choices, true)) {
            throw self::choiceError($path, $value, $node->choices);
        }

        return $value;
    }

    private static function account(FormatNode $node, mixed $value, string $path): string
    {
        $fault = \is_string($value) ? AccountNumber::fault($value) : 'Un numéro de compte s’écrit en texte, entre guillemets.';
        if (null !== $fault || !\is_string($value)) {
            throw new BuildShapeError(BuildRefusalCode::AccountFormat, $path, \sprintf('%s n’est pas un numéro de compte. %s', self::shown($value), $fault), 'Écris le numéro du compte en texte, six chiffres au moins, sa classe d’abord : "512100". reference_get donne le plan.');
        }
        $root = ComputedByPeyra::rootOf($value, $node->refused);
        if (null !== $root) {
            throw new BuildShapeError(BuildRefusalCode::ComputedAccount, $path, \sprintf('Peyra calcule le solde du compte %s (racine %s) à partir des fiches du dossier.', $value, $root), 'Retire cette ligne : immobilisations, amortissements, stocks, factures ouvertes, emprunts, résultat N-1 et dettes sociales se déduisent de leurs fiches ; porte la différence au compte d’équilibrage.');
        }

        return $value;
    }

    /** @param list<string> $choices */
    private static function choiceError(string $path, mixed $value, array $choices): BuildShapeError
    {
        return new BuildShapeError(BuildRefusalCode::Choice, $path, \sprintf('%s n’est pas une valeur permise.', self::shown($value)), 'Valeurs permises : '.implode(', ', $choices).'.');
    }

    private static function type(string $path, mixed $value, string $expected): BuildShapeError
    {
        return new BuildShapeError(BuildRefusalCode::Type, $path, \sprintf('%s n’est pas %s.', self::shown($value), $expected), \sprintf('Écris ici %s.', $expected));
    }

    /** @param list<string> $known */
    private static function closest(string $key, array $known): ?string
    {
        $best = null;
        $distance = \PHP_INT_MAX;
        foreach ($known as $candidate) {
            $d = levenshtein($key, $candidate);
            if ($d < $distance) {
                [$best, $distance] = [$candidate, $d];
            }
        }

        return $best;
    }

    private static function shown(mixed $value): string
    {
        $json = json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $text = false === $json ? '?' : $json;

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57).'…' : $text;
    }
}
