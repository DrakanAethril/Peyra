<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Mission\MissionAssignment;
use App\Service\Shared\LivePublisher;

/**
 * What the follow-up of a mission hears (step 2.10; design-ux.md § 6.5): one private topic per
 * giving of a mission, subscribed by its follow-up page alone (its distribution's author), and an
 * `activity` announcement - never a name, never a figure - after a student's gesture in one of its
 * dossiers or a piece sent; the page then asks for its own reading. A comfort: the page also asks
 * again every minute.
 */
final readonly class MissionFollowLive
{
    public const string ACTIVITY = 'activity';

    public function __construct(private LivePublisher $publisher)
    {
    }

    public static function topic(int $assignmentId): string
    {
        return 'peyra/mission-follow/'.$assignmentId;
    }

    public function announce(MissionAssignment $assignment): void
    {
        $id = $assignment->getId() ?? throw new \LogicException('A saved giving is announced.');
        $this->publisher->publish(self::topic($id), ['event' => self::ACTIVITY]);
    }
}
