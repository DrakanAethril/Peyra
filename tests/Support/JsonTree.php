<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A decoded JSON answer read by dotted paths (« rows.0.account »), each read narrowed to a type: a test asserts on
 * strings, integers and lists, never on `mixed` (PHPStan's checkExplicitMixed, which the suite keeps on). A path that
 * does not lead to the type asked fails the test with the path, rather than a PHP notice.
 */
final readonly class JsonTree
{
    /** @param array<array-key, mixed> $data */
    public function __construct(private array $data)
    {
    }

    public static function decode(string $json): self
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);

        return new self($decoded);
    }

    public function has(string $path): bool
    {
        return $this->find($path, $found);
    }

    public function string(string $path): string
    {
        $value = $this->read($path);
        Assert::assertIsString($value, $path.' est un texte');

        return $value;
    }

    public function int(string $path): int
    {
        $value = $this->read($path);
        Assert::assertIsInt($value, $path.' est un entier');

        return $value;
    }

    public function bool(string $path): bool
    {
        $value = $this->read($path);
        Assert::assertIsBool($value, $path.' est un booléen');

        return $value;
    }

    public function isNull(string $path): bool
    {
        return null === $this->read($path);
    }

    public function tree(string $path): self
    {
        $value = $this->read($path);
        Assert::assertIsArray($value, $path.' est un objet ou une liste');

        return new self($value);
    }

    /** @return list<self> the entries of the list at that path, each an object */
    public function list(string $path): array
    {
        $tree = '' === $path ? $this : $this->tree($path);
        $rows = [];
        foreach ($tree->data as $row) {
            Assert::assertIsArray($row, $path.' ne contient que des objets');
            $rows[] = new self($row);
        }

        return $rows;
    }

    /** @return list<string> one text of each entry of the list at that path */
    public function column(string $path, string $key): array
    {
        return array_map(static fn (self $row): string => $row->string($key), $this->list($path));
    }

    /** @return list<string> the texts of a list of texts */
    public function strings(string $path): array
    {
        $tree = $this->tree($path);
        $texts = [];
        foreach ($tree->data as $text) {
            Assert::assertIsString($text, $path.' ne contient que des textes');
            $texts[] = $text;
        }

        return $texts;
    }

    public function count(string $path = ''): int
    {
        return \count('' === $path ? $this->data : $this->tree($path)->data);
    }

    /** @return array<array-key, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    private function read(string $path): mixed
    {
        Assert::assertTrue($this->find($path, $found), 'Le chemin « '.$path.' » n’existe pas');

        return $found;
    }

    /** @param-out mixed $found */
    private function find(string $path, mixed &$found = null): bool
    {
        $node = $this->data;
        foreach (explode('.', $path) as $step) {
            if (!\is_array($node) || !\array_key_exists($step, $node)) {
                $found = null;

                return false;
            }
            $node = $node[$step];
        }
        $found = $node;

        return true;
    }
}
