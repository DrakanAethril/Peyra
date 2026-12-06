<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Exam\ExamKind;
use App\Service\Shared\Assistance\StudentAssistanceLevels;
use App\Service\Shared\DateValue;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the teacher chose in « Nouvelle épreuve » (lot 6, step 6.1a), carried from one GET step to the
 * next and posted by the récapitulatif, as typed: the subject (`mission`), kind, title, duration, date and
 * time; the candidates ticked (`pick[]`, null on the first display: everybody) and each one's extra time
 * (`extra[id]`, empty: their aménagements'); the level, the behaviour, the documents allowed and the
 * productions expected (`production[]`).
 */
final readonly class ExamChoices
{
    public const int DEFAULT_DURATION = 120;

    /**
     * @param list<int>|null     $picked
     * @param array<int, string> $extra       by student id
     * @param list<string>       $productions
     */
    public function __construct(
        public ?int $mission,
        public string $kind,
        public string $title,
        public string $duration,
        public string $date,
        public string $time,
        public ?array $picked,
        public array $extra,
        public string $level,
        public string $behaviour,
        public string $documents,
        public array $productions,
    ) {
    }

    /** The first display: a mock exam of two hours, today, at « Aucun filet » and « Laisser saisir ». */
    public static function first(\DateTimeImmutable $today): self
    {
        return new self(null, ExamKind::Mock->value, '', (string) self::DEFAULT_DURATION, $today->format('Y-m-d'), '', null, [], StudentAssistanceLevels::EXAM_DEFAULT->value, AccountingBehaviour::LetEnter->value, '', []);
    }

    public static function fromQuery(Request $request, \DateTimeImmutable $today): self
    {
        if ('' === QueryValue::string($request, 'step')) {
            $first = self::first($today);

            return new self(QueryValue::nullableInt($request, 'mission'), $first->kind, $first->title, $first->duration, $first->date, $first->time, null, [], $first->level, $first->behaviour, $first->documents, []);
        }

        return new self(
            QueryValue::nullableInt($request, 'mission'),
            QueryValue::trimmed($request, 'kind'),
            QueryValue::trimmed($request, 'title'),
            QueryValue::trimmed($request, 'duration'),
            QueryValue::trimmed($request, 'date'),
            QueryValue::trimmed($request, 'time'),
            '' === QueryValue::string($request, 'picked') ? null : QueryValue::intList($request, 'pick'),
            PostValue::queryStringsById($request, 'extra'),
            QueryValue::trimmed($request, 'level'),
            QueryValue::trimmed($request, 'behaviour'),
            QueryValue::trimmed($request, 'documents'),
            array_values(array_filter(QueryValue::all($request, 'production'), is_string(...))),
        );
    }

    public static function fromPost(Request $request): self
    {
        return new self(
            PostValue::nullableInt($request, 'mission'),
            PostValue::trimmed($request, 'kind'),
            PostValue::trimmed($request, 'title'),
            PostValue::trimmed($request, 'duration'),
            PostValue::trimmed($request, 'date'),
            PostValue::trimmed($request, 'time'),
            PostValue::intList($request, 'pick'),
            PostValue::stringsById($request, 'extra'),
            PostValue::trimmed($request, 'level'),
            PostValue::trimmed($request, 'behaviour'),
            PostValue::trimmed($request, 'documents'),
            array_values(PostValue::stringsByKey($request, 'production')),
        );
    }

    /** The scheduled day as typed, if it is one. */
    public function day(): ?\DateTimeImmutable
    {
        return DateValue::parse($this->date);
    }

    /**
     * The parameters that carry these choices to another step (`step` marks the first one was made,
     * `picked` that the candidates were).
     *
     * @return array<string, mixed>
     */
    public function query(): array
    {
        $query = [
            'step' => 1,
            'mission' => $this->mission,
            'kind' => $this->kind,
            'title' => $this->title,
            'duration' => $this->duration,
            'date' => $this->date,
            'time' => $this->time,
            'level' => $this->level,
            'behaviour' => $this->behaviour,
            'documents' => $this->documents,
            'production' => $this->productions,
        ];
        if (null !== $this->picked) {
            $query['picked'] = 1;
            $query['pick'] = $this->picked;
            $query['extra'] = $this->extra;
        }

        return array_filter($query, static fn (mixed $value): bool => null !== $value && '' !== $value && [] !== $value);
    }
}
