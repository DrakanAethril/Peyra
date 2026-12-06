<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamSession;
use App\Service\Shared\LivePublisher;

/**
 * What an exam's supervision hears (lot 6, step 6.1d; design-ux.md § 6.5): one private topic per
 * session, subscribed by its supervision page alone (its author), and an `exam` announcement - never a
 * name, never a figure - after each gesture of the exam's doors (a start, a hand-in, an end written, an
 * extension, a suspension, a resumption, the closing) and when a candidate is seen for the first time or
 * again after a silence; the page then asks for its own reading. A comfort: the page also asks again
 * every 30 seconds.
 */
final readonly class ExamLive
{
    public const string EXAM = 'exam';

    public function __construct(private LivePublisher $publisher)
    {
    }

    public static function topic(int $sessionId): string
    {
        return 'peyra/exam/'.$sessionId;
    }

    public function announce(ExamSession $session): void
    {
        $id = $session->getId() ?? throw new \LogicException('A saved session is announced.');
        $this->publisher->publish(self::topic($id), ['event' => self::EXAM]);
    }
}
