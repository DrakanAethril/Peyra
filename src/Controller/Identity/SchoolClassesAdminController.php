<?php

declare(strict_types=1);

namespace App\Controller\Identity;

use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Repository\Identity\SchoolClassRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Identity\TeacherClassRepository;
use App\Repository\Identity\UserRepository;
use App\Service\Identity\AccountProvisioner;
use App\Service\Identity\ClassBoard;
use App\Service\Identity\Directory;
use App\Service\Identity\DirectoryUnavailable;
use App\Service\Identity\EntryPolicy;
use App\Service\Identity\SchoolClasses;
use App\Service\Identity\TestStudents;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Paramètres › Administration › Classes (design-ux.md § 2.6, « classes et classe suivante »): the
 * classes of a year, « Nouvelle classe », and a class's sheet - name, level, next class, teachers,
 * « Supprimer » for a class that never had a student. Administrators only.
 */
#[Route('/teacher/admin/classes')]
final class SchoolClassesAdminController extends AbstractController
{
    /** The value of a directory person in the autocomplete, before they have an account. */
    private const string DIRECTORY_PREFIX = 'login:';

    private const int DIRECTORY_LIMIT = 10;

    #[Route('', name: 'app_admin_classes', methods: ['GET'])]
    public function index(Request $request, SchoolYearRepository $years, ClassBoard $board): Response
    {
        return $this->page($request, $years, $board);
    }

    #[Route('', name: 'app_admin_classes_create', methods: ['POST'])]
    public function create(Request $request, SchoolYearRepository $years, ClassBoard $board, SchoolClasses $classes, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-classes-create');
        $yearId = PostValue::nullableInt($request, 'year');
        $year = null === $yearId ? null : $years->find($yearId);
        if (null === $year) {
            throw new NotFoundHttpException('Unknown year.');
        }
        $name = PostValue::trimmed($request, 'name');
        $level = ClassLevel::tryFrom((int) PostValue::nullableInt($request, 'level'));
        $test = '1' === PostValue::trimmed($request, 'test');
        $result = $classes->create($year, $name, $level, $me, $clock->now(), $test);
        if (\is_string($result)) {
            return $this->page($request, $years, $board, $year, $name, $level, $result, Response::HTTP_UNPROCESSABLE_ENTITY, $test);
        }
        $this->addFlash('status', \sprintf('Classe %s créée.', $result->getLabel()));

        return $this->redirectToRoute('app_admin_classes', ['year' => $year->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_admin_class', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function edit(#[MapEntity] SchoolClass $class, SchoolClassRepository $classRepository, TeacherClassRepository $teachers, SchoolClasses $classes): Response
    {
        return $this->sheet($class, $classRepository, $teachers, $classes);
    }

    #[Route('/{id}', name: 'app_admin_class_save', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function save(#[MapEntity] SchoolClass $class, Request $request, SchoolClassRepository $classRepository, TeacherClassRepository $teachers, SchoolClasses $classes, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-class-'.$class->getId());
        $name = PostValue::trimmed($request, 'name');
        $level = ClassLevel::tryFrom((int) PostValue::nullableInt($request, 'level'));
        $nextId = PostValue::nullableInt($request, 'next');
        $next = null === $nextId ? null : $classRepository->find($nextId);
        $test = '1' === PostValue::trimmed($request, 'test');
        $form = ['name' => $name, 'level' => $level, 'next' => $next, 'test' => $test];
        $nextRefusal = $classes->nextClassRefusal($class, $next, $test);
        if (null !== $nextRefusal) {
            return $this->sheet($class, $classRepository, $teachers, $classes, $form, nextError: $nextRefusal, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $refusal = $classes->update($class, $name, $level, $next, $me, $clock->now(), $test);
        if (null !== $refusal) {
            return $this->sheet($class, $classRepository, $teachers, $classes, $form, $refusal, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('status', \sprintf('Classe %s enregistrée.', $class->getLabel()));

        return $this->redirectToRoute('app_admin_class', ['id' => $class->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/delete', name: 'app_admin_class_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(#[MapEntity] SchoolClass $class, Request $request, SchoolClassRepository $classRepository, TeacherClassRepository $teachers, SchoolClasses $classes, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-class-delete-'.$class->getId());
        $year = $class->getSchoolYear();
        $label = $class->getLabel();
        $refusal = $classes->delete($class, $me, $clock->now());
        if (null !== $refusal) {
            return $this->sheet($class, $classRepository, $teachers, $classes, sheetError: $refusal, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('status', \sprintf('Classe %s supprimée.', $label));

        return $this->redirectToRoute('app_admin_classes', ['year' => $year->getId()], Response::HTTP_SEE_OTHER);
    }

    /**
     * The autocomplete of « Ajouter un enseignant »: teacher accounts whose name or login contains
     * the text, then the teachers of the directory who have never signed in - those the entry rule
     * would let in. A directory that does not answer leaves the accounts only.
     */
    #[Route('/teachers/search', name: 'app_admin_classes_teacher_search', methods: ['GET'])]
    public function searchTeachers(Request $request, UserRepository $users, Directory $directory, EntryPolicy $policy): JsonResponse
    {
        $text = mb_strtolower(QueryValue::trimmed($request, 'q'));
        if (mb_strlen($text) < 2) {
            return $this->json([]);
        }
        $found = array_filter($users->findTeachers(), static fn (User $t): bool => str_contains(mb_strtolower($t->getDisplayName()), $text) || str_contains(mb_strtolower($t->getLogin()), $text));
        $options = array_values(array_map(static fn (User $t): array => ['id' => (string) $t->getId(), 'name' => $t->getDisplayName(), 'login' => $t->getLogin()], $found));

        try {
            $people = $directory->search($text, self::DIRECTORY_LIMIT);
        } catch (DirectoryUnavailable) {
            $people = [];
        }
        foreach ($people as $person) {
            if (null !== $users->findOneByDirectoryId($person->stableId)) {
                continue;
            }
            $decision = $policy->decide($person->login, $person->stableId, $person->groups);
            if ($decision->isAdmitted() && AccountKind::Teacher === $decision->kind) {
                $options[] = ['id' => self::DIRECTORY_PREFIX.$person->login, 'name' => $person->displayName, 'login' => $person->login.' · pas encore connecté'];
            }
        }

        return $this->json($options);
    }

    #[Route('/{id}/teachers', name: 'app_admin_class_teacher_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addTeacher(#[MapEntity] SchoolClass $class, Request $request, UserRepository $users, Directory $directory, EntryPolicy $policy, AccountProvisioner $provisioner, SchoolClassRepository $classRepository, TeacherClassRepository $teachers, SchoolClasses $classes, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-class-teacher-'.$class->getId());
        $choice = PostValue::trimmed($request, 'teacher');
        $refusal = null;
        $teacher = null;
        if (str_starts_with($choice, self::DIRECTORY_PREFIX)) {
            // A teacher of the directory who has never signed in: their account is made now, as
            // their first sign-in would have made it, after the entry rule says yes.
            try {
                $person = $directory->find(substr($choice, \strlen(self::DIRECTORY_PREFIX)));
            } catch (DirectoryUnavailable) {
                $person = null;
                $refusal = 'L’annuaire ne répond pas : réessayez dans un instant.';
            }
            $decision = null === $person ? null : $policy->decide($person->login, $person->stableId, $person->groups);
            if (null !== $person && null !== $decision && $decision->isAdmitted() && AccountKind::Teacher === $decision->kind) {
                $teacher = $provisioner->provisionTeacher($person, $decision, $clock->now());
            }
        } elseif (1 === preg_match('/^[1-9]\d{0,17}$/', $choice)) {
            $teacher = $users->find((int) $choice);
        }
        $refusal ??= null === $teacher ? 'Choisissez un enseignant dans la liste.' : $classes->addTeacher($class, $teacher, $me, $clock->now());
        if (null !== $refusal) {
            return $this->sheet($class, $classRepository, $teachers, $classes, teacherError: $refusal, teacherLabel: PostValue::trimmed($request, 'teacher_label'), status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        \assert(null !== $teacher);
        $this->addFlash('status', \sprintf('%s enseigne en %s.', $teacher->getDisplayName(), $class->getName()));

        return $this->redirectToRoute('app_admin_class', ['id' => $class->getId()], Response::HTTP_SEE_OTHER);
    }

    /** « Étudiants fictifs » of a test class: so many accounts created and placed in it at once. */
    #[Route('/{id}/test-students', name: 'app_admin_class_test_students', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addTestStudents(#[MapEntity] SchoolClass $class, Request $request, SchoolClassRepository $classRepository, TeacherClassRepository $teachers, SchoolClasses $classes, TestStudents $testStudents, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-class-test-students-'.$class->getId());
        $result = $testStudents->create($class, PostValue::nullableInt($request, 'count'), $me, $clock->now());
        if (\is_string($result)) {
            return $this->sheet($class, $classRepository, $teachers, $classes, testError: $result, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $count = \count($result);
        $this->addFlash('status', \sprintf('%d %s en %s.', $count, $count > 1 ? 'étudiants fictifs créés' : 'étudiant fictif créé', $class->getName()));

        return $this->redirectToRoute('app_admin_class', ['id' => $class->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/teachers/{assignment}/remove', name: 'app_admin_class_teacher_remove', requirements: ['id' => '\d+', 'assignment' => '\d+'], methods: ['POST'])]
    public function removeTeacher(#[MapEntity(id: 'id')] SchoolClass $class, #[MapEntity(id: 'assignment')] TeacherClass $assignment, Request $request, SchoolClasses $classes, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-class-teacher-remove-'.$assignment->getId());
        if ($assignment->getSchoolClass() !== $class) {
            throw new NotFoundHttpException('Not a teacher of this class.');
        }
        $name = $assignment->getTeacher()->getDisplayName();
        $classes->removeTeacher($assignment, $me, $clock->now());
        $this->addFlash('status', \sprintf('%s n’enseigne plus en %s.', $name, $class->getName()));

        return $this->redirectToRoute('app_admin_class', ['id' => $class->getId()], Response::HTTP_SEE_OTHER);
    }

    private function page(Request $request, SchoolYearRepository $years, ClassBoard $board, ?SchoolYear $year = null, string $name = '', ?ClassLevel $level = null, ?string $error = null, int $status = Response::HTTP_OK, bool $test = false): Response
    {
        $all = $years->findAllNewestFirst();
        if (null === $year) {
            $wanted = QueryValue::nullableInt($request, 'year');
            foreach ($all as $candidate) {
                if ($candidate->getId() === $wanted) {
                    $year = $candidate;
                }
            }
            $year ??= $years->findCurrent() ?? ($all[0] ?? null);
        }

        return $this->render('admin/classes.html.twig', [
            'years' => $all,
            'year' => $year,
            'class_rows' => null === $year ? [] : $board->rows($year),
            'name' => $name,
            'level' => $level,
            'test' => $test,
            'error' => $error,
        ], new Response(status: $status));
    }

    /** @param array{name: string, level: ?ClassLevel, next: ?SchoolClass, test: bool}|null $form */
    private function sheet(SchoolClass $class, SchoolClassRepository $classRepository, TeacherClassRepository $teachers, SchoolClasses $classes, ?array $form = null, ?string $error = null, ?string $sheetError = null, ?string $teacherError = null, string $teacherLabel = '', ?string $nextError = null, ?string $testError = null, int $status = Response::HTTP_OK): Response
    {
        $later = [];
        foreach ($classRepository->findAll() as $candidate) {
            if (!$candidate->isTest() && $candidate->getSchoolYear()->getStartsOn() > $class->getSchoolYear()->getStartsOn()) {
                $later[] = $candidate;
            }
        }
        usort($later, static fn (SchoolClass $a, SchoolClass $b): int => [$a->getSchoolYear()->getStartsOn(), $a->getLevel()->value, $a->getName()] <=> [$b->getSchoolYear()->getStartsOn(), $b->getLevel()->value, $b->getName()]);

        return $this->render('admin/class.html.twig', [
            'class' => $class,
            'form' => $form ?? ['name' => $class->getName(), 'level' => $class->getLevel(), 'next' => $class->getNextClass(), 'test' => $class->isTest()],
            'test_locked' => null !== $classes->testRefusal($class, !$class->isTest()),
            'later' => $later,
            'teachers' => $teachers->findByClass($class),
            'deletion_refusal' => $classes->deletionRefusal($class),
            'error' => $error,
            'sheet_error' => $sheetError,
            'teacher_error' => $teacherError,
            'next_error' => $nextError,
            'test_error' => $testError,
            'test_max' => TestStudents::MAX_AT_ONCE,
            'teacher_label' => $teacherLabel,
            'levels' => ClassLevel::cases(),
        ], new Response(status: $status));
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Invalid CSRF token.');
        }
    }
}
