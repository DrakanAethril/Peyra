<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorQuota;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The connector's quotas (conception § 17.7.7), per teacher: `take()` counts one call and refuses the one past the limit
 * with the seconds after which asking again makes sense - a JSON answer, never an error page -; `remaining()` reads a
 * quota without counting (`whoami`). A chunk answered « occupé » is not counted: the tools ask whether the construction
 * is busy before they take.
 */
final readonly class McpQuotas
{
    public function __construct(
        #[Target('dossier_build_write')] private RateLimiterFactoryInterface $buildWrite,
        #[Target('dossier_build_validate')] private RateLimiterFactoryInterface $buildValidate,
        #[Target('connector_class_write')] private RateLimiterFactoryInterface $classWrite,
    ) {
    }

    /** @throws McpToolException with `quota`, `limit` and `retryAfterSeconds` when the quota is used up */
    public function take(User $teacher, ConnectorQuota $quota, \DateTimeImmutable $now): void
    {
        $limit = $this->factory($quota)->create(self::key($teacher))->consume();
        if ($limit->isAccepted()) {
            return;
        }
        $wait = max(1, $limit->getRetryAfter()->getTimestamp() - $now->getTimestamp());
        $message = \sprintf('Quota atteint : %d %s par heure. Réessaie dans %d secondes, ou continue dans Peyra.', $limit->getLimit(), $quota->label(), $wait);

        throw McpToolException::withData($message, ['refused' => ['code' => 'quota.'.$quota->value, 'message' => $message], 'quota' => $quota->value, 'limit' => $limit->getLimit(), 'retryAfterSeconds' => $wait, 'written' => 'rien']);
    }

    /** @return array{limit: int, remaining: int} what is left of the quota this hour, the call counting for nothing */
    public function remaining(User $teacher, ConnectorQuota $quota): array
    {
        $limit = $this->peek($teacher, $quota);

        return ['limit' => $limit->getLimit(), 'remaining' => $limit->getRemainingTokens()];
    }

    private function peek(User $teacher, ConnectorQuota $quota): RateLimit
    {
        return $this->factory($quota)->create(self::key($teacher))->consume(0);
    }

    private function factory(ConnectorQuota $quota): RateLimiterFactoryInterface
    {
        return match ($quota) {
            ConnectorQuota::BuildWrite => $this->buildWrite,
            ConnectorQuota::BuildValidate => $this->buildValidate,
            ConnectorQuota::ClassWrite => $this->classWrite,
        };
    }

    private static function key(User $teacher): string
    {
        return 'user:'.$teacher->getId();
    }
}
