<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/corporate_tax.yaml` (step 3.7a): what the demonstration states of its corporate tax -
 * the exercise, the tax of reference of the instalments and the deficits carried, in whole euros, the
 * SMEs' condition on the capital -, read whole; CorporateTaxReturns checks them again.
 */
final readonly class DemoCorporateTaxFile
{
    private function __construct(
        public string $exercise,
        public int $referenceTax,
        public int $carriedForward,
        public bool $smeCapital,
    ) {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data) || !\is_string($data['exercise'] ?? null) || !\is_int($data['reference_tax'] ?? null) || !\is_int($data['carried_forward'] ?? null) || !\is_bool($data['sme_capital'] ?? null)) {
            throw new \InvalidArgumentException($origin.' : « exercise » (texte), « reference_tax » et « carried_forward » (euros entiers), « sme_capital » (oui ou non) sont attendus.');
        }

        return new self($data['exercise'], $data['reference_tax'], $data['carried_forward'], $data['sme_capital']);
    }
}
