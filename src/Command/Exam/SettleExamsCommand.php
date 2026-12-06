<?php

declare(strict_types=1);

namespace App\Command\Exam;

use App\Command\Shared\SharedLockableTrait;
use App\Repository\Exam\ExamCandidateRepository;
use App\Service\Exam\ExamSettlements;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes down the exam candidates' ends that nobody's request wrote yet (lot 6, step 6.1b): the
 * « temps écoulé » line of the journal, the mission handed in, the dossier's trail (ExamSettlements).
 * Scheduled every minute (App\Scheduler\PeyraSchedule); the dossiers are frozen at the deadline
 * whether it runs or not - it only writes what is already true. It deletes nothing.
 */
#[AsCommand(name: 'app:exam:settle', description: 'Écrit la fin des candidats dont le temps d’épreuve est écoulé')]
final class SettleExamsCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(
        private readonly ExamCandidateRepository $candidates,
        private readonly ExamSettlements $settlements,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->lock()) {
            $io->note('Une autre exécution est en cours.');

            return Command::SUCCESS;
        }
        $written = 0;
        foreach ($this->candidates->sessionsToSettle() as $session) {
            $written += $this->settlements->settle($session, $this->clock->now(), 'app:exam:settle');
        }
        $io->writeln(\sprintf('%d fin(s) de candidat écrite(s).', $written));

        return Command::SUCCESS;
    }
}
