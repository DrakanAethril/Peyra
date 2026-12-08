<?php

declare(strict_types=1);

namespace App\Service\Mission\Release;

/**
 * A mission whose template is gone, as the release task of step 10.P found it: what it is, what would go with
 * it, and why it is kept when it is.
 */
final readonly class OrphanMission
{
    public function __construct(
        public int $id,
        public string $title,
        public string $author,
        /** « supprimé », or what the dossier it names has become. */
        public string $template,
        /** The teacher's copy its answer key is played in, deleted with it. */
        public ?int $copy,
        public bool $recorded,
        /** Null: deleted; otherwise why it stays (MissionEraser::refusal()). */
        public ?string $keptBecause,
    ) {
    }

    public function answerKeyLabel(): string
    {
        return match (true) {
            null !== $this->copy => \sprintf('dossier n° %d, %s', $this->copy, $this->recorded ? 'enregistré' : 'non enregistré'),
            $this->recorded => 'enregistré, sans dossier',
            default => 'aucun',
        };
    }

    public function fateLabel(): string
    {
        return null === $this->keptBecause ? 'supprimée' : 'gardée : '.$this->keptBecause;
    }

    /** One line of the task's report. */
    public function line(): string
    {
        return \sprintf('Mission n° %d « %s » (%s), modèle %s, corrigé %s : %s', $this->id, $this->title, $this->author, $this->template, $this->answerKeyLabel(), $this->fateLabel());
    }
}
