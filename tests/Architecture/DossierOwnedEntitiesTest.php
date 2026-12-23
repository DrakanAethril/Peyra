<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Entity\Accounting\FecImportJob;
use App\Entity\Audit\AuditEvent;
use App\Entity\Connector\ConnectorPassword;
use App\Entity\Connector\ConnectorSettings;
use App\Entity\Connector\OAuthAuthorizationCode;
use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Connector\OAuthToken;
use App\Entity\Document\PieceDispatch;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Dossier\DossierMember;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierRestoration;
use App\Entity\Dossier\DossierShare;
use App\Entity\Dossier\RestorePoint;
use App\Entity\Dossier\TakeAway;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamEvent;
use App\Entity\Exam\ExamExtension;
use App\Entity\Exam\ExamSession;
use App\Entity\Exam\ExamSuspension;
use App\Entity\Identity\AdministrationEvent;
use App\Entity\Identity\AuthorizedTeacher;
use App\Entity\Identity\DirectoryGroupMapping;
use App\Entity\Identity\Enrolment;
use App\Entity\Identity\LoginEvent;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Entity\Mission\MissionAssessment;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionComment;
use App\Entity\Mission\MissionPreparation;
use App\Entity\Mission\MissionProgress;
use App\Entity\Mission\MissionStart;
use App\Entity\Mission\SageDeposit;
use App\Entity\Mission\SageDepositBatch;
use App\Entity\Mission\SageMissionCorrespondence;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Entity\Shared\ReleaseTask;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * « Toute ligne métier porte son dossier » (README of the plan, § 8): every entity is DossierOwned
 * - and then carries a mandatory `dossier_id` the filter reads - or is one of the global entities
 * named here. A new entity fails this test until it takes a side: a business row implements
 * DossierOwned, anything else joins the list with the reason it is not a dossier's content.
 */
final class DossierOwnedEntitiesTest extends KernelTestCase
{
    /** The entities that are not a dossier's content, and why. */
    private const array GLOBAL = [
        // Accounts, years, classes, placement and their journals: the institution's, not a dossier's.
        User::class, SchoolYear::class, SchoolClass::class, Enrolment::class, TeacherClass::class,
        DirectoryGroupMapping::class, AuthorizedTeacher::class, LoginEvent::class, AdministrationEvent::class,
        // Dated regulatory values: common to the institution, read at each dossier's date.
        RegulatoryValue::class,
        // The delivered collective agreements (header, categories, grid), installed by app:regulatory:sync
        // like the regulatory values their clauses are (lot 9, step 9A.2).
        CollectiveAgreement::class,
        // The generic audit trail: a line names its subject (a dossier among others).
        AuditEvent::class,
        // The dossier itself, and who enters it besides its owner: read by DossierVoter before any context.
        Dossier::class, DossierMember::class, DossierShare::class,
        // What a dossier can go back to, and its returns: a point keeps its copy in a dossier of its
        // own; a copy of the dossier never carries them (step 1.8b).
        RestorePoint::class, DossierRestoration::class,
        // A person's archive of a dossier (step 6.4a): theirs, not the dossier's content; no copy carries it.
        TakeAway::class,
        // Where dossiers came from: a template handed out to a class, and each dossier it makes
        // (step 1.8c). Never a dossier's content.
        Distribution::class, DistributionCopy::class,
        // A teacher's mission of the library, played on a template, and the distributions it is given
        // to (step 2.9a): a pedagogical object above the dossiers, never a dossier's content.
        Mission::class, MissionAssignment::class,
        // A mission's answer key (its teacher's copy and what was read from it) and where each dossier
        // stands on its mission (tasks ticked, handed in) (step 2.9b): a return to a restore point
        // never takes them back, a copy never carries them.
        MissionAnswerKey::class, MissionProgress::class, MissionStart::class, MissionAssessment::class,
        // The dossier of a class to bring to where its mission begins (step 12.4): the gift's work, erased with the dossier.
        MissionPreparation::class,
        // A teacher's comment from the follow-up, and a pièce sent to a whole class (step 2.10): above
        // the dossiers like the mission's progress; the pièce each dossier receives is its own Document.
        MissionComment::class, PieceDispatch::class,
        // A FEC being written into a new template (step 1.10b): a teacher's gesture on the library.
        FecImportJob::class,
        // A construction « Avec Claude » and the chunks it received (lot 10, step 10.6): a teacher's gesture on the
        // library like a FEC import; a return to a step point never takes them back, a copy never carries them.
        DossierBuild::class, DossierBuildChunk::class,
        // The Claude connector (lot 10, step 10.11): its OAuth clients, a teacher's connections, codes
        // and tokens, the connector password and the setting - a teacher's account, never a dossier's.
        OAuthClient::class, OAuthGrant::class, OAuthAuthorizationCode::class, OAuthToken::class,
        ConnectorPassword::class, ConnectorSettings::class,
        // A Sage export deposited for a copy, and a correspondence imposed for a mission (lot 8, step
        // 8.3): above the dossiers like the mission's progress; the deposit's own dossier holds its rows.
        SageDeposit::class, SageMissionCorrespondence::class,
        // The files a teacher sent at once to deposit for a class, waiting for their confirmation (step 8.6).
        SageDepositBatch::class,
        // An exam session, its candidates, suspensions, extensions and journal (lot 6, step 6.1a): above
        // the dossiers like the distribution it made; a copy never carries them.
        ExamSession::class, ExamCandidate::class, ExamSuspension::class, ExamExtension::class, ExamEvent::class,
        // A task a release runs once at its first start (step 9A.P): the installation's, not a dossier's.
        ReleaseTask::class,
    ];

    public function testEveryEntityIsDossierOwnedOrNamedGlobal(): void
    {
        $undecided = [];
        $both = [];
        foreach ($this->allMetadata() as $metadata) {
            $owned = $metadata->getReflectionClass()->implementsInterface(DossierOwned::class);
            $global = \in_array($metadata->getName(), self::GLOBAL, true);
            if (!$owned && !$global) {
                $undecided[] = $metadata->getName();
            }
            if ($owned && $global) {
                $both[] = $metadata->getName();
            }
        }

        self::assertSame([], $undecided, 'Entités ni DossierOwned ni nommées globales : une ligne métier implémente DossierOwned.');
        self::assertSame([], $both, 'Entités à la fois DossierOwned et globales.');
    }

    public function testTheGlobalListNamesOnlyEntitiesThatExist(): void
    {
        $names = array_map(static fn (ClassMetadata $metadata): string => $metadata->getName(), $this->allMetadata());

        self::assertSame([], array_values(array_diff(self::GLOBAL, $names)));
    }

    public function testEveryDossierOwnedEntityCarriesAMandatoryDossierId(): void
    {
        $faults = [];
        foreach ($this->allMetadata() as $metadata) {
            if (!$metadata->getReflectionClass()->implementsInterface(DossierOwned::class)) {
                continue;
            }
            if (!$metadata->hasAssociation('dossier') || Dossier::class !== $metadata->getAssociationTargetClass('dossier') || !$metadata->isSingleValuedAssociation('dossier')) {
                $faults[] = $metadata->getName().' : pas d’association `dossier` vers Dossier';
                continue;
            }
            $joinColumn = $metadata->getAssociationMapping('dossier')->joinColumns[0] ?? null;
            if (null === $joinColumn || 'dossier_id' !== $joinColumn->name || true === $joinColumn->nullable) {
                $faults[] = $metadata->getName().' : la colonne doit être `dossier_id`, obligatoire';
            }
        }

        self::assertSame([], $faults);
        self::assertNotEmpty(array_filter($this->allMetadata(), static fn (ClassMetadata $metadata): bool => $metadata->getReflectionClass()->implementsInterface(DossierOwned::class)));
    }

    /** @return list<ClassMetadata<object>> */
    private function allMetadata(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager->getMetadataFactory()->getAllMetadata();
    }
}
