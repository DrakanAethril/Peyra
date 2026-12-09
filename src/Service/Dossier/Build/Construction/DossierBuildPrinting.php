<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Dossier\BuildOperationKind;
use App\Repository\Document\DocumentRepository;
use App\Service\Document\Documents;
use App\Service\Document\Generator\InvoiceGenerator;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\DossierContext;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The print pass of a construction (conception § 17.5.2, « l'impression attend »): the pièces its installed chunks ask
 * for (`paper: true` on a purchase, a supplier's credit note or a fixed asset's invoice) printed by the generator of pièces in their supplier's
 * look, arriving on their own date, posted to the entry the installation wrote - what DemoInstaller does for Vasseur's
 * January. It runs when no chunk is being installed (DossierBuildRunner), a few pièces a pass, so that it never holds the
 * next chunk back; a pièce already posted to its entry is not printed again, which is what lets the pass start over after
 * the template went back to a step point.
 *
 * A sale's PDF is not printed here: the sales screen renders a validated document's paper on demand.
 */
final readonly class DossierBuildPrinting
{
    /** Pièces printed in one pass: Gotenberg takes about half a second each. */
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
        $document = BuildDocumentReader::read($chunk->getJson());
        $operations = $document->chunk instanceof OperationsChunk ? $document->chunk->operations : [];

        $left = $this->context->within($template, function () use ($template, $operations, $build): bool {
            $printed = 0;
            foreach ($operations as $operation) {
                if (!\in_array($operation->kind, [BuildOperationKind::Purchase, BuildOperationKind::PurchaseCredit, BuildOperationKind::Asset], true) || !$operation->facts->bool('paper')) {
                    continue;
                }
                $entry = $this->operations->purchaseEntryOf($template, $operation)
                    ?? throw new \LogicException(\sprintf('The purchase %s of construction %d has its entry.', $operation->facts->text('number'), (int) $build->getId()));
                if (null !== $this->pieces->findOneByEntry($entry)) {
                    continue;
                }
                if (self::PER_PASS === $printed) {
                    return true;
                }
                $invoice = $this->operations->prepare($template, $operation);
                foreach ($this->invoices->generate($template, $invoice, $build->getAuthor()) as $piece) {
                    $this->documents->scheduleArrival($piece, $operation->date, $build->getAuthor());
                    $piece->posted($entry);
                }
                $this->entityManager->flush();
                ++$printed;
            }

            return false;
        });
        if (!$left) {
            $chunk->markPrinted();
            $this->entityManager->flush();
        }

        return $left;
    }
}
