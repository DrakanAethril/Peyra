<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\BuildFault;

/**
 * A refused chunk (conception § 17.4.3), as the connector renders it: the chunk (« operations 2026-02 »), the path of
 * the fault in the document, its stable code, what is wrong and what to do. A refusal writes nothing.
 */
final readonly class BuildRefusal
{
    public const string WRITTEN = 'rien : le morceau est refusé entier, les contrôles suivants ne sont pas faits';

    public function __construct(
        public string $chunk,
        public string $path,
        public BuildRefusalCode $code,
        public string $message,
        public string $fix,
    ) {
    }

    public static function of(BuildFault $fault, string $chunk): self
    {
        return new self($chunk, $fault->path, $fault->refusal, $fault->getMessage(), $fault->fix);
    }

    /**
     * The name of a chunk in a refusal, read as far as the document lets it be read: « societe », « operations 2026-02 »,
     * « paie 2026-01 à 2026-03 », « morceau » when not even its nature can be read.
     */
    public static function label(mixed $document): string
    {
        if (\is_string($document)) {
            try {
                $document = json_decode($document, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return 'morceau';
            }
        }
        $chunk = \is_array($document) ? ($document['chunk'] ?? null) : null;
        if (!\is_string($chunk) || '' === $chunk) {
            return 'morceau';
        }
        $period = $document['period'] ?? null;
        $from = \is_array($period) ? self::month($period['from'] ?? null) : null;
        if (null === $from) {
            return $chunk;
        }
        $to = self::month($period['to'] ?? null);

        return null === $to || $to === $from ? $chunk.' '.$from : $chunk.' '.$from.' à '.$to;
    }

    /** @return array{refused: array{chunk: string, path: string, code: string, message: string, fix: string}, written: string} */
    public function toArray(): array
    {
        return [
            'refused' => ['chunk' => $this->chunk, 'path' => $this->path, 'code' => $this->code->value, 'message' => $this->message, 'fix' => $this->fix],
            'written' => self::WRITTEN,
        ];
    }

    private static function month(mixed $date): ?string
    {
        return \is_string($date) && 1 === preg_match('/^(\d{4}-\d{2})-\d{2}$/', $date, $match) ? $match[1] : null;
    }
}
