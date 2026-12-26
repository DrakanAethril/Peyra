<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Dossier\BuildOperationKind;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Document\Documents;
use App\Service\Document\Generator\InvoiceGenerator;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\Chunk\BuildOperation;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\DossierContext;
use App\Service\Shared\Pdf\PdfRenderingFailed;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The print pass of a construction (conception § 17.5.2, « l'impression attend »): the pièces its installed chunks ask
 * for (`paper: true` on a purchase, a supplier's credit note or a fixed asset's invoice) printed by the generator of pièces in their supplier's
 * look, arriving on their own date, posted to the entry the installation wrote - what DemoInstaller does for Vasseur's
 * January. It runs when no chunk is being installed (DossierBuildRunner), a few pièces a pass, so that it never holds the
 * next chunk back; a pièce already posted to its entry is not printed again, which is what lets the pass start over after
 * the template went back to a step point.
 *
 * A pièce Gotenberg cannot render holds the others back no more (step 15.2): the pass goes on to the next ones, and fails
 * only when it printed nothing; the pass after a failed one begins further on, so that five of them at the head of the
 * chunk hold nothing back either (15.R).
 *
 * A sale's PDF is not printed here: the sales screen renders a validated document's paper on demand.
 */
final readonly class DossierBuildPrinting
{
    /** Pièces tried in one pass: Gotenberg takes about half a second each. */
    public const int PER_PASS = 5;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DossierContext $context,
        private DossierBuildOperations $operations,
        private InvoiceGenerator $invoices,
        private Documents $documents,
        private DocumentRepository $pieces,
        private DossierBuildChunkRepository $chunks,
    ) {
    }

    /** One pass over the chunk; true when pièces are left to print, false once it is all printed (marked so). */
    public function pass(DossierBuildChunk $chunk): bool
    {
        $build = $chunk->getBuild();
        $template = $build->getTemplate();
        $operations = self::printable($chunk);

        $failures = $chunk->getPrintFailures();

        $left = $this->context->within($template, function () use ($template, $operations, $build, $failures): bool {
            $waiting = [];
            foreach ($operations as $operation) {
                $entry = $this->operations->purchaseEntryOf($template, $operation)
                    ?? throw new \LogicException(\sprintf('The purchase %s of construction %d has its entry.', $operation->facts->text('number'), (int) $build->getId()));
                if (null === $this->pieces->findOneByEntry($entry)) {
                    $waiting[] = [$operation, $entry];
                }
            }
            $from = [] === $waiting ? 0 : ($failures * self::PER_PASS) % \count($waiting);
            $printed = 0;
            $failure = null;
            foreach (\array_slice([...\array_slice($waiting, $from), ...\array_slice($waiting, 0, $from)], 0, self::PER_PASS) as [$operation, $entry]) {
                $invoice = $this->operations->prepare($template, $operation);
                try {
                    $pieces = $this->invoices->generate($template, $invoice, $build->getAuthor());
                } catch (PdfRenderingFailed $exception) { // the paper comes first: nothing of this pièce is written
                    $failure ??= $exception;
                    continue;
                }
                foreach ($pieces as $piece) {
                    $this->documents->scheduleArrival($piece, $operation->date, $build->getAuthor());
                    $piece->posted($entry);
                }
                $this->entityManager->flush();
                ++$printed;
            }
            if (0 === $printed && null !== $failure) {
                throw $failure;
            }

            return $printed < \count($waiting);
        });
        if (!$left) {
            $chunk->markPrinted();
            $this->entityManager->flush();
        }

        return $left;
    }

    /** @return list<string> the numbers of the pièces the construction asked for and that are not printed, still tried or not */
    public function missing(DossierBuild $build): array
    {
        $numbers = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            if ($chunk->isPrinting() || $chunk->isPrintStopped()) {
                $numbers = [...$numbers, ...$this->waiting($chunk)];
            }
        }

        return $numbers;
    }

    /** @return list<string> the numbers of the pièces the chunk asks for and that are not printed */
    public function waiting(DossierBuildChunk $chunk): array
    {
        $template = $chunk->getBuild()->getTemplate();
        $operations = self::printable($chunk);

        return $this->context->within($template, function () use ($template, $operations): array {
            $numbers = [];
            foreach ($operations as $operation) {
                $entry = $this->operations->purchaseEntryOf($template, $operation);
                if (null === $entry || null === $this->pieces->findOneByEntry($entry)) {
                    $numbers[] = $operation->facts->text('number');
                }
            }

            return $numbers;
        });
    }

    /** @return list<BuildOperation> */
    private static function printable(DossierBuildChunk $chunk): array
    {
        $document = BuildDocumentReader::read($chunk->getJson());

        return array_values(array_filter(
            $document->chunk instanceof OperationsChunk ? $document->chunk->operations : [],
            static fn (BuildOperation $operation): bool => \in_array($operation->kind, [BuildOperationKind::Purchase, BuildOperationKind::PurchaseCredit, BuildOperationKind::Asset], true) && $operation->facts->bool('paper'),
        ));
    }
}
