<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Closing\InventoryWorkKind;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/inventory.yaml` (step 3.5): the hypotheses of the demonstration's inventory work, by
 * cycle, each line's values as texts keyed like the form's columns (`third_party` is `thirdParty`).
 * The installer turns the amounts into cents by the cycle's columns, and InventoryWorks checks them.
 */
final readonly class DemoInventoryFile
{
    /** @param array<string, list<array<string, string>>> $works by cycle */
    private function __construct(public string $exercise, public array $works)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data) || !\is_string($data['exercise'] ?? null) || !\is_array($data['works'] ?? null)) {
            throw new \InvalidArgumentException($origin.' : « exercise » et « works » sont attendus.');
        }
        $works = [];
        foreach ($data['works'] as $kind => $lines) {
            if (null === InventoryWorkKind::tryFrom((string) $kind) || !\is_array($lines)) {
                throw new \InvalidArgumentException(\sprintf('%s : « %s » n’est pas un cycle de l’inventaire.', $origin, (string) $kind));
            }
            $works[(string) $kind] = [];
            foreach ($lines as $index => $line) {
                if (!\is_array($line)) {
                    throw new \InvalidArgumentException(\sprintf('%s : works.%s[%s] : une ligne est attendue.', $origin, (string) $kind, (string) $index));
                }
                $values = [];
                foreach ($line as $key => $value) {
                    if (!\is_string($value) && !\is_int($value)) {
                        throw new \InvalidArgumentException(\sprintf('%s : works.%s[%s].%s : un texte est attendu.', $origin, (string) $kind, (string) $index, (string) $key));
                    }
                    $values['third_party' === $key ? 'thirdParty' : (string) $key] = (string) $value;
                }
                $works[(string) $kind][] = $values;
            }
        }

        return new self($data['exercise'], $works);
    }

    /**
     * These hypotheses with some cycles written anew (year.yaml's `inventory`): a cycle given empty is not installed.
     *
     * @param array<string, list<array<string, string>>> $cycles
     */
    public function with(array $cycles): self
    {
        return new self($this->exercise, array_filter([...$this->works, ...$cycles]));
    }
}
