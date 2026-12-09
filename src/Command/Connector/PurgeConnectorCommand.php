<?php

declare(strict_types=1);

namespace App\Command\Connector;

use App\Command\Shared\SharedLockableTrait;
use App\Repository\Connector\OAuthAuthorizationCodeRepository;
use App\Repository\Connector\OAuthClientRepository;
use App\Repository\Connector\OAuthTokenRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The Claude connector's retention (conception § 17.7.1), scheduled daily (App\Scheduler\PeyraSchedule):
 * the authorisation codes and tokens expired for more than 30 days, and the clients registered more
 * than 30 days ago that no teacher ever consented to - registration is open to the internet, so these
 * are what automated registrations leave behind. A connection (OAuthGrant) is kept, revoked or not:
 * its number names what was done through the connector. It touches no dossier, no account, no
 * enrolment.
 */
#[AsCommand(name: 'app:connector:purge', description: 'Supprime les codes et jetons du connecteur Claude expirés depuis 30 jours et les clients jamais autorisés')]
final class PurgeConnectorCommand extends Command
{
    use SharedLockableTrait;

    public const int RETENTION_DAYS = 30;

    public function __construct(
        private readonly OAuthAuthorizationCodeRepository $codes,
        private readonly OAuthTokenRepository $tokens,
        private readonly OAuthClientRepository $clients,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->lock()) {
            $io->note('Une autre exécution est en cours.');

            return Command::SUCCESS;
        }
        $before = $this->clock->now()->modify(\sprintf('-%d days', self::RETENTION_DAYS));
        $codes = $this->codes->deleteExpiredBefore($before);
        $tokens = $this->tokens->deleteExpiredBefore($before);
        $clients = $this->clients->deleteUnconsentedBefore($before);
        $io->writeln(\sprintf('%d code(s), %d jeton(s) et %d client(s) jamais autorisé(s) supprimés.', $codes, $tokens, $clients));

        return Command::SUCCESS;
    }
}
