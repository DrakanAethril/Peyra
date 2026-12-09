<?php

declare(strict_types=1);

namespace App\Service\Connector;

use App\Entity\Connector\ConnectorPassword;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorSignIn;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\LoginOutcome;
use App\Repository\Connector\ConnectorPasswordRepository;
use App\Repository\Connector\OAuthGrantRepository;
use App\Repository\Identity\UserRepository;
use App\Service\Identity\Directory;
use App\Service\Identity\DirectoryUnavailable;
use App\Service\Identity\EntryPolicy;
use App\Service\Identity\LoginJournal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * The Claude connector's password (conception § 17.7.8), recopied from Formatool's
 * ExternalServicePasswords - and the one rule that justifies it: **the connector never gets the
 * establishment password.** That password is the directory's; it opens the workstations, the Wi-Fi
 * and the internal resources. So the connector's consent screen identifies a teacher by a password
 * of its own, chosen in « Connexions à Claude »; until one is chosen, no authorisation is possible.
 *
 * It must be strong (StrongPassword), must not contain the login, and **must not be the directory
 * password** - checked by binding to the directory with it when it is chosen, and again at every
 * authorisation, since the directory password can later be changed to it. A directory that does not
 * answer is a refusal, never an acceptance.
 *
 * Changing or removing it closes every connection opened with the old one (each OAuth grant is
 * revoked): whoever held it keeps nothing. Choosing, changing and removing go to the sign-in journal
 * (Administration › Journal des connexions); the password itself goes nowhere.
 *
 * Adapted to Peyra: no clock read here (the time is an argument, NoClockReadingTest), the directory
 * is App\Service\Identity\Directory, and an account counts only if the entry rule, asked again on
 * what the directory says now, still lets it in as a teacher.
 */
final readonly class ConnectorPasswords
{
    public const string HASHER = 'connector';

    /** What a refused check costs when there is no hash to check against: an argon2id of nothing. */
    private const string DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG';

    public const string DIRECTORY_DOWN = 'La vérification auprès de l’annuaire de l’établissement est impossible pour l’instant. Réessayez dans un instant.';

    public function __construct(
        private ConnectorPasswordRepository $passwords,
        private OAuthGrantRepository $grants,
        private UserRepository $users,
        private Directory $directory,
        private EntryPolicy $policy,
        private LoginJournal $journal,
        private PasswordHasherFactoryInterface $hashers,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(User $user): ?ConnectorPassword
    {
        return $this->passwords->findOneFor($user);
    }

    /**
     * Chooses or changes the teacher's connector password. Flushes (the journal does).
     *
     * @throws ConnectorPasswordRefused with the sentence to show
     */
    public function set(User $user, #[\SensitiveParameter] string $password, \DateTimeImmutable $now, ?string $ip = null): ConnectorPassword
    {
        $refusal = StrongPassword::refusal($password, $user->getLogin());
        if (null !== $refusal) {
            throw new ConnectorPasswordRefused($refusal);
        }
        if ($this->isDirectoryPassword($user, $password)) {
            throw new ConnectorPasswordRefused('Ce mot de passe est celui de votre compte de l’établissement : choisissez-en un autre, propre au connecteur.');
        }

        $hash = $this->hasher()->hash($password);
        $existing = $this->passwords->findOneFor($user);
        if (null !== $existing) {
            $existing->replace($hash, $now);
            $this->revokeGrants($user, $now);
            $this->journal->record($now, $user->getLogin(), LoginOutcome::ConnectorPasswordChanged, $user, ip: $ip);

            return $existing;
        }

        $created = new ConnectorPassword($user, $hash, $now);
        $this->entityManager->persist($created);
        $this->journal->record($now, $user->getLogin(), LoginOutcome::ConnectorPasswordSet, $user, ip: $ip);

        return $created;
    }

    /** Removes the teacher's connector password and closes every connection. Flushes. */
    public function remove(User $user, \DateTimeImmutable $now, ?string $ip = null): void
    {
        $existing = $this->passwords->findOneFor($user);
        $this->revokeGrants($user, $now);
        if (null === $existing) {
            $this->entityManager->flush();

            return;
        }
        $this->entityManager->remove($existing);
        $this->journal->record($now, $user->getLogin(), LoginOutcome::ConnectorPasswordRemoved, $user, ip: $ip);
    }

    /**
     * The consent screen's sign-in: a login and a connector password. Does not flush (the caller
     * does, with the grant it then writes).
     *
     * @throws DirectoryUnavailable the directory did not answer: a refusal, with its own sentence
     */
    public function check(string $login, #[\SensitiveParameter] string $password, \DateTimeImmutable $now): ConnectorSignInAttempt
    {
        $person = '' === trim($login) ? null : $this->directory->find($login);
        $user = null === $person ? null : $this->users->findOneByDirectoryId($person->stableId);
        if (null !== $person && null !== $user && !$user->isTestAccount()) {
            $decision = $this->policy->decide($person->login, $person->stableId, $person->groups);
            if (!$decision->isAdmitted() || AccountKind::Teacher !== $decision->kind) {
                $user = null;
            }
        } else {
            $user = null;
        }

        $stored = null === $user ? null : $this->passwords->findOneFor($user);
        if (null === $person || null === $user || null === $stored) {
            // A hash is computed all the same, so an unknown login costs what a known one does.
            $this->hasher()->verify(self::DUMMY_HASH, $password);

            return new ConnectorSignInAttempt(null === $user ? ConnectorSignIn::Refused : ConnectorSignIn::NoPassword);
        }

        if (!$this->hasher()->verify($stored->getPasswordHash(), $password)) {
            return new ConnectorSignInAttempt(ConnectorSignIn::Refused);
        }

        if ($this->directory->checkPassword($person, $password)) {
            return new ConnectorSignInAttempt(ConnectorSignIn::SameAsDirectoryPassword);
        }

        $stored->markUsed($now);

        return new ConnectorSignInAttempt(ConnectorSignIn::Accepted, $user);
    }

    /** @throws ConnectorPasswordRefused when the directory cannot tell */
    private function isDirectoryPassword(User $user, #[\SensitiveParameter] string $password): bool
    {
        try {
            $person = $this->directory->find($user->getLogin());
            if (null === $person) {
                throw new ConnectorPasswordRefused(self::DIRECTORY_DOWN);
            }

            return $this->directory->checkPassword($person, $password);
        } catch (DirectoryUnavailable) {
            throw new ConnectorPasswordRefused(self::DIRECTORY_DOWN);
        }
    }

    private function revokeGrants(User $user, \DateTimeImmutable $now): void
    {
        foreach ($this->grants->findUnrevokedFor($user) as $grant) {
            $grant->revoke($now);
        }
    }

    private function hasher(): PasswordHasherInterface
    {
        return $this->hashers->getPasswordHasher(self::HASHER);
    }
}
