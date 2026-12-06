<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\MissionSheet;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * An exam prepared in BTS CG 1 by prof.durand on a mission of his, its copies made (lot 6): Inès Morel
 * and Lucas Bernard its candidates, Inès at + 33 % and holding an own level of her own. Started, then
 * handed in by Inès, at the test's asking.
 */
trait PreparesExam
{
    use BuildsLedger;
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    private const string EXAM_STATEMENT = 'Contrôlez les cinq factures d’achat d’avril, puis enregistrez-les.';

    /**
     * @param list<string> $productions the values of the productions the exam expects
     * @param string       $kind        `mock` or `exam`
     * @param bool         $ledger      the mission's template is a ledger dossier (BuildsLedger: a plan, journals, third parties)
     *
     * @return array{KernelBrowser, ExamSession, ExamCandidate} the candidate is Inès's
     */
    private function prepareExam(string $level = 'none', string $behaviour = 'let_enter', array $productions = [], string $kind = 'mock', bool $ledger = false): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $students = [];
        foreach (['ines.morel', 'lucas.bernard'] as $login) {
            $this->examAs($client, $login);
            $students[] = $this->account($client, $login) ?? throw new \LogicException('Signed in.');
        }
        $this->examAs($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $students = array_map(static fn (User $student): User => $entityManager->find(User::class, $student->getId()) ?? throw new \LogicException('Signed in.'), $students);
        $students[0]->setExtraTimePercent(33);
        $entityManager->flush();
        $template = $ledger ? $this->ledgerDossier() : $this->savedDossier(DossierKind::Template, null);
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Contrôle des achats', $durand, new \DateTimeImmutable('2026-11-28'));
        $sheet->describe($mission, 'Contrôle des achats', self::EXAM_STATEMENT, ['accounting'], $durand);
        $class = $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.');
        $now = new \DateTimeImmutable();
        $choices = new ExamChoices((int) $mission->getId(), $kind, '', '120', $now->modify('+3 days')->format('Y-m-d'), '14:00', null, [], $level, $behaviour, 'calculatrice', $productions);
        $session = $container->get(ExamSessions::class)->prepare(ExamPlan::of($class, $students, $mission, $durand, $choices, $now), $durand, $now, bin2hex(random_bytes(16)));
        foreach ($container->get(DistributionCopyRepository::class)->findPendingIds($session->getDistribution()) as $id) {
            $container->get(DistributionRunner::class)->make($id, $now);
        }
        $entityManager->clear();

        return [$client, ...$this->reloadExam($client, (int) $session->getId())];
    }

    /**
     * The session and Inès's candidacy read again, the entity manager cleared.
     *
     * @return array{ExamSession, ExamCandidate}
     */
    private function reloadExam(KernelBrowser $client, int $sessionId): array
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $container->get(ExamLocks::class)->reset();
        $session = $entityManager->find(ExamSession::class, $sessionId) ?? throw new \LogicException('Prepared.');
        foreach ($container->get(ExamCandidateRepository::class)->findBySession($session) as $candidate) {
            if ('ines.morel' === $candidate->getStudent()->getLogin()) {
                return [$session, $candidate];
            }
        }
        throw new \LogicException('Inès sits it.');
    }

    /**
     * Gives the start to Inès alone (`$only` given) or to every candidate, through the exam's door.
     *
     * @return array{ExamSession, ExamCandidate}
     */
    private function startExam(KernelBrowser $client, ExamSession $session, ?ExamCandidate $only): array
    {
        [$session, $ines] = $this->reloadExam($client, (int) $session->getId());
        $client->getContainer()->get(ExamSessions::class)->start($session, null === $only ? null : $ines, $session->getAuthor(), new \DateTimeImmutable());

        return $this->reloadExam($client, (int) $session->getId());
    }

    /** @return array{ExamSession, ExamCandidate} Inès's work handed in: her dossier is frozen */
    private function submitExam(KernelBrowser $client, ExamSession $session, ExamCandidate $candidate): array
    {
        [, $candidate] = $this->reloadExam($client, (int) $session->getId());
        $client->getContainer()->get(ExamCandidates::class)->submit($candidate, $candidate->getStudent(), new \DateTimeImmutable());

        return $this->reloadExam($client, (int) $session->getId());
    }

    private function examAs(KernelBrowser $client, string $login): void
    {
        $this->signOut($client);
        $this->submitLogin($client, $login);
    }
}
