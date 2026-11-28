<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/** A rubric of a statement with its posts and its totals (gross, depreciation, net; the previous net). */
final readonly class RubricAmounts
{
    /** @param list<PostAmounts> $posts */
    public function __construct(
        public StatementRubric $rubric,
        public array $posts,
        public Money $gross,
        public Money $depreciation,
        public ?Money $previous,
    ) {
    }

    public function net(): Money
    {
        return $this->gross->minus($this->depreciation);
    }

    public function isEmpty(): bool
    {
        return [] === $this->visiblePosts();
    }

    /** @return list<PostAmounts> the posts that hold something this exercise or the previous one: the screens draw these */
    public function visiblePosts(): array
    {
        return array_values(array_filter($this->posts, static fn (PostAmounts $post): bool => !$post->isEmpty()));
    }
}
