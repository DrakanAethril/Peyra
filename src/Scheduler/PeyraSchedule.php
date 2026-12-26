<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Every recurring task of Peyra, in one place, consumed by the `worker` service
 * (`messenger:consume scheduler_default`). Nothing scheduled ever deletes a dossier, an account or
 * an enrolment; the two purges are the Claude connector's, expired OAuth secrets only, and the storage's, files whose
 * dossier does not exist.
 */
#[AsSchedule('default')]
final class PeyraSchedule implements ScheduleProviderInterface
{
    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return (new Schedule())
            // A task whose time fell while the worker restarted runs when it comes back, once.
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            // Restore points and returns a request left half done (step 1.8b): usually nothing.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:restore-points:advance')))
            // The dossiers of a distribution a request left waiting (step 1.8c): usually nothing.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:distribution:advance')))
            // The passes of a FEC import a request left (step 1.10b): usually nothing.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:fec-import:advance')))
            // The Sage deposits a request left waiting (lot 8, step 8.3): usually nothing.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:sage-deposits:advance')))
            // The chunks of a construction « Avec Claude » a request left installing (lot 10, step 10.6): usually nothing.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:dossier-build:advance')))
            // The exam candidates' ends nobody's request wrote yet (lot 6, step 6.1b): the dossiers are frozen anyway.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:exam:settle')))
            // The archives « Emporter le dossier » waiting (lot 6, step 6.4a): starts their preparation beside, never waits for it.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:take-away:advance')))
            // The dossiers waiting for their mission (step 12.4): starts their preparation beside, never waits for it.
            ->add(RecurringMessage::every('1 minute', new RunCommandMessage('app:mission:advance')))
            // The Claude connector's codes and tokens expired for 30 days, and the clients nobody
            // consented to (lot 10, step 10.11): no dossier, no account, no enrolment.
            ->add(RecurringMessage::every('1 day', new RunCommandMessage('app:connector:purge'), from: new \DateTimeImmutable('04:17', new \DateTimeZone('Europe/Paris'))))
            // The files left under the number of a dossier that does not exist, for more than 30 days (step 15.2).
            ->add(RecurringMessage::every('1 day', new RunCommandMessage('app:storage:sweep'), from: new \DateTimeImmutable('04:47', new \DateTimeZone('Europe/Paris'))));
    }
}
