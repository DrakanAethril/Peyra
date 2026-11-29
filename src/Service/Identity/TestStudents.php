<?php

declare(strict_types=1);

namespace App\Service\Identity;

use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\AdministrationAction;
use App\Enum\Identity\EntryBasis;
use App\Repository\Identity\EnrolmentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The fictitious students of a test class: accounts Peyra creates itself, placed in the class at
 * once, so that a teacher tries a dossier, a distribution or a mission on students who are nobody.
 *
 * The directory knows nothing of them: their stable id is `peyra-test:<random>`, an attribute no
 * directory gives, so no sign-in ever reaches them, not even with a real login that happens to
 * read the same. They have no password; « Se connecter en tant que » is the only way in
 * (ImpersonationRule). UserProvider lets them in without asking the entry rule, which would refuse
 * a student without groups.
 */
final readonly class TestStudents
{
    public const int MAX_AT_ONCE = 30;

    public const int MAX_PER_CLASS = 60;

    public function __construct(
        private EnrolmentRepository $enrolments,
        private Enrolments $placements,
        private AdministrationJournal $journal,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<User>|string the students created, or the reason none was */
    public function create(SchoolClass $class, ?int $count, User $actor, \DateTimeImmutable $at): array|string
    {
        if (!$class->isTest()) {
            return 'Seule une classe de test reçoit des étudiants fictifs.';
        }
        if ($this->placements->isHistory($class)) {
            return 'La classe appartient à une année passée.';
        }
        if (null === $count || $count < 1 || $count > self::MAX_AT_ONCE) {
            return \sprintf('Indiquez un nombre d’étudiants entre 1 et %d.', self::MAX_AT_ONCE);
        }
        $already = $this->enrolments->countByClass($class);
        if ($already + $count > self::MAX_PER_CLASS) {
            return \sprintf('Une classe de test compte %d étudiants au plus ; celle-ci en a déjà %d.', self::MAX_PER_CLASS, $already);
        }

        $students = [];
        for ($n = $already + 1; $n <= $already + $count; ++$n) {
            $name = \sprintf('Étudiant test %02d', $n);
            $student = new User(
                'peyra-test:'.bin2hex(random_bytes(12)),
                \sprintf('test-%d-%02d', (int) $class->getId(), $n),
                $name,
                AccountKind::Student,
                EntryBasis::TestAccount,
                [],
                $at,
                $name,
            );
            $this->entityManager->persist($student);
            $students[] = $student;
        }
        $this->journal->record($at, $actor, AdministrationAction::TestStudentsCreated, $class->getLabel(), $class->getLabel(), \sprintf('%d %s', $count, $count > 1 ? 'étudiants' : 'étudiant'));
        $this->entityManager->flush();
        $this->placements->place($students, $class, $actor, $at);

        return $students;
    }
}
