<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

/**
 * Which version of its templates each shipped company is delivered in, and so the one list of those a release replaces in
 * production (step 14.3, the user's decision of 2026-12-25). The version is written in the delivery key
 * (DemoInstaller::deliveryKey(), « alveole:first:2 »): a template bearing another key of the same company, or none and a
 * history Peyra's installation opened, is a former one - whatever its title, and wherever a run stopped.
 *
 * To replace one more company's templates, add it here (or raise its number); when TemplateReplacement has already run in
 * production, give that task a new name too. It deletes everything made from the former ones: the user decides, not the step.
 */
final readonly class DeliveredVersions
{
    /** By source (DossierSource::slug()); one that is not here is in its first version, whose key bears no number. */
    private const array VERSIONS = [
        'demo' => 2,
        'alveole' => 2,
        'hautes-fourmes' => 2,
        'panier-des-sucs' => 2,
        'trois-rivieres' => 2,
    ];

    /** @param array<string, int> $versions the test's own, on its trial company */
    public function __construct(private array $versions = self::VERSIONS)
    {
    }

    public function of(string $slug): int
    {
        return $this->versions[$slug] ?? 1;
    }

    /** @return list<string> the sources whose templates replace a former version */
    public function replaced(): array
    {
        return array_keys(array_filter($this->versions, static fn (int $version): bool => $version > 1));
    }
}
