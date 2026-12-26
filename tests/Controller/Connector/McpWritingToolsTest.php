<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Entity\Audit\AuditEvent;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Connector\ConnectorAccess;
use App\Enum\Connector\ConnectorQuota;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Security\SignIn;
use App\Service\Connector\ConnectorSetting;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Dossier\Build\Construction\BuildPublication;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Tests\Support\JsonTree;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The connector's writing tools (step 10.13, conception § 17.7.4 to § 17.7.7): the corpus `mini` built through the
 * connector alone, from `dossier_create` to « À relire » and its publication with the teacher's attestation; a refusal
 * answered as the object of § 17.4.3 and noted on the construction (view `refusals`); « occupé » counted for nothing;
 * each quota reached; « Prolonger » (`continueFrom`); a return before a chunk; the trail « via Claude, connexion n° … ».
 */
final class McpWritingToolsTest extends WebTestCase
{
    use CallsTheConnector;
    use SignsIn;

    private const string AT = '2026-12-09 10:00';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = $this->client->getContainer();
        $martin = $container->get(SignIn::class)->withoutPassword('prof.martin', null);
        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $martin, new \DateTimeImmutable(self::AT));
        $container->get(EntityManagerInterface::class)->flush();
        $this->bearer = $this->tokenOf('prof.martin');
    }

    /** « Fini quand » of the step: `mini` goes from `dossier_create` to « À relire » through the connector alone, then is published. */
    public function testMiniIsBuiltCheckedAndPublishedThroughTheConnectorAlone(): void
    {
        $names = $this->studentNames();
        $answers = [];
        $created = $this->tool('dossier_create', ['document' => $this->decoded('societe')]);
        $answers[] = $created;
        self::assertSame('building', $created->string('state'));
        self::assertSame('ouverture', $created->string('next'));
        self::assertStringStartsWith('http://localhost/teacher/library/', $created->string('link'));
        $buildId = $created->int('buildId');
        $this->settle($buildId);

        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'] as $rank => $chunk) {
            // The month checked first, as the instructions say of a doubtful chunk: nothing is written.
            $tried = $this->tool('dossier_validate', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            self::assertTrue($tried->bool('accepted'), $chunk);
            self::assertTrue($tried->has('preview'));
            self::assertTrue($tried->has('report.signals'));

            $added = $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            $answers[] = $added;
            self::assertSame($rank + 2, $added->int('chunk.rank'), $chunk);
            self::assertSame('installing', $added->string('state'));
            self::assertSame(DossierBuilds::BUSY_SECONDS, $added->int('retryAfterSeconds'));
            $this->settle($buildId);
            $installed = $this->entityManager()->getRepository(DossierBuildChunk::class)->findOneBy(['build' => $buildId, 'rank' => $rank + 2]);
            self::assertSame(DossierBuildChunkState::Installed, $installed?->getState(), (string) $installed?->getFailure());
        }
        self::assertSame(1, $this->tool('dossier_get', ['buildId' => $buildId, 'view' => 'missions'])->count('missions'));

        $finished = $this->tool('dossier_finish', ['buildId' => $buildId]);
        $answers[] = $finished;
        self::assertSame('checking', $finished->string('state'));
        $this->settle($buildId);
        self::assertTrue($this->client->getContainer()->get(DossierBuildChecking::class)->run($buildId, new \DateTimeImmutable(self::AT)));
        self::assertSame('to_review', $this->tool('dossier_get', ['buildId' => $buildId, 'view' => 'check'])->string('state'), 'Le contrôle de `mini` est vert : « À relire ».');

        $recap = $this->tool('dossier_publish', ['buildId' => $buildId, 'dryRun' => true]);
        $answers[] = $recap;
        self::assertTrue($recap->bool('publishable'));
        self::assertSame([BuildPublication::REVIEWED, BuildPublication::NO_REAL_DATA], $recap->strings('attestation'));
        self::assertSame([], $recap->strings('unprintedPieces'));
        self::assertSame('Boulangerie Lumen SARL', $recap->string('names.company'));
        self::assertGreaterThan(0, $recap->count('names.thirdParties'));
        self::assertSame('to_review', $this->build($buildId)->getState()->value, 'Le récapitulatif ne publie rien.');

        $refused = $this->call('dossier_publish', ['buildId' => $buildId, 'attest' => ['reviewed' => true]]);
        self::assertTrue($refused->bool('isError'));
        self::assertStringContainsString(BuildPublication::NO_REAL_DATA, $refused->string('structuredContent.refused.message'));
        self::assertSame('to_review', $this->build($buildId)->getState()->value);

        $published = $this->tool('dossier_publish', ['buildId' => $buildId, 'attest' => ['reviewed' => true, 'noRealData' => true]]);
        $answers[] = $published;
        self::assertTrue($published->bool('published'));
        self::assertSame('published', $this->build($buildId)->getState()->value);
        self::assertTrue($this->toolFails('dossier_add', ['buildId' => $buildId, 'document' => $this->json('missions')]), 'Une construction publiée ne reçoit plus rien.');

        // The trail names the connection every gesture came through.
        $connection = $this->entityManager()->getRepository(OAuthGrant::class)->findOneBy([])?->getId();
        $trail = array_map(static fn (AuditEvent $event): string => $event->getSummary(), $this->entityManager()->getRepository(AuditEvent::class)->findBy(['dossierId' => $this->build($buildId)->getTemplate()->getId()]));
        $via = array_filter($trail, static fn (string $line): bool => str_contains($line, 'via Claude, connexion n° '.$connection));
        self::assertGreaterThanOrEqual(10, \count($via), implode("\n", $trail));
        self::assertNotEmpty(array_filter($trail, static fn (string $line): bool => str_starts_with($line, 'Construction publiée via Claude, connexion n° '.$connection)));

        $everything = implode("\n", array_map(static fn (JsonTree $answer): string => json_encode($answer->toArray(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), $answers));
        foreach ($names as $name) {
            self::assertStringNotContainsString($name, $everything);
        }
    }

    /** A refusal is the object of § 17.4.3 with `isError`; the refusals of `dossier_add` are noted, those of a trial are not. */
    public function testARefusalIsTheFormatsObjectAndIsNotedOnTheConstruction(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);

        $refused = $this->call('dossier_add', ['buildId' => $buildId, 'document' => $this->json('scenario')]);
        self::assertTrue($refused->bool('isError'));
        self::assertSame('order.out_of_order', $refused->string('structuredContent.refused.code'));
        self::assertSame('scenario', $refused->string('structuredContent.refused.chunk'));
        self::assertSame('chunk', $refused->string('structuredContent.refused.path'));
        self::assertNotSame('', $refused->string('structuredContent.refused.fix'));
        self::assertStringStartsWith('rien', $refused->string('structuredContent.written'));
        self::assertSame($refused->string('structuredContent.refused.code'), JsonTree::decode($this->text($refused))->string('refused.code'), 'Le texte rendu au modèle est le même objet.');

        $broken = $this->decoded('ouverture');
        unset($broken['chunk']);
        self::assertTrue($this->toolFails('dossier_add', ['buildId' => $buildId, 'document' => $broken]));
        self::assertTrue($this->toolFails('dossier_validate', ['buildId' => $buildId, 'document' => $this->json('scenario')]), 'Une vérification refusée…');
        self::assertTrue($this->toolFails('dossier_add', ['buildId' => $buildId, 'document' => $this->json('scenario'), 'dryRun' => true]));

        $refusals = $this->tool('dossier_get', ['buildId' => $buildId, 'view' => 'refusals']);
        self::assertSame(2, $refusals->int('total'), '… n’est pas notée : seuls les refus de `dossier_add` le sont.');
        self::assertSame(['order.out_of_order' => 1], array_intersect_key($refusals->tree('byCode')->toArray(), ['order.out_of_order' => true]));
        self::assertSame('scenario', $refusals->string('rows.1.chunk'));
        self::assertSame($this->entityManager()->getRepository(OAuthGrant::class)->findOneBy([])?->getId(), $refusals->int('rows.1.connection'));
        self::assertStringNotContainsString('Boulangerie', $this->text($this->call('dossier_get', ['buildId' => $buildId, 'view' => 'refusals'])), 'Le document refusé n’est pas gardé.');

        $tried = $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json('ouverture'), 'dryRun' => true]);
        self::assertTrue($tried->bool('accepted'));
        self::assertSame(1, $this->tool('dossier_get', ['buildId' => $buildId])->count('chunks'), 'Un `dryRun` n’écrit rien.');

        // Arguments missing or a construction that is not one's own: a refusal in words.
        self::assertTrue($this->toolFails('dossier_add', ['buildId' => $buildId]));
        self::assertTrue($this->toolFails('dossier_create', []));
        self::assertTrue($this->toolFails('dossier_create', ['document' => $this->json('societe'), 'continueFrom' => 1]));
        $this->client->getContainer()->get(SignIn::class)->withoutPassword('prof.durand', null);
        $this->bearer = $this->tokenOf('prof.durand');
        foreach (['dossier_add' => ['document' => $this->json('ouverture')], 'dossier_finish' => [], 'dossier_rewind' => ['beforeChunk' => 1], 'dossier_publish' => ['dryRun' => true], 'dossier_validate' => ['document' => $this->json('ouverture')]] as $tool => $arguments) {
            self::assertStringContainsString('Construction introuvable', $this->text($this->call($tool, ['buildId' => $buildId, ...$arguments])), $tool);
        }
    }

    /** A chunk sent while the previous one installs is « occupé », with its seconds, a plain result (10.Q), counted in no quota. */
    public function testABusyConstructionAnswersOccupiedAndCountsForNothing(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        $container = $this->client->getContainer();
        $build = $this->build($buildId); // clears the unit of work: the author is read after it
        $chunk = $container->get(DossierBuilds::class)->add($this->user('prof.martin'), $build, $this->json('ouverture'), null, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk);
        $before = $this->tool('whoami')->int('quotas.dossier_build_write.remaining');

        foreach (['dossier_add' => ['document' => $this->json('scenario')], 'dossier_finish' => [], 'dossier_rewind' => ['beforeChunk' => 2]] as $tool => $arguments) {
            $busy = $this->call($tool, ['buildId' => $buildId, ...$arguments]);
            self::assertFalse($busy->bool('isError'), $tool.' : « occupé » est une attente, pas un échec (10.Q).');
            self::assertTrue($busy->bool('structuredContent.busy'), $tool);
            self::assertSame(DossierBuilds::BUSY_SECONDS, $busy->int('structuredContent.retryAfterSeconds'));
            self::assertSame($chunk->getRank(), $busy->int('structuredContent.installing'), $tool);
            self::assertSame('rien', $busy->string('structuredContent.written'), $tool);
            self::assertStringStartsWith('Occupé', $busy->string('structuredContent.message'), $tool);
        }
        self::assertSame($before, $this->tool('whoami')->int('quotas.dossier_build_write.remaining'));
        self::assertSame(0, $this->tool('dossier_get', ['buildId' => $buildId, 'view' => 'refusals'])->int('total'));
    }

    /** Each quota refuses the call past its limit with `retryAfterSeconds`; `whoami` reads what is left without counting. */
    public function testEachQuotaRefusesWithTheSecondsToWait(): void
    {
        $whoami = $this->tool('whoami');
        self::assertSame(60, $whoami->int('quotas.dossier_build_write.limit'));
        self::assertSame(120, $whoami->int('quotas.dossier_build_validate.limit'));
        self::assertSame(30, $whoami->int('quotas.connector_class_write.limit'));
        self::assertSame(30, $this->tool('whoami')->int('quotas.connector_class_write.remaining'), '`whoami` ne compte pas.');

        $this->exhaust('dossier_build_validate', 120);
        $quota = $this->call('dossier_validate', ['document' => $this->json('societe')]);
        self::assertTrue($quota->bool('isError'));
        self::assertSame('quota.dossier_build_validate', $quota->string('structuredContent.refused.code'));
        self::assertGreaterThan(0, $quota->int('structuredContent.retryAfterSeconds'));

        $this->exhaust('dossier_build_write', 60);
        $quota = $this->call('dossier_create', ['document' => $this->json('societe')]);
        self::assertSame('quota.dossier_build_write', $quota->string('structuredContent.refused.code'));
        self::assertGreaterThan(0, $quota->int('structuredContent.retryAfterSeconds'));
        self::assertSame('rien', $quota->string('structuredContent.written'));
        self::assertSame(0, $this->tool('whoami')->int('quotas.buildingConstructions.used'), 'Rien n’a été créé.');

        // The classes' quota has no tool yet (steps 10.15, 10.16): its limiter refuses the same way.
        $quotas = $this->client->getContainer()->get(McpQuotas::class);
        $martin = $this->user('prof.martin');
        for ($i = 0; $i < 30; ++$i) {
            $quotas->take($martin, ConnectorQuota::ClassWrite, new \DateTimeImmutable());
        }
        try {
            $quotas->take($martin, ConnectorQuota::ClassWrite, new \DateTimeImmutable());
            self::fail('Le 31e appel de l’heure est refusé.');
        } catch (McpToolException $refused) {
            self::assertSame('quota.connector_class_write', (new JsonTree($refused->data ?? []))->string('refused.code'));
        }
        self::assertSame(0, $this->tool('whoami')->int('quotas.connector_class_write.remaining'));
    }

    /** « Prolonger » through the connector: a template one may duplicate, a new title, the construction waiting for `scenario`. */
    public function testContinueFromProlongsATemplateOneMayDuplicate(): void
    {
        $container = $this->client->getContainer();
        $installer = $container->get(DemoInstaller::class);
        $vasseur = $installer->installTemplate('test', new \DateTimeImmutable(self::AT)) ?? $installer->findTemplate();
        self::assertInstanceOf(Dossier::class, $vasseur);

        self::assertTrue($this->toolFails('dossier_create', ['continueFrom' => $vasseur->getId()]), 'Le titre est demandé.');
        self::assertStringContainsString('Modèle introuvable', $this->text($this->call('dossier_create', ['continueFrom' => 999999, 'title' => 'Rien'])));

        $prolonged = $this->tool('dossier_create', ['continueFrom' => $vasseur->getId(), 'title' => 'Vasseur, avril 2026']);
        self::assertSame('scenario', $prolonged->string('next'));
        self::assertSame('Vasseur, avril 2026', $prolonged->string('title'));
        self::assertNotSame($vasseur->getId(), $prolonged->int('templateId'));
        $summary = $this->tool('dossier_get', ['buildId' => $prolonged->int('buildId')]);
        self::assertTrue($summary->bool('prolongs'));
        self::assertSame('scenario', $summary->string('awaited.0.chunk'));
    }

    /** `dossier_rewind` returns before a chunk installed and says which went back; the first chunk is never one. */
    public function testRewindGoesBackBeforeAnInstalledChunk(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        foreach (['ouverture', 'scenario', 'paie-2026-01'] as $chunk) {
            $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            $this->settle($buildId);
        }

        self::assertTrue($this->toolFails('dossier_rewind', ['buildId' => $buildId, 'beforeChunk' => 1]), 'Jamais avant `societe`.');
        self::assertTrue($this->toolFails('dossier_rewind', ['buildId' => $buildId, 'beforeChunk' => 9]));
        $rewound = $this->tool('dossier_rewind', ['buildId' => $buildId, 'beforeChunk' => 3]);
        self::assertSame('building', $rewound->string('state'));
        self::assertSame([3, 4], $rewound->toArray()['rewound'] ?? null);
        self::assertSame('scenario', $this->tool('dossier_get', ['buildId' => $buildId])->string('awaited.0.chunk'));
    }

    // --- helpers

    private function entityManager(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function build(int $id): DossierBuild
    {
        $this->entityManager()->clear();

        return $this->entityManager()->find(DossierBuild::class, $id) ?? throw new \LogicException('No such construction.');
    }

    /** What the background leaves to do once the answer has left: the installation, the prints. */
    private function settle(int $buildId): void
    {
        $this->advance($this->build($buildId));
    }

    /** @return array<string, mixed> */
    private function decoded(string $chunk): array
    {
        $decoded = json_decode($this->json($chunk), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function exhaust(string $limiter, int $tokens): void
    {
        $factory = $this->client->getContainer()->get('limiter.'.$limiter);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $factory->create('user:'.$this->user('prof.martin')->getId())->consume($tokens);
    }

    /** @return list<string> the names and logins of three students, signed in so that they exist */
    private function studentNames(): array
    {
        $names = [];
        foreach (['lucas.bernard', 'manon.chevalier', 'ines.morel'] as $login) {
            $this->client->getContainer()->get(SignIn::class)->withoutPassword($login, null);
            $student = $this->user($login);
            $names[] = $student->getDisplayName();
            $names[] = $student->getLogin();
        }

        return $names;
    }
}
