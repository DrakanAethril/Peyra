<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Dossier\BuildOperationKind;
use App\Repository\Document\DocumentRepository;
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
 * only when it printed nothing.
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
    ) {
    }

    /** One pass over the chunk; true when pièces are left to print, false once it is all printed (marked so). */
    public function pass(DossierBuildChunk $chunk): bool
    {
        $build = $chunk->getBuild();
        $template = $build->getTemplate();
        $operations = self::printable($chunk);

        $left = $this->context->within($template, function () use ($template, $operations, $build): bool {
            $tried = $printed = 0;
            $failure = null;
            foreach ($operations as $operation) {
                $entry = $this->operations->purchaseEntryOf($template, $operation)
                    ?? throw new \LogicException(\sprintf('The purchase %s of construction %d has its entry.', $operation->facts->text('number'), (int) $build->getId()));
                if (null !== $this->pieces->findOneByEntry($entry)) {
                    continue;
                }
                if (self::PER_PASS === $tried) {
                    return 0 === $printed && null !== $failure ? throw $failure : true;
                }
                ++$tried;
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
            if (null !== $failure) {
                return 0 === $printed ? throw $failure : true;
            }

            return false;
        });
        if (!$left) {
            $chunk->markPrinted();
            $this->entityManager->flush();
        }

        return $left;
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
