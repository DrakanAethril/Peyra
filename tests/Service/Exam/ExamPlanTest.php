<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionTool;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamPlan;
use App\Tests\Support\DossierFixtures;
use App\Tests\Support\IdentityFixtures;
use PHPUnit\Framework\TestCase;

/**
 * What « Nouvelle épreuve » prepares (lot 6, step 6.1a): every student ticked on the first display, their
 * extra time proposed from their aménagements, the subject one of the teacher's missions played in Peyra.
 */
final class ExamPlanTest extends TestCase
{
    private const string NOW = '2026-12-06 10:00';

    private User $teacher;
    private Mission $mission;

    protected function setUp(): void
    {
        $this->teacher = IdentityFixtures::teacher(1, 'Prof Martin');
        $template = new Dossier(DossierKind::Template, DossierFixtures::company(), new \DateTimeImmutable('2026-03-31'), null, null, new \DateTimeImmutable('2026-01-01'), null);
        $template->describeInLibrary('Vasseur, à-nouveaux 2026', '', null, []);
        $this->mission = new Mission($template, $this->teacher, 'Requêtes SQL sur le dossier', [], AssistanceLevel::Warnings, AccountingBehaviour::Propose, new \DateTimeImmutable('2026-12-01'));
    }

    public function testEveryStudentIsTickedWithTheExtraTimeOfTheirAccommodations(): void
    {
        [$ines, $lucas, $manon] = $this->students();
        $ines->setExtraTimePercent(33);
        $plan = $this->plan([$ines, $lucas, $manon], $this->choices(null, []));

        self::assertTrue($plan->isValid(), implode(' ', $plan->faults));
        self::assertCount(3, $plan->ticked());
        self::assertSame([33, 0, 0], array_map(static fn ($line): ?int => $line->extraTime, $plan->lines));
        self::assertSame('Requêtes SQL sur le dossier', $plan->settings?->title, 'L’intitulé vide prend celui de la mission.');
        self::assertSame('3 candidats, dont 1 à temps majoré ; 3 copies neuves du modèle « Vasseur, à-nouveaux 2026 » seront faites maintenant.', $plan->sentence());
    }

    public function testTheTeacherUntickedAndChangedExtraTime(): void
    {
        [$ines, $lucas, $manon] = $this->students();
        $ines->setExtraTimePercent(33);
        $plan = $this->plan([$ines, $lucas, $manon], $this->choices([1, 2], [1 => '', 2 => '50']));

        self::assertTrue($plan->isValid());
        self::assertSame([1, 2], array_map(static fn ($line): ?int => $line->student->getId(), $plan->ticked()));
        self::assertSame([0, 50], array_map(static fn ($line): ?int => $line->extraTime, $plan->ticked()), 'Vide : aucun, même si l’aménagement en propose.');

        $plan = $this->plan([$ines, $lucas, $manon], $this->choices([2], [2 => '150']));
        self::assertSame('Le temps majoré est un pourcentage entier de 0 à 100 (33 pour un tiers-temps).', $plan->fault('extra'));
        self::assertNull($this->plan([$ines, $lucas, $manon], $this->choices([2], [3 => 'abc']))->fault('extra'), 'Un étudiant non coché ne compte pas.');
        $plan = $this->plan([$ines, $lucas, $manon], $this->choices([], []));
        self::assertSame('Cochez au moins un candidat.', $plan->fault('students'));
        self::assertSame('1 candidat ; 1 copie neuve du modèle « Vasseur, à-nouveaux 2026 » sera faite maintenant.', $this->plan([$lucas], $this->choices(null, []))->sentence());
    }

    public function testTheSubjectIsAMissionOfTheTeacherPlayedInPeyraOnATemplate(): void
    {
        $students = $this->students();
        self::assertSame('Choisissez la mission qui sert de sujet.', ExamPlan::of($this->schoolClass(), $students, null, $this->teacher, $this->choices(null, []), new \DateTimeImmutable(self::NOW))->fault('mission'));
        self::assertSame('Le sujet est une de vos missions, ou une mission de la bibliothèque commune.', ExamPlan::of($this->schoolClass(), $students, $this->mission, IdentityFixtures::teacher(9, 'Prof Durand'), $this->choices(null, []), new \DateTimeImmutable(self::NOW))->fault('mission'));

        $this->mission->playOn(MissionTool::Sage);
        self::assertSame(ExamPlan::ON_SAGE, $this->plan($students, $this->choices(null, []))->fault('mission'));

        $this->mission->playOn(MissionTool::Peyra);
        new \ReflectionProperty($this->mission, 'template')->setValue($this->mission, null);
        self::assertSame('Cette mission n’a plus de dossier modèle : elle ne peut pas servir de sujet.', $this->plan($students, $this->choices(null, []))->fault('mission'));
    }

    public function testAClassWithoutStudentsHasNoCandidate(): void
    {
        $plan = $this->plan([], $this->choices(null, []));

        self::assertFalse($plan->isValid());
        self::assertSame('Cette classe n’a aucun étudiant : une épreuve demande au moins un candidat.', $plan->fault('students'));
    }

    /** @return list<User> */
    private function students(): array
    {
        return [IdentityFixtures::student(1, 'Inès Morel'), IdentityFixtures::student(2, 'Lucas Bernard'), IdentityFixtures::student(3, 'Manon Chevalier')];
    }

    /**
     * @param list<int>|null     $picked
     * @param array<int, string> $extra
     */
    private function choices(?array $picked, array $extra): ExamChoices
    {
        return new ExamChoices(1, 'mock', '', '120', '2026-12-10', '14:00', $picked, $extra, 'none', 'let_enter', 'calculatrice', ['journals']);
    }

    /** @param list<User> $students */
    private function plan(array $students, ExamChoices $choices): ExamPlan
    {
        return ExamPlan::of($this->schoolClass(), $students, $this->mission, $this->teacher, $choices, new \DateTimeImmutable(self::NOW));
    }

    private function schoolClass(): SchoolClass
    {
        return IdentityFixtures::schoolClass(1, IdentityFixtures::year(1, 2026, true), 'BTS CG 2', ClassLevel::Second);
    }
}
