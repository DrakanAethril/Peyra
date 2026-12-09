<?php

declare(strict_types=1);

namespace App\Tests\Service\Connector;

use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\LoginEvent;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorSignIn;
use App\Enum\Identity\LoginOutcome;
use App\Security\SignIn;
use App\Service\Connector\ConnectorPasswordRefused;
use App\Service\Connector\ConnectorPasswords;
use App\Service\Identity\DirectoryUnavailable;
use App\Tests\Support\InMemoryDirectory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The connector never gets the establishment password (conception § 17.7.8, recopied from
 * Formatool's ExternalServicePasswordsTest): the rule at the moment the connector password is
 * chosen, and again at every authorisation, against the test directory.
 */
final class ConnectorPasswordsTest extends KernelTestCase
{
    private const string DIRECTORY = 'Etablissement#2026';
    private const string CONNECTOR = 'Claude-Connecteur#1';

    private \DateTimeImmutable $now;

    private ConnectorPasswords $passwords;

    private InMemoryDirectory $directory;

    private EntityManagerInterface $entityManager;

    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-09 10:00:00');
        $this->passwords = self::getContainer()->get(ConnectorPasswords::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $directory = self::getContainer()->get(self::directoryServiceId());
        \assert($directory instanceof InMemoryDirectory);
        $this->directory = $directory;
        $this->directory->setPassword('prof.durand', self::DIRECTORY);
        $this->teacher = self::getContainer()->get(SignIn::class)->withoutPassword('prof.durand', null);
    }

    public function testAConnectorPasswordIsStoredHashedAndOpensTheConsent(): void
    {
        $stored = $this->passwords->set($this->teacher, self::CONNECTOR, $this->now);

        self::assertStringNotContainsString(self::CONNECTOR, $stored->getPasswordHash());
        $attempt = $this->passwords->check('prof.durand', self::CONNECTOR, $this->now);
        self::assertTrue($attempt->isAccepted());
        self::assertSame($this->teacher, $attempt->user);
        self::assertEquals($this->now, $stored->getLastUsedAt());
        self::assertSame([LoginOutcome::Success, LoginOutcome::ConnectorPasswordSet], $this->journal());
    }

    public function testTheDirectoryPasswordIsNeverAccepted(): void
    {
        $this->assertRefusedWith('celui de votre compte de l’établissement', self::DIRECTORY);
        self::assertNull($this->passwords->find($this->teacher));
    }

    public function testAWeakPasswordOrOneWithTheLoginIsRefused(): void
    {
        $this->assertRefusedWith('12 caractères', 'Court#1a');
        $this->assertRefusedWith('majuscule', 'sansmajusculeni#chiffre');
        $this->assertRefusedWith('identifiant', 'Prof.Durand#2026x');
    }

    public function testAnUnreachableDirectoryRefusesRatherThanAssumes(): void
    {
        $this->directory->takeDown();

        $this->assertRefusedWith('impossible', self::CONNECTOR);
        $this->expectException(DirectoryUnavailable::class);
        $this->passwords->check('prof.durand', self::CONNECTOR, $this->now);
    }

    public function testNoConnectorPasswordMeansNoAuthorisation(): void
    {
        // Not even with the directory password: the connector does not know it.
        self::assertSame(ConnectorSignIn::NoPassword, $this->passwords->check('prof.durand', self::DIRECTORY, $this->now)->outcome);
    }

    public function testAWrongPasswordAnUnknownAccountAndAStudentLookAlike(): void
    {
        $this->passwords->set($this->teacher, self::CONNECTOR, $this->now);

        self::assertSame(ConnectorSignIn::Refused, $this->passwords->check('prof.durand', 'Autre-Chose#2026', $this->now)->outcome);
        self::assertSame(ConnectorSignIn::Refused, $this->passwords->check('personne.inconnue', self::CONNECTOR, $this->now)->outcome);
        self::getContainer()->get(SignIn::class)->withoutPassword('ines.morel', null);
        self::assertSame(ConnectorSignIn::Refused, $this->passwords->check('ines.morel', self::CONNECTOR, $this->now)->outcome);
    }

    public function testATeacherTheEntryRuleNoLongerLetsInIsRefused(): void
    {
        $this->passwords->set($this->teacher, self::CONNECTOR, $this->now);
        // Taken out of the teachers' group: the directory still knows them, Peyra no longer does.
        $person = $this->directory->find('prof.durand');
        self::assertNotNull($person);
        $this->directory->add('prof.durand', $person->displayName, ['sio-1'], $person->stableId);
        $this->directory->setPassword('prof.durand', self::DIRECTORY);

        self::assertSame(ConnectorSignIn::Refused, $this->passwords->check('prof.durand', self::CONNECTOR, $this->now)->outcome);
    }

    public function testAConnectorPasswordThatBecameTheDirectoryOneStopsWorking(): void
    {
        $this->passwords->set($this->teacher, self::CONNECTOR, $this->now);
        // The teacher later changed their establishment password to the connector one.
        $this->directory->setPassword('prof.durand', self::CONNECTOR);

        self::assertSame(ConnectorSignIn::SameAsDirectoryPassword, $this->passwords->check('prof.durand', self::CONNECTOR, $this->now)->outcome);
    }

    public function testChangingOrRemovingThePasswordClosesTheConnections(): void
    {
        $this->passwords->set($this->teacher, self::CONNECTOR, $this->now);
        $client = new OAuthClient('c', 'Claude', ['https://claude.ai/api/mcp/auth_callback'], null, $this->now);
        $first = new OAuthGrant($this->teacher, $client, 'dossiers', $this->now);
        $this->entityManager->persist($client);
        $this->entityManager->persist($first);
        $this->entityManager->flush();

        $this->passwords->set($this->teacher, 'Nouveau-Secret#2026', $this->now);
        self::assertTrue($first->isRevoked());
        self::assertSame(ConnectorSignIn::Refused, $this->passwords->check('prof.durand', self::CONNECTOR, $this->now)->outcome);

        $second = new OAuthGrant($this->teacher, $client, 'dossiers', $this->now);
        $this->entityManager->persist($second);
        $this->entityManager->flush();
        $this->passwords->remove($this->teacher, $this->now);
        self::assertTrue($second->isRevoked());
        self::assertSame(ConnectorSignIn::NoPassword, $this->passwords->check('prof.durand', 'Nouveau-Secret#2026', $this->now)->outcome);
        self::assertSame([LoginOutcome::Success, LoginOutcome::ConnectorPasswordSet, LoginOutcome::ConnectorPasswordChanged, LoginOutcome::ConnectorPasswordRemoved], $this->journal());
    }

    private function assertRefusedWith(string $sentence, string $password): void
    {
        try {
            $this->passwords->set($this->teacher, $password, $this->now);
            self::fail(\sprintf('« %s » was accepted.', $password));
        } catch (ConnectorPasswordRefused $refusal) {
            self::assertStringContainsString($sentence, $refusal->getMessage());
        }
    }

    /** @return list<LoginOutcome> the sign-in journal's lines for prof.durand, oldest first */
    private function journal(): array
    {
        $events = $this->entityManager->getRepository(LoginEvent::class)->findBy(['login' => 'prof.durand'], ['id' => 'ASC']);

        return array_map(static fn (LoginEvent $event): LoginOutcome => $event->getOutcome(), $events);
    }

    /** Declared `string` on purpose: PHPStan reads the dev container, where the directory is LDAP. */
    private static function directoryServiceId(): string
    {
        return InMemoryDirectory::class;
    }
}
