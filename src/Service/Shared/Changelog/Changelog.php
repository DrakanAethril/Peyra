<?php

declare(strict_types=1);

namespace App\Service\Shared\Changelog;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads config/changelog.yaml. The file is written by hand at each delivery, so nothing here is
 * fatal: a release with no version or a date that does not parse, a line that is not a mapping or
 * has an unknown type, is dropped on its own and the page still renders - a changelog must never
 * be what takes the site down.
 */
final class Changelog
{
    /** @var list<Release>|null */
    private ?array $releases = null;

    private readonly string $path;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
        ?string $path = null,
    ) {
        $this->path = $path ?? $projectDir.'/config/changelog.yaml';
    }

    /**
     * Newest first.
     *
     * @return list<Release>
     */
    public function releases(): array
    {
        if (null !== $this->releases) {
            return $this->releases;
        }
        if (!is_file($this->path)) {
            return $this->releases = [];
        }
        $parsed = Yaml::parseFile($this->path);

        return $this->releases = self::parse(\is_array($parsed) ? $parsed : []);
    }

    public function current(): ?Release
    {
        return $this->releases()[0] ?? null;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<Release>
     */
    public static function parse(array $data): array
    {
        $raw = $data['releases'] ?? null;
        if (!\is_array($raw)) {
            return [];
        }
        $releases = [];
        foreach ($raw as $item) {
            $release = self::release($item);
            if (null !== $release) {
                $releases[] = $release;
            }
        }
        // Two deliveries in one day are ordinary: the version breaks the tie on the date.
        usort($releases, static fn (Release $a, Release $b): int => $b->date <=> $a->date
            ?: version_compare($b->version, $a->version));

        return $releases;
    }

    private static function release(mixed $raw): ?Release
    {
        if (!\is_array($raw)) {
            return null;
        }
        $version = self::text($raw['version'] ?? null);
        $date = self::date($raw['date'] ?? null);
        if ('' === $version || null === $date) {
            return null;
        }
        $entries = [];
        $rawEntries = $raw['entries'] ?? [];
        foreach (\is_array($rawEntries) ? $rawEntries : [] as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $type = ReleaseEntryType::tryFrom(self::text($item['type'] ?? null));
            $title = self::text($item['title'] ?? null);
            if (null === $type || '' === $title) {
                continue;
            }
            $entries[] = new ReleaseEntry($type, $title, self::text($item['detail'] ?? null));
        }

        return new Release($version, $date, self::text($raw['summary'] ?? null), $entries);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) || \is_int($value) || \is_float($value) ? trim((string) $value) : '';
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (\is_int($value)) {
            return (new \DateTimeImmutable('@'.$value))->setTimezone(new \DateTimeZone('UTC'));
        }
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value))) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return false === $date ? null : $date;
    }
}
