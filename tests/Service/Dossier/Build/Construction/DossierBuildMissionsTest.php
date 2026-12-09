<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Document\Document;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Mission\Correction\DossierCorrections;
use App\Service\Mission\Correction\PayrollCorrections;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\MissionAssignments;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The chunk `missions` (lot 10, step 10.9, conception § 17.5.4): each mission installed on the template - its pièces
 * generated and prepared, the mission given to nobody, its answer key replayed in a copy through the gestures' doors and
 * recorded, the markers of its texts resolved on what is installed. The answer key's own dossier, corrected against its
 * answer key, shows no gap; a query SQLite refuses is refused at reception; a mission that fails takes its chunk back to
 * its step point, the missions it had created deleted.
 */
final class DossierBuildMissionsTest extends KernelTestCase
{
    private const string AT = '2026-12-09 10:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;
    private ?SchoolClass $schoolClass = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:missionnaire', 'missionnaire', 'Missionnaire', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    /**
     * The mission of the corpus `mini`: two invoices of the mill, the first arriving twice with its expense on 607000
     * in the proposal; its answer key posts both on 601100 and sets the doublon aside. The statement cites the TTC.
     */
    public function testTheMiniMissionIsInstalledAndItsAnswerKeyShowsNoGap(): void
    {
        $build = $this->mini();
        $chunk = $this->add($build, $this->json('missions'));
        $missions = $chunk->getMissions();
        self::assertSame(['mars'], array_keys($missions));
        $mission = $this->entityManager->find(Mission::class, $missions['mars']) ?? throw new \LogicException('The mission.');
        $template = $this->template($build);

        // The pièces, in the template: arriving on their days, the doublon the day after; the error in the first.
        $this->within($template, function () use ($template): void {
            $pieces = self::getContainer()->get(DocumentRepository::class)->findAllInDossier($template);
            $mine = array_values(array_filter($pieces, static fn (Document $piece): bool => str_starts_with((string) $piece->getNumber(), 'MV-26-003')));
            usort($mine, static fn (Document $a, Document $b): int => [$a->getReceivedOn(), $a->getId()] <=> [$b->getReceivedOn(), $b->getId()]);
            self::assertSame([['MV-26-0031', '2026-03-02', false], ['MV-26-0031', '2026-03-03', true], ['MV-26-0034', '2026-03-05', false]], array_map(static fn (Document $piece): array => [$piece->getNumber(), $piece->getReceivedOn()->format('Y-m-d'), null !== $piece->getDuplicateOf()], $mine));
            $key = self::getContainer()->get(PiecePreparation::class)->answerKey($mine[0]);
            self::assertSame('601100', $key->proposal?->lines[0]->account, 'L’écriture juste porte la charge sur le compte du corrigé.');
            self::assertSame('607000', PieceProposal::fromArray($mine[0]->getProposal() ?? [])->lines[0]->account, 'L’erreur glissée se voit dans l’écriture proposée.');
        });

        // The mission: given to nobody, its tasks, its statement's marker replaced by the TTC.
        self::assertSame('Début mars, les factures de la minoterie', $mission->getTitle());
        self::assertStringContainsString('dont la MV-26-0031 (253,73 € TTC), arrivée deux fois.', $mission->getStatement());
        self::assertStringNotContainsString('{{', $mission->getStatement());
        self::assertSame([MissionTaskCheck::Pieces->value, MissionTaskCheck::Declared->value], array_column($mission->getTasks(), 'check'));

        $answerKey = self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($mission);
        self::assertNotNull($answerKey);
        self::assertTrue($answerKey->isRecorded());
        self::assertSame([['MV-26-0031', 601100], ['MV-26-0034', 601100]], array_map(static fn (array $entry): array => [$entry['document'], (int) $entry['lines'][0]['account']], $answerKey->getEntries()));

        [$assignment, $copy] = $this->given($mission, $template);
        $comparison = self::getContainer()->get(DossierCorrections::class)->compare($assignment, $copy);
        self::assertNotNull($comparison);
        self::assertSame([], $comparison->entries->gaps);
        self::assertSame([], $comparison->entries->extraEntries());
        self::assertSame(2, $comparison->entries->expectedCount);
        self::assertSame(2, $comparison->entries->conformingCount());
        self::assertSame([], $comparison->pieces->gaps);
        self::assertSame($comparison->pieces->toFind(), $comparison->pieces->spotted(), 'L’erreur et le doublon sont repérés.');
    }

    /**
     * A payroll mission (March's payroll, from the card to its entry) and a SQL mission (the sales by customer) on
     * `mini`: both installed in one chunk, their answer keys showing no gap; the SQL mission's statement cites what the
     * construction installed - a sale's number and total, a supplier's balance, a net to pay, a VAT due.
     */
    public function testAPayrollMissionAndASqlMissionPassToo(): void
    {
        $build = $this->mini();
        $chunk = $this->add($build, json_encode(['format' => 'peyra-dossier/1', 'chunk' => 'missions', 'missions' => [self::payroll(), self::sql()]], \JSON_THROW_ON_ERROR));
        self::assertSame(['paie-mars', 'ventes'], array_keys($chunk->getMissions()));
        $template = $this->template($build);
        [$payroll, $sql] = array_map(fn (int $id): Mission => $this->entityManager->find(Mission::class, $id) ?? throw new \LogicException('The mission.'), array_values($chunk->getMissions()));

        [$assignment, $copy] = $this->given($payroll, $template);
        $comparison = self::getContainer()->get(DossierCorrections::class)->compare($assignment, $copy);
        self::assertNotNull($comparison);
        self::assertSame([], $comparison->entries->gaps);
        self::assertSame([], $comparison->entries->extraEntries());
        self::assertGreaterThan(0, $comparison->entries->expectedCount, 'L’écriture de paie de mars est attendue.');
        // March changes no employee's level, trial period or exit: the payroll part of the answer key is empty, so the
        // compared correction has nothing of its own to read - the payroll entry above is what is corrected.
        self::assertNull(self::getContainer()->get(PayrollCorrections::class)->compare($assignment, $copy));

        [$assignment, $copy] = $this->given($sql, $template);
        $queries = self::getContainer()->get(SqlCorrections::class)->compare($assignment, $copy);
        self::assertCount(1, $queries);
        self::assertSame(0, SqlCorrections::misses($queries), 'La requête du corrigé rend son propre résultat.');
        self::assertSame([], self::getContainer()->get(DossierCorrections::class)->compare($assignment, $copy)?->entries->gaps);

        $net = $this->within($copy, static function () use ($copy): string {
            foreach (self::getContainer()->get(PayrollStatementsReader::class)->of($copy, new \DateTimeImmutable('2026-02-01'))->payslips as $payslip) {
                if ('S001' === $payslip->number) {
                    return FrenchFormat::amount($payslip->payslip->totals->netPay);
                }
            }
            throw new \LogicException('S001 is paid in February.');
        });
        self::assertSame(
            'La vente FV-2026-0001 (759,60 € TTC) ; le fournisseur F0001 attend 852,52 € au 28/02 ; net de S001 en février : '.$net.' € ; TVA de janvier à payer : 0,00 €.',
            $sql->getStatement(),
        );
    }

    /** Refused at reception, nothing kept: a marker off the list, a query SQLite refuses. */
    public function testAnUnknownMarkerAndAQueryThatDoesNotRunAreRefused(): void
    {
        $build = $this->mini();
        $marker = self::sql();
        $marker['statement'] = 'Le prix moyen : {{prix:FAR65}} €.';
        $refusal = $this->builds()->add($this->teacher, $this->build($build), json_encode(['format' => 'peyra-dossier/1', 'chunk' => 'missions', 'missions' => [$marker]], \JSON_THROW_ON_ERROR), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(BuildRefusal::class, $refusal);
        self::assertSame([BuildRefusalCode::Marker, 'missions[0].statement'], [$refusal->code, $refusal->path]);

        $query = self::sql();
        $query['statement'] = 'Les ventes par client.';
        $query['answer'] = [['gesture' => 'queries', 'queries' => ['ventes' => 'SELECT client, SUM(montant) FROM ventes GROUP BY client']]];
        $refusal = $this->builds()->add($this->teacher, $this->build($build), json_encode(['format' => 'peyra-dossier/1', 'chunk' => 'missions', 'missions' => [$query]], \JSON_THROW_ON_ERROR), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(BuildRefusal::class, $refusal);
        self::assertSame([BuildRefusalCode::MissionQuery, 'missions[0].answer[0].queries.ventes'], [$refusal->code, $refusal->path]);
        self::assertStringContainsString('ventes', $refusal->message);
        self::assertCount(7, $this->chunks($build), 'Rien n’est gardé.');
    }

    /**
     * A mission whose installation fails - its answer closes the exercise on 28 February, which Closings refuses (the
     * validator reads no books) - takes the chunk back to its step point: the mission installed before it is deleted with its answer key's copy, its pièces
     * leave the template.
     */
    public function testAMissionThatFailsLeavesNothingBehind(): void
    {
        $build = $this->mini();
        $failing = self::sql();
        $failing['key'] = 'cloture';
        $answer = $failing['answer'];
        \assert(\is_array($answer));
        $answer[] = ['gesture' => 'close'];
        $failing['answer'] = $answer;
        $missions = json_decode($this->json('missions'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($missions) && \is_array($missions['missions']));
        $missions['missions'][] = $failing;
        $chunk = $this->builds()->add($this->teacher, $this->build($build), json_encode($missions, \JSON_THROW_ON_ERROR), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);

        $failed = $this->chunks($build)[$chunk->getRank() - 1];
        self::assertSame(DossierBuildChunkState::Failed, $failed->getState());
        self::assertStringContainsString('Le modèle est revenu à son point d’étape.', (string) $failed->getFailure());
        self::assertSame([], $failed->getMissions());
        self::assertSame([], $this->entityManager->getRepository(Mission::class)->findBy(['author' => $this->teacher]));
        self::assertSame([], $this->entityManager->getRepository(Dossier::class)->findBy(['kind' => DossierKind::AnswerKey, 'owner' => $this->teacher]));
        $template = $this->template($build);
        self::assertSame([], $this->within($template, static fn (): array => array_values(array_filter(
            self::getContainer()->get(DocumentRepository::class)->findAllInDossier($template),
            static fn (Document $piece): bool => str_starts_with((string) $piece->getNumber(), 'MV-26-003'),
        ))), 'Les pièces de la mission quittent le modèle.');
    }

    /** @return array<string, mixed> */
    private static function payroll(): array
    {
        return [
            'key' => 'paie-mars', 'title' => 'La paie de mars',
            'statement' => 'Établissez les bulletins de mars, du relevé des éléments à l’écriture de paie.',
            'date' => '2026-03-31', 'due_days' => 7, 'level' => 'warnings', 'behaviour' => 'propose',
            'modules' => ['payroll', 'accounting'], 'activities' => ['A4.2'],
            'tasks' => [['key' => 'bulletins', 'title' => 'Les bulletins de mars', 'instruction' => 'Calculez et validez chaque bulletin, puis passez l’écriture de paie.', 'check' => 'declared']],
            'answer' => [['gesture' => 'payroll_month', 'month' => '2026-03', 'elements' => ['S001' => new \stdClass(), 'S002' => new \stdClass()], 'post' => true]],
        ];
    }

    /** @return array<string, mixed> */
    private static function sql(): array
    {
        return [
            'key' => 'ventes', 'title' => 'Les ventes par client',
            'statement' => 'La vente {{vente:V-JAN-1:numero}} ({{vente:V-JAN-1:ttc}} € TTC) ; le fournisseur F0001 attend {{solde:401000:F0001:2026-02-28}} € au 28/02 ; net de S001 en février : {{net:S001:2026-02}} € ; TVA de janvier à payer : {{tva:2026-01:a_payer}} €.',
            'date' => '2026-02-28', 'due_days' => 7, 'level' => 'warnings', 'behaviour' => 'propose',
            'modules' => ['accounting'], 'activities' => ['A7.2'],
            'tasks' => [['key' => 'ventes', 'title' => 'Les ventes par client', 'instruction' => 'Écrivez la requête du total hors taxes des ventes de chaque client.', 'check' => 'query']],
            'answer' => [['gesture' => 'queries', 'queries' => ['ventes' => 'SELECT t.nom, SUM(f.total_ht) AS ventes FROM facture f JOIN tiers t ON t.id = f.tiers_id GROUP BY t.nom ORDER BY ventes DESC']]],
        ];
    }

    /**
     * The mission given to a distribution of its template, to compare: the answer key's own dossier is then corrected
     * against its answer key.
     *
     * @return array{0: \App\Entity\Mission\MissionAssignment, 1: Dossier}
     */
    private function given(Mission $mission, Dossier $template): array
    {
        $at = new \DateTimeImmutable(self::AT);
        if (null === $this->schoolClass) {
            $year = new SchoolYear(new \DateTimeImmutable('2046-09-01'), new \DateTimeImmutable('2047-08-31'), $at);
            $this->schoolClass = new SchoolClass($year, 'BTS CG 1 construction', ClassLevel::First, $at);
            $this->entityManager->persist($year);
            $this->entityManager->persist($this->schoolClass);
        }
        $distribution = new Distribution($template, $this->teacher, $this->schoolClass, DistributionMode::Individual, $template->getDossierDate(), $at);
        $this->entityManager->persist($distribution);
        $this->entityManager->flush();
        // A construction not yet published: its missions' answer keys wait for their author's review (step 10.16b).
        self::assertTrue(self::getContainer()->get(AnswerKeyStatus::class)->awaitsReview($mission));
        self::getContainer()->get(AnswerKeys::class)->review($mission, $this->teacher, $at);
        $assignment = self::getContainer()->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+1 week'), $this->teacher, $at);
        $copy = self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($mission)?->getDossier() ?? throw new \LogicException('The answer key’s copy.');

        return [$assignment, $copy];
    }

    /** The corpus `mini` installed to its end state: both months assembled. */
    private function mini(): DossierBuild
    {
        $build = $this->builds()->create($this->teacher, $this->json('societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $this->add($build, $this->json($chunk));
        }

        return $build;
    }

    private function add(DossierBuild $build, string $json): DossierBuildChunk
    {
        $chunk = $this->builds()->add($this->teacher, $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);
        $installed = $this->chunks($build)[$chunk->getRank() - 1];
        self::assertSame(DossierBuildChunkState::Installed, $installed->getState(), (string) $installed->getFailure());

        return $installed;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function builds(): DossierBuilds
    {
        return self::getContainer()->get(DossierBuilds::class);
    }

    private function build(DossierBuild $build): DossierBuild
    {
        return $this->entityManager->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');
    }

    private function template(DossierBuild $build): Dossier
    {
        return $this->entityManager->find(Dossier::class, $build->getTemplate()->getId()) ?? throw new \LogicException('The template.');
    }

    /** @return list<DossierBuildChunk> */
    private function chunks(DossierBuild $build): array
    {
        return self::getContainer()->get(DossierBuildChunkRepository::class)->findByBuild($this->build($build));
    }

    private function json(string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/Build/mini/'.$chunk.'.json');
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function within(Dossier $dossier, \Closure $work): mixed
    {
        return self::getContainer()->get(DossierContext::class)->within($dossier, $work);
    }
}
