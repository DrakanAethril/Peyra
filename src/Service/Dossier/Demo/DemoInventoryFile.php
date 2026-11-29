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
        $data = Yaml::parseFile($path);
        if (!\is_array($data) || !\is_string($data['exercise'] ?? null) || !\is_array($data['works'] ?? null)) {
            throw new \InvalidArgumentException($path.' : « exercise » et « works » sont attendus.');
        }
        $works = [];
        foreach ($data['works'] as $kind => $lines) {
            if (null === InventoryWorkKind::tryFrom((string) $kind) || !\is_array($lines)) {
                throw new \InvalidArgumentException(\sprintf('%s : « %s » n’est pas un cycle de l’inventaire.', $path, (string) $kind));
            }
            foreach ($lines as $index => $line) {
                if (!\is_array($line)) {
                    throw new \InvalidArgumentException(\sprintf('%s : works.%s[%s] : une ligne est attendue.', $path, (string) $kind, (string) $index));
                }
                $values = [];
                foreach ($line as $key => $value) {
                    if (!\is_string($value) && !\is_int($value)) {
                        throw new \InvalidArgumentException(\sprintf('%s : works.%s[%s].%s : un texte est attendu.', $path, (string) $kind, (string) $index, (string) $key));
                    }
                    $values['third_party' === $key ? 'thirdParty' : (string) $key] = (string) $value;
                }
                $works[(string) $kind][] = $values;
            }
        }

        return new self($data['exercise'], $works);
    }
}
