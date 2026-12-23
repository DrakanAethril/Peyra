<?php

declare(strict_types=1);

namespace App\Service\Dossier\Source;

/**
 * Where an installer reads a dossier (conception § 17.5.8, step 10.1): « give me the part `third_parties` ». A part is
 * named after the file of `fixtures/demo/` that holds it (`company`, `entries`, `payroll_missions`…) and handed over
 * parsed, as the reader of that part takes it (`Demo*File::fromArray()`). DirectorySource reads a folder of YAML files;
 * the parts of a construction will be read the same way.
 */
interface DossierSource
{
    /** The part's content, parsed. */
    public function part(string $name): mixed;

    /** The company's short name (« demo », « trois-rivieres »): what a template it delivers is known by (Dossier::$deliveredAs). */
    public function slug(): string;

    /** The part as a fault names it (a file's path). */
    public function origin(string $name): string;

    /** The bytes of another file of the source (`sage/avril.txt`), null when it has none of that name. */
    public function file(string $path): ?string;
}
