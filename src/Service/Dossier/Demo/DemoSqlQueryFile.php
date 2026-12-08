<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/sql_queries.yaml` (step 5.6): the demonstration's saved queries, a title and a text
 * each; DemoInstaller runs them on the dossier's base and saves them with their result.
 */
final readonly class DemoSqlQueryFile
{
    /** @param list<array{title: string, sql: string}> $queries */
    private function __construct(public array $queries)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $rows = \is_array($data) && \is_array($data['queries'] ?? null) ? $data['queries'] : throw new \InvalidArgumentException($origin.' : « queries » est attendu.');
        $queries = [];
        foreach ($rows as $index => $row) {
            if (!\is_array($row) || !\is_string($row['title'] ?? null) || !\is_string($row['sql'] ?? null) || '' === trim($row['sql'])) {
                throw new \InvalidArgumentException($origin.' : queries['.$index.'] : title et sql sont attendus.');
            }
            $queries[] = ['title' => $row['title'], 'sql' => $row['sql']];
        }

        return new self($queries);
    }
}
