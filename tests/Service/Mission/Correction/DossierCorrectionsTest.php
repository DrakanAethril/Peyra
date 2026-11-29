<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Entity\Document\Document;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Document\DocumentType;
use App\Enum\Document\SlipNature;
use App\Enum\Document\SlipPlace;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Repository\Document\DocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Document\Documents;
use App\Service\Document\Preparation\AnswerKey;
use App\Service\Document\Preparation\PieceReading;
use App\Service\Document\Preparation\SlippedError;
use App\Service\Document\VatLine;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Mission\AnswerKey\AnswerKeyReading;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\Correction\DossierCorrections;
use App\Service\Mission\Correction\EntryRows;
use App\Service\Mission\Correction\Gap;
use App\Service\Mission\Correction\MissionStarts;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Shared\Money;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A student's dossier compared with the answer key (step 2.11a): the template holds the opening
 * entry and the pièce FA-2603-0112, whose total TTC the teacher read wrong on purpose; the teacher
 * posts the purchase and the bank fees in the answer key's copy; the student - a copy of the
 * template - posts the purchase on 607000 and forgets the fees. Nothing of the starting state is
 * a gap; the « Rendu » point is what is read once the mission is handed in, not what came after.
 */
final class DossierCorrectionsTest extends KernelTestCase
{
    use BuildsLedger;

    public function testAStudentsDossierAgainstTheAnswerKey(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $teacher = self::user('prof.correction', AccountKind::Teacher);
        $student = self::user('etu.correction', AccountKind::Student);
        $entityManager->persist($teacher);
        $entityManager->persist($student);

        $template = $this->savedDossier(DossierKind::Template, $teacher);
        $this->installPlan($template);
        $this->prepareLedger($template);
        $this->entry($template, 'AN', '2026-01-01', 'AN-2026', ['512000 D 5000', '101300 C 5000'], true);
        $this->slippedPiece($template);
        $context->reset();

        $mission = $container->get(MissionSheet::class)->create($template, 'Mars', $teacher, $at);
        $answerKeys = $container->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $teacher, $at);
        $context->within($copy, function () use ($copy): void {
            $this->entry($copy, 'ACH', '2026-03-12', 'FA-2603-0112', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
            $this->entry($copy, 'BQ', '2026-03-14', 'RLV3-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $answerKeys->record($mission, $teacher, $at);

        // The student's dossier: the template copied, as a distribution makes it.
        [$dossier, $distribution] = $this->studentDossier($template, $teacher, $student, $at);
        $assignment = $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+1 week'), $teacher, $at);
        $context->within($dossier, function () use ($dossier): void {
            $this->entry($dossier, 'ACH', '2026-03-12', 'fa-2603 0112', ['607000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
        });

        $corrections = $container->get(DossierCorrections::class);
        $now = $corrections->compare($assignment, $dossier);
        self::assertNotNull($now);
        self::assertFalse($now->submitted);
        self::assertSame([
            ['account', 0, '601000', '607000'],
            ['missing_entry', 1, null, null],
        ], array_map(static fn (Gap $gap): array => [$gap->type->value, $gap->entry, $gap->expected, $gap->found], $now->entries->gaps));
        self::assertCount(1, $now->submittedEntries, 'the opening entry of the template is not the student’s');
        // The total TTC read wrong stayed: missed.
        self::assertSame([1, 0], [$now->pieces->toFind(), $now->pieces->spotted()]);
        self::assertSame([], $now->pieces->gaps);

        // Handed in, then the fees written after: the « Rendu » point is what is compared.
        $point = $context->within($dossier, static fn () => $container->get(StudentMissions::class)->submit($dossier, $student, $at));
        $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
        $context->within($dossier, function () use ($dossier): void {
            $this->entry($dossier, 'BQ', '2026-03-14', 'RLV3-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $context->reset();
        $handedIn = $corrections->compare($assignment, $dossier);
        self::assertNotNull($handedIn);
        self::assertTrue($handedIn->submitted);
        self::assertSame(['account', 'missing_entry'], array_map(static fn (Gap $gap): string => $gap->type->value, $handedIn->entries->gaps));
        self::assertSame(0, $handedIn->entries->conformingCount());
    }

    /**
     * Two missions in a row on one dossier (step 2.11b, « départ de mission »): the student did the
     * first one - the purchase posted, its pièce processed -, then the second is given; its answer
     * key holds only the bank fees, played from the template. What the first mission left is not
     * « en trop » in the second, and its pièce has nothing left to find there.
     */
    public function testAMissionThatFollowsAnotherComparesFromWhereItWasGiven(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $context = $container->get(DossierContext::class);
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $later = $at->modify('+2 days');
        $teacher = self::user('prof.chaine', AccountKind::Teacher);
        $student = self::user('etu.chaine', AccountKind::Student);
        $entityManager->persist($teacher);
        $entityManager->persist($student);

        $template = $this->savedDossier(DossierKind::Template, $teacher);
        $this->installPlan($template);
        $this->prepareLedger($template);
        $this->entry($template, 'AN', '2026-01-01', 'AN-2026', ['512000 D 5000', '101300 C 5000'], true);
        $this->slippedPiece($template);
        $context->reset();

        $sheet = $container->get(MissionSheet::class);
        $answerKeys = $container->get(AnswerKeys::class);
        $first = $sheet->create($template, 'Mars', $teacher, $at);
        $copy = $answerKeys->play($first, $teacher, $at);
        $context->within($copy, function () use ($copy): void {
            $this->entry($copy, 'ACH', '2026-03-12', 'FA-2603-0112', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
        });
        $answerKeys->record($first, $teacher, $at);
        $second = $sheet->create($template, 'Avril', $teacher, $at);
        $copy = $answerKeys->play($second, $teacher, $at);
        $context->within($copy, function () use ($copy): void {
            $this->entry($copy, 'BQ', '2026-04-14', 'RLV4-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $answerKeys->record($second, $teacher, $at);

        [$dossier, $distribution] = $this->studentDossier($template, $teacher, $student, $at);
        $assignments = $container->get(MissionAssignments::class);
        $assignments->give($first, $distribution, $at->modify('+1 day'), $teacher, $at);
        $context->within($dossier, function () use ($dossier, $container): void {
            $entry = $this->entry($dossier, 'ACH', '2026-03-12', 'FA-2603-0112', ['607000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
            $piece = $container->get(DocumentRepository::class)->findByDossier($dossier)[0];
            $piece->posted($entry);
            $container->get(EntityManagerInterface::class)->flush();
        });
        $followUp = $assignments->give($second, $distribution, $later->modify('+1 week'), $teacher, $later);
        $context->within($dossier, function () use ($dossier): void {
            $this->entry($dossier, 'BQ', '2026-04-14', 'RLV4-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $context->reset();

        $comparison = $container->get(DossierCorrections::class)->compare($followUp, $dossier);
        self::assertNotNull($comparison);
        self::assertSame([], $comparison->entries->gaps, 'the first mission’s purchase is not « en trop » in the second');
        self::assertSame(1, $comparison->entries->conformingCount());
        self::assertCount(1, $comparison->submittedEntries);
        self::assertSame(0, $comparison->pieces->toFind(), 'the pièce processed in the first mission has nothing left to find');
        self::assertTrue($comparison->isClean());

        // The correction reads entries as the answer key's door does: the same rows, the same order.
        self::assertSame($context->within($dossier, static fn (): array => $answerKeys->entryRowsById($dossier)), $container->get(EntryRows::class)->byId($dossier));
        self::assertSame(array_map(AnswerKeyReading::fingerprint(...), array_values($answerKeys->entryRowsById($dossier))), $container->get(MissionStarts::class)->entryFingerprints($dossier));
    }

    /**
     * The template copied into a student's dossier, as a distribution makes it, and that distribution.
     *
     * @return array{0: Dossier, 1: Distribution}
     */
    private function studentDossier(Dossier $template, User $teacher, User $student, \DateTimeImmutable $at): array
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $year = new SchoolYear(new \DateTimeImmutable('2037-09-01'), new \DateTimeImmutable('2038-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 correction '.$student->getLogin(), ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $dossier = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, $at, $teacher);
        $entityManager->persist($dossier);
        $entityManager->flush();
        $container->get(DossierCopier::class)->copy($template, $dossier, CopyKind::Template);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), $at);
        $line = DistributionCopy::forStudent($distribution, $student);
        $line->markReady($dossier, $at);
        $entityManager->persist($distribution);
        $entityManager->persist($line);
        $entityManager->flush();

        return [$dossier, $distribution];
    }

    /** FA-2603-0112, 2 707,00 HT + 541,40 VAT from F0001, its total TTC read 3 284,40 for 3 248,40. */
    private function slippedPiece(Dossier $template): void
    {
        $container = static::getContainer();
        $supplier = $container->get(ThirdPartyRepository::class)->findOneByCode($template, 'F0001') ?? throw new \LogicException('F0001');
        $key = $container->get(DossierFiles::class)->storeContents((int) $template->getId(), Documents::CATEGORY, 'pdf', '%PDF-1.4 FA-2603-0112');
        $document = new Document($template, DocumentType::PurchaseInvoice, $key, 'fa-2603-0112.pdf', 'application/pdf', new \DateTimeImmutable('2026-03-10'), null);
        $read = static fn (int $ttc) => $document->read(DocumentType::PurchaseInvoice, $supplier, 'FA-2603-0112', new \DateTimeImmutable('2026-03-10'), null, null, [new VatLine('20', Money::cents(270_700), Money::cents(54_140))], Money::cents(270_700), Money::cents(54_140), Money::cents($ttc));
        $read(324_840);
        $right = PieceReading::of($document);
        $read(328_440);
        $document->keepAnswerKey((new AnswerKey($right, null, [new SlippedError('totalIncludingTax', SlipNature::Amount, SlipPlace::Reading, '328440')]))->toArray());
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($document);
        $entityManager->flush();
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
