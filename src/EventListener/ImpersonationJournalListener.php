<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Identity\User;
use App\Enum\Identity\AdministrationAction;
use App\Service\Identity\AdministrationJournal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * Writes every « Se connecter en tant que » to the administration journal, entering and leaving:
 * whatever is done in between is signed with the other account's name, so the journal is where it
 * reads who was really there.
 *
 * The firewall fires the same event both ways. Entering, the token being built is a
 * SwitchUserToken whose original token is the actor's; leaving, it is the actor's own token again,
 * and the account being left is the one still in the token storage.
 */
final readonly class ImpersonationJournalListener
{
    public function __construct(
        private AdministrationJournal $journal,
        private EntityManagerInterface $entityManager,
        private TokenStorageInterface $tokens,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: SecurityEvents::SWITCH_USER)]
    public function onSwitchUser(SwitchUserEvent $event): void
    {
        $token = $event->getToken();
        if ($token instanceof SwitchUserToken) {
            $actor = $token->getOriginalToken()->getUser();
            $target = $event->getTargetUser();
            $action = AdministrationAction::ImpersonationStarted;
        } else {
            $actor = $event->getTargetUser();
            $target = $this->tokens->getToken()?->getUser();
            $action = AdministrationAction::ImpersonationEnded;
        }
        if (!$actor instanceof User || !$target instanceof User) {
            return;
        }
        $this->journal->record($this->clock->now(), $actor, $action, $target->getLogin(), $target->getDisplayName(), $target->getKind()->label());
        $this->entityManager->flush();
    }
}
