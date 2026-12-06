<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Accounting\Fec\FecExport;
use App\Service\Accounting\Fec\Import\FecImportEntry;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Demo\DemoMissionFile;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\Sage\SageDepositPlan;
use App\Service\Regulatory\RegulatorySync;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The imitated Sage exports of step 8.9 stand on the demonstration as it is: tests/Fixtures/Sage/generer.py
 * reads source/peyra-vasseur-modele-2026.txt, which must stay the FEC Peyra exports of the installed
 * template - a change to the demonstration's first quarter fails here, and the files are generated
 * again -, and the right entries of April it writes are the answer key DemoMission records: the right
 * entry of each pièce of mission.yaml, the doublon apart. (That the generated files are the script's
 * output is checked by CI, `generer.py --check`: the php image has no Python.)
 */
final class SageDemoFilesTest extends KernelTestCase
{
    private const string SOURCE = '/Fixtures/Sage/source/peyra-vasseur-modele-2026.txt';

    public function testTheGeneratorReadsTheFecPeyraExportsOfTheTemplate(): void
    {
        self::bootKernel();
        $template = $this->template();
        $container = self::getContainer();
        $content = $container->get(DossierContext::class)->within($template, static function () use ($container, $template): string {
            $exercise = $container->get(ExerciseRepository::class)->findAt($template, new \DateTimeImmutable('2026-01-01')) ?? throw new \LogicException('The template holds 2026.');

            return $container->get(FecExport::class)->of($template, $exercise)->content;
        });

        self::assertSame((string) file_get_contents(\dirname(__DIR__, 3).self::SOURCE), $content, 'Export the template’s FEC again into '.self::SOURCE.', then run python3 -I tests/Fixtures/Sage/generer.py.');
    }

    public function testTheRightAprilIsTheAnswerKeyDemoMissionRecords(): void
    {
        self::bootKernel();
        $template = $this->template();
        $container = self::getContainer();
        $plan = DemoDossierPlan::plan();
        $codes = [];
        foreach ($plan->thirdParties as $thirdParty) {
            if (null !== $thirdParty->auxiliaryCode) {
                $codes[$thirdParty->auxiliaryCode] = [$thirdParty->code, (string) $thirdParty->account];
            }
        }
        $numbers = array_map(static fn (array $piece): string => $piece['order']->number, DemoMissionFile::read(\dirname(__DIR__, 4).'/fixtures/demo/mission.yaml')->pieces);

        $expected = $container->get(DossierContext::class)->within($template, static function () use ($container, $template, $numbers, $codes): array {
            $out = [];
            foreach ($container->get(DocumentRepository::class)->findByDossier($template) as $document) {
                if (!$document instanceof Document || !\in_array($document->getNumber(), $numbers, true) || null !== $document->getDuplicateOf()) {
                    continue;
                }
                $proposal = $container->get(PiecePreparation::class)->answerKey($document)->proposal ?? throw new \LogicException('Each pièce has its right entry.');
                $lines = [];
                foreach ($proposal->lines as $line) {
                    // The Compte cell holds an account, or a supplier's auxiliary code (« 401FAUR »).
                    [$account, $thirdParty] = isset($codes[$line->account]) ? [$codes[$line->account][1], $codes[$line->account][0]] : [$line->account, $line->thirdParty];
                    $lines[] = self::line($account, $thirdParty, $line->debit, $line->credit);
                }
                $out[(string) $document->getNumber()] = [$proposal->journal, (string) $proposal->date, self::net($lines)];
            }
            ksort($out);

            return $out;
        });

        $deposit = SageDepositPlan::of(SageFiles::fixture('sage100-vasseur-avril-juste.txt'), $plan, [], DemoDossierPlan::copy());
        self::assertInstanceOf(SageDepositPlan::class, $deposit);
        $found = [];
        foreach ($deposit->entries as $entry) {
            self::assertInstanceOf(FecImportEntry::class, $entry);
            $found[$entry->document] = [$entry->journal, $entry->date->format('Y-m-d'), self::net(array_map(static fn ($line): string => self::line($line->account, $line->thirdParty, $line->debit->cents, $line->credit->cents), $entry->lines))];
        }
        ksort($found);

        self::assertCount(5, $expected);
        self::assertSame($expected, $found);
    }

    private function template(): Dossier
    {
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        self::getContainer()->get(RegulatorySync::class)->run($at);
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);

        return $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
    }

    private static function line(string $account, string $thirdParty, int $debit, int $credit): string
    {
        return $account.'/'.$thirdParty.' '.($debit - $credit);
    }

    /**
     * Lines on the same account and third party added up (the answer key may split a charge by line of the invoice).
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function net(array $lines): array
    {
        $sums = [];
        foreach ($lines as $line) {
            [$key, $amount] = explode(' ', $line);
            $sums[$key] = ($sums[$key] ?? 0) + (int) $amount;
        }
        ksort($sums);

        return array_map(static fn (string $key, int $amount): string => $key.' '.$amount, array_keys($sums), array_values($sums));
    }
}
