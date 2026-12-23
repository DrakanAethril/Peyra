<?php

declare(strict_types=1);

namespace App\Service\Shared\Pdf;

use Symfony\Contracts\Service\ResetInterface;

/**
 * While open, PdfRenderer prints nothing: it hands each page to `$keep` and answers a placeholder (step 6.4a).
 * « Emporter le dossier » reads a whole dossier in one consistent transaction through the dossier's own screens;
 * the pages are laid out there, and Gotenberg prints them once the transaction is over. Closed otherwise, and at
 * each request's end.
 */
final class PdfDeferral implements ResetInterface
{
    private const string PLACEHOLDER = '%PDF-deferred ';

    /** @var (\Closure(string): string)|null */
    private ?\Closure $keep = null;

    /**
     * @template T
     *
     * @param \Closure(string): string $keep keeps a page (its HTML) and answers what finds it again
     * @param \Closure(): T            $work
     *
     * @return T
     */
    public function during(\Closure $keep, \Closure $work): mixed
    {
        $this->keep = $keep;
        try {
            return $work();
        } finally {
            $this->keep = null;
        }
    }

    public function isOpen(): bool
    {
        return null !== $this->keep;
    }

    public function defer(string $html): string
    {
        return self::PLACEHOLDER.($this->keep ?? throw new \LogicException('No page is deferred now.'))($html);
    }

    /** What `$keep` answered for the page an answer stands for, null when it stands for none. */
    public static function kept(string $pdf): ?string
    {
        return str_starts_with($pdf, self::PLACEHOLDER) ? substr($pdf, \strlen(self::PLACEHOLDER)) : null;
    }

    public function reset(): void
    {
        $this->keep = null;
    }
}
