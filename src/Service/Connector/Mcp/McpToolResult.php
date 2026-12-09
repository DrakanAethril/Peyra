<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

/**
 * What a tool answers: a text block for the model, and the same data as `structuredContent` when it is an object.
 * Every answer holds under LIMIT bytes (conception § 17.7.4): a longer one is a refusal that says how to ask for less.
 */
final readonly class McpToolResult
{
    /** The most a tool answers, in bytes (30 Ko). */
    public const int LIMIT = 30 * 1024;

    /**
     * @param list<array<string, mixed>> $content
     * @param array<string, mixed>|null  $structured
     */
    public function __construct(
        public array $content,
        public ?array $structured = null,
        public bool $isError = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws McpToolException when the answer is longer than LIMIT
     */
    public static function data(array $data): self
    {
        $json = json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        self::fit($json);

        return new self([['type' => 'text', 'text' => $json]], $data);
    }

    /** @throws McpToolException when the text is longer than LIMIT */
    public static function text(string $text): self
    {
        self::fit($text);

        return new self([['type' => 'text', 'text' => $text]]);
    }

    public static function error(McpToolException $exception): self
    {
        if (null !== $exception->data) {
            return new self([['type' => 'text', 'text' => json_encode($exception->data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)]], $exception->data, true);
        }
        $text = $exception->getMessage();
        if ([] !== $exception->details) {
            $text .= "\n- ".implode("\n- ", $exception->details);
        }

        return new self([['type' => 'text', 'text' => $text]], null, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $result = ['content' => $this->content, 'isError' => $this->isError];
        if (null !== $this->structured) {
            $result['structuredContent'] = $this->structured;
        }

        return $result;
    }

    private static function fit(string $text): void
    {
        if (\strlen($text) > self::LIMIT) {
            throw new McpToolException(\sprintf('La réponse dépasse %d Ko : demande une page plus petite (`page`) ou un filtre plus étroit.', intdiv(self::LIMIT, 1024)));
        }
    }
}
