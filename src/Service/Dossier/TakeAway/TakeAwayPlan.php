<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

/**
 * What an archive will hold, gathered while the dossier is read (TakeAwayReader) then kept as `plan.json` in the
 * asking's directory: each file with its place in the archive - already written on the disk, or a page still to print
 * -, the states that have nothing to say in this dossier, the files that could not be made, and what `manifeste.json`
 * tells beside the list of files.
 *
 * @phpstan-type PlannedFile array{path: string, label: string, kind: string, page: string|null}
 * @phpstan-type Contents array{exercices: list<array<string, string|bool|null>>, pieces: list<array<string, string|int|null>>, requetes: list<array<string, string>>}
 */
final class TakeAwayPlan
{
    private const string FILE = 'plan.json';

    /** @var list<PlannedFile> */
    public array $files = [];

    /** @var list<string> sentences */
    public array $absent = [];

    /** @var list<string> sentences */
    public array $missing = [];

    /** @var Contents */
    public array $contents = ['exercices' => [], 'pieces' => [], 'requetes' => []];

    public function __construct(
        public readonly string $directory,
        public readonly string $company,
        public readonly string $person,
        public readonly \DateTimeImmutable $readAt,
        public readonly \DateTimeImmutable $dossierDate,
    ) {
    }

    /** A place of the archive nobody has yet: « pieces/fa-12.pdf », then « pieces/fa-12-2.pdf ». */
    public function place(string $folder, string $name, string $extension): string
    {
        $taken = array_column($this->files, 'path');
        $path = $folder.$name.'.'.$extension;
        for ($i = 2; \in_array($path, $taken, true); ++$i) {
            $path = $folder.$name.'-'.$i.'.'.$extension;
        }

        return $path;
    }

    /** A file whose bytes are known. */
    public function add(string $path, string $label, string $kind, string $bytes): void
    {
        self::write($this->reserve($path, $label, $kind), $bytes);
    }

    /** A file the caller writes at the path answered. */
    public function reserve(string $path, string $label, string $kind, ?string $page = null): string
    {
        $this->files[] = ['path' => $path, 'label' => $label, 'kind' => $kind, 'page' => $page];

        return $this->onDisk($path);
    }

    /** Where a file waits for the archive: named by a hash, so that no name of the archive reaches the disk. */
    public function onDisk(string $path): string
    {
        return $this->directory.'/files/'.hash('xxh128', $path);
    }

    /**
     * Writes a file from a stream. A full disk takes less than it is given without a word: what was written is compared.
     *
     * @param resource $source
     */
    public function copy(string $path, $source): void
    {
        $target = fopen($this->onDisk($path), 'w') ?: throw new \RuntimeException('The disk of the archive takes no more.');
        while (!feof($source)) {
            $bytes = fread($source, 262144);
            if (false === $bytes) {
                throw new \RuntimeException('The file could not be read to its end.');
            }
            if ('' !== $bytes && @fwrite($target, $bytes) !== \strlen($bytes)) {
                throw new \RuntimeException('The disk of the archive takes no more.');
            }
        }
        if (!fclose($target)) {
            throw new \RuntimeException('The disk of the archive takes no more.');
        }
    }

    /** Keeps a page to print and answers its name. */
    public function keepPage(string $html): string
    {
        $page = hash('sha256', $html);
        if (!is_file($this->pagePath($page))) {
            self::write($this->pagePath($page), $html);
        }

        return $page;
    }

    public function pagePath(string $page): string
    {
        return $this->directory.'/pages/'.$page.'.html';
    }

    /** Written last, under another name first: a plan that is there is whole. */
    public function save(): void
    {
        $json = json_encode([
            'company' => $this->company, 'person' => $this->person, 'readAt' => $this->readAt->format(\DATE_ATOM), 'dossierDate' => $this->dossierDate->format('Y-m-d'),
            'files' => $this->files, 'absent' => $this->absent, 'missing' => $this->missing, 'contents' => $this->contents,
        ], \JSON_THROW_ON_ERROR);
        self::write($this->directory.'/plan.tmp', $json);
        rename($this->directory.'/plan.tmp', $this->directory.'/'.self::FILE);
    }

    /** The plan a stopped work left in the directory, null when its reading was not over. */
    public static function load(string $directory): ?self
    {
        $path = $directory.'/'.self::FILE;
        if (!is_file($path)) {
            return null;
        }
        /** @var array{company: string, person: string, readAt: string, dossierDate: string, files: list<PlannedFile>, absent: list<string>, missing: list<string>, contents: Contents} $data */
        $data = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        $plan = new self($directory, $data['company'], $data['person'], new \DateTimeImmutable($data['readAt']), new \DateTimeImmutable($data['dossierDate']));
        $plan->files = $data['files'];
        $plan->absent = $data['absent'];
        $plan->missing = $data['missing'];
        $plan->contents = $data['contents'];

        return $plan;
    }

    private static function write(string $path, string $bytes): void
    {
        if (\strlen($bytes) !== file_put_contents($path, $bytes)) {
            throw new \RuntimeException('The disk of the archive takes no more.');
        }
    }
}
