<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Connector\ConnectorAccess;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Exam\ExamKind;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Security\SignIn;
use App\Service\Connector\ConnectorSetting;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\DossierContext;
use App\Service\Exam\ExamSettings;
use App\Service\Mission\Correction\DossierCorrections;
use App\Service\Mission\Play\StudentMissions;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The « Fini quand » of step 10.16 (lot 10), through the connector alone but the screen's review: `mini` published by
 * prof.durand is handed out in groups to his class; the mill's mission is written on it by `mission_create` - two pièces,
 * an error slipped -, its answer key played in the background, then replaced once by `mission_update` (what the first
 * play generated taken back), reviewed on Mission › Corrigé, and given - its pièces carried into the group's dossier,
 * made before they existed. Lucas plays it and `class_progress` shows it; the answer key's own dossier, corrected against
 * the answer key, shows no gap. A mission whose answer key is not reviewed, a template under construction and an exam's
 * distribution are refused with their sentence.
 */
final class McpMissionCreateTest extends WebTestCase
{
    use BuildsSchool;
    use CallsTheConnector;
    use SignsIn;

    private const string AT = '2026-12-09 10:00';

    public function testAMissionIsWrittenPlayedReviewedAndGivenThroughTheConnector(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        [$classId, $templateId, $draftId, $students] = $this->teacherWithMini();
        $this->bearer = $this->tokenOf('prof.durand');
        $container = $this->client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        // A template under construction: neither distributed nor given a mission this way.
        $refused = $this->call('distribution_create', ['templateId' => $draftId, 'classId' => $classId, 'dryRun' => true]);
        self::assertTrue($refused->bool('isError'));
        self::assertStringContainsString('Seul un modèle publié se distribue : ce modèle est encore en construction', $this->text($refused));
        $refused = $this->call('mission_create', ['templateId' => $draftId, 'document' => $this->mars(), 'dryRun' => true]);
        self::assertTrue($refused->bool('isError'));
        self::assertStringContainsString('Ce modèle est encore en construction', $this->text($refused));

        // `mini` handed out to one group of two, before the mission exists.
        $distributionId = $this->tool('distribution_create', ['templateId' => $templateId, 'classId' => $classId, 'mode' => 'groups', 'groups' => [['members' => [['studentId' => $students[0]], ['studentId' => $students[1]]]]], 'requestId' => 'groupes-mini-1'])->int('distributionId');
        foreach ($container->get(DistributionCopyRepository::class)->findPendingIds() as $id) {
            self::assertTrue($container->get(DistributionRunner::class)->make($id, new \DateTimeImmutable()));
        }

        // The mission checked, refused at its first fault, then written; its answer key played once the answer left.
        $wrong = $this->mars();
        $wrong['pieces'][0]['date'] = '2026-02-10';
        $refused = $this->call('mission_create', ['templateId' => $templateId, 'document' => $wrong, 'dryRun' => true]);
        self::assertTrue($refused->bool('isError'));
        self::assertSame('mission.pieces[0].date', $refused->string('structuredContent.refused.path'));
        self::assertSame('mission.piece_date', $refused->string('structuredContent.refused.code'));
        $dry = $this->tool('mission_create', ['templateId' => $templateId, 'document' => $this->mars(), 'dryRun' => true]);
        self::assertSame(['key' => 'mars', 'pieces' => 2, 'slippedErrors' => 1, 'written' => 'rien'], ['key' => $dry->string('mission.key'), 'pieces' => $dry->int('mission.pieces'), 'slippedErrors' => $dry->int('mission.slippedErrors'), 'written' => $dry->string('written')]);
        $made = $this->tool('mission_create', ['templateId' => $templateId, 'document' => $this->mars()]);
        $missionId = $made->int('missionId');
        self::assertSame('playing', $made->string('state'));
        self::assertSame('to_review', $this->tool('mission_get', ['missionId' => $missionId])->string('answerKey.state'));
        self::assertTrue($this->toolFails('mission_create', ['templateId' => $templateId, 'document' => $this->mars(), 'dryRun' => true]), 'Une clé nomme une mission du modèle.');

        // A `vat` dated in a month with nothing to liquidate (the recette 10.17 dated March's return in April): `failed`
        // with what to do, never « une erreur de Peyra ».
        $vat = ['key' => 'tva', 'title' => 'La TVA de mars', 'statement' => 'Préparez la CA3 et passez sa liquidation.', 'date' => '2026-03-05', 'due_days' => 7, 'level' => 'warnings', 'behaviour' => 'propose', 'modules' => ['accounting', 'tax'], 'activities' => ['A3.2'], 'tasks' => [['key' => 'liquidation', 'title' => 'Liquider la TVA', 'instruction' => 'Passez la liquidation.', 'check' => 'drafts']], 'answer' => [['gesture' => 'vat']]];
        $vatId = $this->tool('mission_create', ['templateId' => $templateId, 'document' => $vat])->int('missionId');
        $failed = $this->tool('mission_get', ['missionId' => $vatId]);
        self::assertSame('failed', $failed->string('answerKey.state'));
        self::assertStringContainsString('datez la mission du dernier jour de ce mois', $failed->string('answerKey.errors.0'));

        // A `vat` over a month whose entries are still in the brouillard (`mini` leaves them from 20/02): refused, the
        // return would leave them out (step 10.Q) - the answer plays `validate` first.
        $drafts = ['key' => 'tva-fev', 'title' => 'La TVA de février', 'date' => '2026-02-28'] + $vat;
        $failed = $this->tool('mission_get', ['missionId' => $this->tool('mission_create', ['templateId' => $templateId, 'document' => $drafts])->int('missionId')]);
        self::assertSame('failed', $failed->string('answerKey.state'));
        self::assertStringContainsString('brouillard', $failed->string('answerKey.errors.0'));
        self::assertStringContainsString('joue le geste `validate` avant `vat`', $failed->string('answerKey.errors.0'));

        // `accounts` read as the invoice's lines (recette 10.17: the VAT line put on a charge account): refused, said.
        $lines = $this->mars();
        $lines['key'] = 'mars2';
        $lines['answer'][0]['pieces'][2]['accounts'] = ['601100', '601100'];
        $failed = $this->tool('mission_get', ['missionId' => $this->tool('mission_create', ['templateId' => $templateId, 'document' => $lines])->int('missionId')]);
        self::assertSame('failed', $failed->string('answerKey.state'));
        self::assertStringContainsString('la ligne 2 de l’écriture proposée est sur 445660, « 601100 » n’y va pas', $failed->string('answerKey.errors.0'));

        // Replaced before any gift: the pièces of the first play taken back, the answer key played again.
        $changed = $this->mars();
        $changed['title'] = 'Les factures de la minoterie, début mars';
        // A rate misread on the second invoice (recette 10.17): the answer key corrects the fields, as the student does.
        $changed['pieces'][1]['errors'] = [['target' => 'vat.0.rate', 'place' => 'reading', 'wrong' => '10']];
        self::assertSame('playing', $this->tool('mission_update', ['missionId' => $missionId, 'document' => $changed])->string('state'));
        $mission = $this->tool('mission_get', ['missionId' => $missionId]);
        self::assertSame('to_review', $mission->string('answerKey.state'));
        self::assertSame('Les factures de la minoterie, début mars', $mission->string('mission.title'));
        self::assertSame(3, $this->millPieces($templateId), 'Deux pièces, dont une arrivée deux fois - celles du premier jeu retirées.');

        // Not given before its review: the sentence and the link to the Corrigé tab.
        $refused = $this->call('mission_assign', ['missionId' => $missionId, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15', 'dryRun' => true]);
        self::assertTrue($refused->bool('isError'));
        self::assertStringContainsString('relisez-le (onglet Corrigé, « J’ai relu le corrigé ») avant de la donner', $this->text($refused));
        self::assertStringEndsWith('/teacher/library/missions/'.$missionId.'/answer-key', $refused->string('structuredContent.link'));

        // Reviewed on the screen, then given.
        $this->submitLogin($this->client, 'prof.durand');
        $crawler = $this->client->request('GET', '/teacher/library/missions/'.$missionId.'/answer-key');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Corrigé enregistré par Claude, à relire');
        $form = $crawler->filter('form[action$="/answer-key/review"]');
        $this->client->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseStatusCodeSame(303);
        $this->signOut($this->client);
        self::assertSame('reviewed', $this->tool('mission_get', ['missionId' => $missionId])->string('answerKey.state'));
        self::assertSame([], $this->tool('mission_assign', ['missionId' => $missionId, 'distributionId' => $distributionId, 'dryRun' => true])->toArray()['faults'] ?? null);
        $assignmentId = $this->tool('mission_assign', ['missionId' => $missionId, 'distributionId' => $distributionId])->int('assignmentId');

        // The group's dossier, made before the mission, receives its pièces; Lucas plays it, class_progress shows it.
        $copy = $container->get(DistributionCopyRepository::class)->findByDistribution($container->get(DistributionRepository::class)->find($distributionId) ?? throw new \LogicException('Distributed.'))[0];
        $dossier = $copy->getDossier() ?? throw new \LogicException('Copied.');
        self::assertSame(3, $this->millPieces((int) $dossier->getId()));
        $mission = $entityManager->find(Mission::class, $missionId) ?? throw new \LogicException('Written.');
        $declared = array_values(array_filter($mission->getTasks(), static fn (array $task): bool => MissionTaskCheck::Declared->value === $task['check']))[0]['key'];
        $container->get(StudentMissions::class)->declare($dossier, $declared, true, $this->user('lucas.bernard'));
        $progress = $this->tool('class_progress', ['distributionId' => $distributionId]);
        self::assertSame($assignmentId, $progress->int('mission.assignmentId'));
        self::assertSame(1, $progress->int('rows.0.tasks.done'));

        // The answer key's own dossier, corrected against the answer key: no gap.
        $assignment = $entityManager->find(MissionAssignment::class, $assignmentId) ?? throw new \LogicException('Given.');
        $answerCopy = $container->get(MissionAnswerKeyRepository::class)->findOneByMission($mission)?->getDossier() ?? throw new \LogicException('Its copy.');
        $comparison = $container->get(DossierCorrections::class)->compare($assignment, $answerCopy);
        self::assertNotNull($comparison);
        self::assertSame([], $comparison->entries->gaps);
        self::assertSame(2, $comparison->entries->conformingCount());
        self::assertSame([], $comparison->pieces->gaps);
        self::assertSame($comparison->pieces->toFind(), $comparison->pieces->spotted(), 'Les erreurs glissées, la lecture comprise, sont repérées par le corrigé.');
        self::assertTrue($comparison->isClean());

        // Given now: no longer replaced through the connector; an exam's distribution is not the connector's.
        $refused = $this->call('mission_update', ['missionId' => $missionId, 'document' => $changed, 'dryRun' => true]);
        self::assertStringContainsString('Cette mission a déjà été donnée', $this->text($refused));
        $assignment = $entityManager->find(MissionAssignment::class, $assignmentId) ?? throw new \LogicException('Given.');
        $settings = new ExamSettings(ExamKind::Mock, 'Épreuve blanche', 120, new \DateTimeImmutable('+4 days'), AssistanceLevel::None, AccountingBehaviour::LetEnter, '', []);
        $entityManager->persist(new ExamSession($assignment->getDistribution()->getSchoolClass(), $assignment->getMission()->getAuthor(), $assignment->getMission(), $settings, $assignment->getDistribution(), $assignment, 'exam-mini', new \DateTimeImmutable()));
        $entityManager->flush();
        $refused = $this->call('mission_assign', ['missionId' => $missionId, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15', 'dryRun' => true]);
        self::assertTrue($refused->bool('isError'));
        self::assertStringContainsString('Distribution introuvable', $this->text($refused));
    }

    /** The mill's mission of `mini`: two invoices, the first arriving twice with an error slipped into its proposal. */
    private function mars(): array
    {
        $document = json_decode($this->json('missions'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $missions = $document['missions'] ?? null;
        self::assertIsArray($missions);
        $mission = $missions[0] ?? null;
        self::assertIsArray($mission);

        return $mission;
    }

    /** The mill's pièces of March in a dossier. */
    private function millPieces(int $dossierId): int
    {
        $container = $this->client->getContainer();
        $dossier = $container->get(EntityManagerInterface::class)->find(Dossier::class, $dossierId) ?? throw new \LogicException('A dossier.');

        return $container->get(DossierContext::class)->within($dossier, static fn (): int => \count(array_filter(
            $container->get(DocumentRepository::class)->findAllInDossier($dossier),
            static fn (Document $piece): bool => str_starts_with((string) $piece->getNumber(), 'MV-26-003'),
        )));
    }

    /**
     * BTS CG 1 of the current year with Lucas and Manon, prof.durand's; `mini` built and published in his name (its
     * missions left out), and another construction of his under way.
     *
     * @return array{int, int, int, list<int>} the class, the template, the draft, the students
     */
    private function teacherWithMini(): array
    {
        $client = $this->client;
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin') ?? throw new \LogicException('Signed in.');
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $students = [];
        foreach (['lucas.bernard', 'manon.chevalier'] as $login) {
            $this->submitLogin($client, $login);
            $students[] = (int) $this->account($client, $login)?->getId();
            $this->signOut($client);
        }
        $this->submitLogin($client, 'prof.durand');
        $this->signOut($client);
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist(new TeacherClass($this->user('prof.durand'), $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $entityManager->flush();

        $builds = $container->get(DossierBuilds::class);
        $now = new \DateTimeImmutable(self::AT);
        $build = $builds->create($this->user('prof.durand'), $this->json('societe'), null, $now);
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $added = $builds->add($this->user('prof.durand'), $this->build($build), $this->json($chunk), null, $now);
            self::assertInstanceOf(DossierBuildChunk::class, $added, $added instanceof BuildRefusal ? $added->path.' : '.$added->message : '');
            $this->advance($build);
            self::assertSame(DossierBuildChunkState::Installed, $entityManager->find(DossierBuildChunk::class, $added->getId())?->getState());
        }
        $builds->finish($this->user('prof.durand'), $this->build($build), null, $now);
        $this->advance($build);
        self::assertTrue($container->get(DossierBuildChecking::class)->run((int) $build->getId(), $now));
        self::assertSame(DossierBuildState::ToReview, $this->build($build)->getState());
        $builds->publish($this->user('prof.durand'), $this->build($build), true, true, null, $now);
        $draft = $builds->create($this->user('prof.durand'), $this->json('societe'), null, $now);
        self::assertInstanceOf(DossierBuild::class, $draft);
        $this->advance($draft);

        $setter = $container->get(SignIn::class)->withoutPassword('prof.martin', null);
        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $setter, $now);
        $entityManager->flush();

        return [(int) $cg1->getId(), (int) $this->build($build)->getTemplate()->getId(), (int) $this->build($draft)->getTemplate()->getId(), $students];
    }

    private function build(DossierBuild $build): DossierBuild
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class)->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');
    }
}
