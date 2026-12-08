<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

/**
 * One node of the declared shape of `peyra-dossier/1` (conception § 17.3): what a key holds, as BuildFormat writes it.
 * The shape is the format's single declaration of its keys - FormatReader reads a document against it, and the
 * catalogue's key lines are held to it by a test, both ways. An object's optional key is written with a trailing « ? »
 * (`'street2?'`); a named node is documented once, under its own name, in the catalogue part it belongs to.
 */
final readonly class FormatNode
{
    /**
     * @param array<string, FormatNode> $fields   an object's keys, or the keys every nature of a union carries
     * @param list<string>              $required an object's required keys
     * @param array<string, string>     $computed an object's keys that carry what Peyra computes, with what to say
     * @param array<string, FormatNode> $variants a union's natures, by the value of its discriminator
     * @param list<string>              $choices
     * @param list<string>              $refused  an account's roots Peyra derives (a line there is refused)
     */
    private function __construct(
        public FormatNodeKind $kind,
        public array $fields = [],
        public array $required = [],
        public array $computed = [],
        public ?FormatNode $item = null,
        public int $maxItems = 0,
        public string $keyLabel = '',
        public string $keyPattern = '',
        public string $discriminator = '',
        public string $commonName = '',
        public array $variants = [],
        public int $max = 0,
        public int $min = 0,
        public array $choices = [],
        public array $refused = [],
        public ?string $name = null,
        public ?CatalogPart $part = null,
    ) {
    }

    /**
     * @param array<string, FormatNode> $fields   keys, an optional one ending with « ? »
     * @param array<string, string>     $computed keys refused because Peyra computes them, with the sentence
     */
    public static function object(array $fields, array $computed = []): self
    {
        $keys = [];
        $required = [];
        foreach ($fields as $key => $node) {
            $name = rtrim($key, '?');
            $keys[$name] = $node;
            if (!str_ends_with($key, '?')) {
                $required[] = $name;
            }
        }

        return new self(FormatNodeKind::Object, fields: $keys, required: $required, computed: $computed);
    }

    public static function list(self $item, int $maxItems): self
    {
        return new self(FormatNodeKind::List, item: $item, maxItems: $maxItems);
    }

    /** A table keyed by a code (`elements` by registration number): `$label` is how the catalogue writes the key. */
    public static function map(string $label, string $pattern, self $item, int $maxItems): self
    {
        return new self(FormatNodeKind::Map, item: $item, maxItems: $maxItems, keyLabel: $label, keyPattern: $pattern);
    }

    /**
     * Objects told apart by one key (`kind`, `gesture`): each nature its own keys, plus the keys all carry.
     *
     * @param array<string, FormatNode> $variants objects, by the discriminator's value
     * @param array<string, FormatNode> $common   keys every nature carries, an optional one ending with « ? »
     */
    public static function union(string $discriminator, string $commonName, array $variants, array $common = []): self
    {
        $shared = self::object($common);

        return new self(FormatNodeKind::Union, fields: $shared->fields, required: $shared->required, discriminator: $discriminator, commonName: $commonName, variants: $variants);
    }

    public static function text(int $max = 200): self
    {
        return new self(FormatNodeKind::Text, max: $max);
    }

    /** A code the document gives (`C0003`, `MP001`, `S001`): letters, digits, « - », « _ » and « . ». */
    public static function code(int $max = 20): self
    {
        return new self(FormatNodeKind::Code, max: $max);
    }

    /** Euros as text, two decimals, never negative (`"1234.50"`). */
    public static function amount(): self
    {
        return new self(FormatNodeKind::Amount);
    }

    /** Euros as text, two decimals, a « - » allowed (`"-177.90"`). */
    public static function signedAmount(): self
    {
        return new self(FormatNodeKind::SignedAmount);
    }

    /** A quantity as text, three decimals at most (`"12.5"`). */
    public static function quantity(): self
    {
        return new self(FormatNodeKind::Quantity);
    }

    /** A rate in percent as text (`"20"`, `"5.5"`). */
    public static function rate(): self
    {
        return new self(FormatNodeKind::Rate);
    }

    public static function date(): self
    {
        return new self(FormatNodeKind::Date);
    }

    public static function month(): self
    {
        return new self(FormatNodeKind::Month);
    }

    public static function integer(int $min, int $max): self
    {
        return new self(FormatNodeKind::Integer, max: $max, min: $min);
    }

    public static function boolean(): self
    {
        return new self(FormatNodeKind::Boolean);
    }

    /** @param list<string>|class-string<\BackedEnum> $choices the values, or a string-backed enum's */
    public static function choice(array|string $choices): self
    {
        if (\is_string($choices)) {
            $choices = array_map(static fn (\BackedEnum $case): string => (string) $case->value, $choices::cases());
        }

        return new self(FormatNodeKind::Choice, choices: $choices);
    }

    /** @param list<string> $refused roots of accounts Peyra derives: a value there is refused */
    public static function account(array $refused = []): self
    {
        return new self(FormatNodeKind::Account, refused: $refused);
    }

    /** The same node, documented once under `$name` in the catalogue's part `$part`. */
    public function named(string $name, CatalogPart $part): self
    {
        return new self($this->kind, $this->fields, $this->required, $this->computed, $this->item, $this->maxItems, $this->keyLabel, $this->keyPattern, $this->discriminator, $this->commonName, $this->variants, $this->max, $this->min, $this->choices, $this->refused, $name, $part);
    }
}
