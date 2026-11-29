<?php

declare(strict_types=1);

namespace App\Entity\SqlLab;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\SqlLab\SqlResult;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A query saved in the dossier (Système d'information › Requêteur SQL › Mes requêtes, step 5.6):
 * its title, its text and its result as the student's browser printed it when it was saved (« son
 * rendu », SqlResult::toArray()) - the server never runs it. Joined to a task of the mission
 * (`taskKey`, Mission::TASK_KEY), it is what the compared correction reads for that task: one query
 * per task, the last one joined. Written by SqlQueries alone; copied with the dossier.
 *
 * @phpstan-import-type ResultArray from SqlResult
 */
#[ORM\Entity(repositoryClass: SqlQueryRepository::class)]
#[ORM\Table(name: 'sql_query')]
class SqlQuery implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    /** @var array<string, mixed> SqlResult::toArray() */
    #[ORM\Column(type: Types::JSON)]
    private array $result;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $taskKey = null;

    /** The dossier's date it was last saved on. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $savedOn;

    public function __construct(Dossier $dossier, string $title, string $text, SqlResult $result, \DateTimeImmutable $savedOn)
    {
        $this->dossier = $dossier;
        $this->title = $title;
        $this->text = $text;
        $this->result = $result->toArray();
        $this->savedOn = $savedOn;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getResult(): SqlResult
    {
        return SqlResult::fromArray($this->result);
    }

    public function getTaskKey(): ?string
    {
        return $this->taskKey;
    }

    public function getSavedOn(): \DateTimeImmutable
    {
        return $this->savedOn;
    }

    public function rewrite(string $title, string $text, SqlResult $result, \DateTimeImmutable $savedOn): void
    {
        $this->title = $title;
        $this->text = $text;
        $this->result = $result->toArray();
        $this->savedOn = $savedOn;
    }

    public function joinTask(?string $taskKey): void
    {
        $this->taskKey = $taskKey;
    }
}
