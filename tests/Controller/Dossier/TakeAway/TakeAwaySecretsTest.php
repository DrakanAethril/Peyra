<?php

declare(strict_types=1);

namespace App\Tests\Controller\Dossier\TakeAway;

use App\Entity\Document\Document;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierMember;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Sales\TillReport;
use App\Entity\SqlLab\SqlQuery;
use App\Enum\Audit\AuditAction;
use App\Enum\Document\DocumentType;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\ClassLevel;
use App\Service\Audit\AuditTrail;
use App\Service\Document\VatLine;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\TakeAway\TakeAwayPreparation;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Shared\Money;
use App\Service\Shared\Storage\DossierFiles;
use App\Service\SqlLab\SqlResult;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use App\Tests\Support\SocialFilingFixtures;
use App\Tests\Support\TakesAway;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rule 2 of « Emporter le dossier » (lot 6, step 6.4): a student's archive holds nothing of the mission's answer
 * key nor of its existence, none of the errors the teacher slipped into the pièces, nothing of a module the mission
 * closes, no pièce that has not arrived, nothing of another dossier. Each secret is a marker written where the
 * application keeps it, then searched in **every** file of the archive prepared by the student - the pages of the PDFs, the
 * spreadsheets opened, the rows of the base and its `sqlite_master` included.
 */
final class TakeAwaySecretsTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;
    use SocialFilingFixtures;
    use TakesAway;

    public function testNothingTheMissionHidesIsInAnyFile(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->standInGotenberg($client);
        [$copy, $neighbour] = $this->classroom($client, ['accounting', 'documents']);

        $this->askForArchive($client, $copy);
        $this->prepareArchives($client);
        $files = $this->downloadArchive($client, $copy);
        $texts = self::texts($files);

        // What it does hold, so that an empty archive cannot pass.
        self::assertStringContainsString('ECRITURE-VISIBLE', $texts['base/dossier.sqlite']);
        self::assertStringContainsString('ECRITURE-VISIBLE', $texts['etats/journaux-2026.xlsx']);
        self::assertStringContainsString('ECRITURE-VISIBLE', $texts['etats/journaux-2026.pdf']);
        self::assertStringContainsString('GESTE-VISIBLE', $texts['piste-audit.xlsx']);
        self::assertStringContainsString('requete-visible', implode(' ', array_keys($files)));
        self::assertNotSame([], preg_grep('#^pieces/fa-2026-77#', array_keys($files)));

        foreach ($texts as $name => $text) {
            self::assertStringNotContainsStringIgnoringCase('SECRET', $text, $name);
            self::assertDoesNotMatchRegularExpression('/\bcorrig[ée]|\bsolution\b|erreurs? (à repérer|glissée|volontaire)|doublon|admise?s? à l.examen/iu', $text, $name);
            self::assertStringNotContainsString('DSN-2026-000009', $text, $name.' : un dépôt social, la paie fermée par la mission.');
            self::assertStringNotContainsString('prof.durand', $text, $name.' : un identifiant de compte.');
            self::assertDoesNotMatchRegularExpression('/dossiers\/\d+\//', $text, $name.' : une clé du stockage.');
        }

        // The archive's own page brings nothing else: the base to the byte, the list of the manifest's files.
        self::assertSame($files['base/dossier.sqlite'], self::carried($files['peyra/base.js']));
        self::assertStringContainsString('requete-visible', $texts['peyra/donnees.js']);
        self::assertDoesNotMatchRegularExpression('#"(ventes|paie|fec)/|bulletin|immobilisation|echeancier|GESTE-#i', $texts['peyra/donnees.js']);

        // The modules the mission closes: neither their folders, nor their tables, nor their name.
        self::assertSame([], preg_grep('#^(ventes|paie|fec)/|bilan|comptes-annuels|immobilisations|livre-de-paie|echeancier#', array_keys($files)) ?: []);
        $schema = $texts['base/dossier.sqlite'];
        foreach (['salarie', 'bulletin', 'facture', 'ligne_facture', 'immobilisation', 'mouvement_stock', 'reglement', 'article'] as $table) {
            self::assertStringNotContainsString('CREATE TABLE '.$table.' ', $schema);
            self::assertDoesNotMatchRegularExpression('/REFERENCES '.$table.'\(/', $schema);
        }
        self::assertStringContainsString('CREATE TABLE ligne_ecriture ', $schema);
        self::assertDoesNotMatchRegularExpression('/bulletin|livre de paie|factures? de vente|immobilisation|FEC\b|ferm[ée]/iu', $texts['LISEZ-MOI.txt']);
        $trail = $texts['piste-audit.xlsx'];
        self::assertStringNotContainsString('GESTE-PAIE', $trail);

        // Another dossier of the class is not hers to take.
        $client->request('GET', '/d/'.$neighbour.'/take-away');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/d/'.$neighbour.'/take-away/archive.zip');
        self::assertResponseStatusCodeSame(404);
    }

    /** A template's own inbox shows its pièces to come; its archive, which a teacher may hand to the class, does not. */
    public function testATemplateKeepsItsPiecesToCome(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->standInGotenberg($client);
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $template = $this->ledgerDossier();
        $this->pieces($template, $durand);
        $container = $client->getContainer();
        $trail = $container->get(AuditTrail::class);
        $trail->inDossier($template, AuditAction::DocumentGenerated, $durand, 'GESTE-VISIBLE', ['file' => 'fa-2026-77.pdf']);
        $trail->inDossier($template, AuditAction::DocumentGenerated, $durand, 'SECRET-GENEREE', ['file' => 'SECRET-NOM-DU-FICHIER.pdf']);
        $toCome = $container->get(EntityManagerInterface::class)->getRepository(Document::class)->findOneBy(['dossier' => $template, 'number' => 'SECRET-A-VENIR']) ?? throw new \LogicException('Made above.');
        $trail->inDossier($template, AuditAction::DocumentReadingChanged, $durand, 'SECRET-LECTURE', ['document' => $toCome->getId()]);
        $trail->inDossier($template, AuditAction::DocumentWithdrawn, $durand, 'SECRET-RETIREE', ['document' => 0]);
        $container->get(EntityManagerInterface::class)->flush();
        $id = (int) $template->getId();
        $container->get(EntityManagerInterface::class)->clear();
        $container->get(DossierContext::class)->reset();

        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $texts = self::texts($this->downloadArchive($client, $id));
        self::assertCount(2, preg_grep('#^pieces/#', array_keys($texts)) ?: []);
        self::assertStringContainsString('GESTE-VISIBLE', $texts['piste-audit.xlsx']);
        foreach ($texts as $name => $text) {
            self::assertStringNotContainsStringIgnoringCase('SECRET', $text, $name);
        }
    }

    /** A shared dossier: an archive each; taken off it, a student gets neither the one that waits nor the one prepared before. */
    public function testAMemberTakenOffASharedDossierHasNoArchiveLeft(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->standInGotenberg($client);
        $this->submitLogin($client, 'lucas.bernard');
        $lucas = $this->account($client, 'lucas.bernard') ?? throw new \LogicException('Signed in.');
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel') ?? throw new \LogicException('Signed in.');
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $shared = $this->savedDossier(DossierKind::Group, null);
        foreach ([$ines, $lucas] as $student) {
            $entityManager->persist(new DossierMember($shared, $entityManager->find(User::class, $student->getId()) ?? throw new \LogicException('Signed in.'), new \DateTimeImmutable('2026-11-27 10:00')));
        }
        $entityManager->flush();
        $id = (int) $shared->getId();
        $client->getContainer()->get(DossierContext::class)->reset();
        $entityManager->clear();

        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        self::assertStringContainsString('préparé pour Inès Morel', $this->downloadArchive($client, $id)['LISEZ-MOI.txt']);
        $this->askForArchive($client, $id);
        $this->signOut($client);
        $this->submitLogin($client, 'lucas.bernard');
        $client->request('GET', '/d/'.$id.'/take-away');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href$="archive.zip"]');
        $client->request('GET', '/d/'.$id.'/take-away/archive.zip');
        self::assertResponseStatusCodeSame(404);

        $connection = $entityManager->getConnection();
        $connection->executeStatement('DELETE FROM dossier_member WHERE dossier_id = ? AND student_id = ?', [$id, $ines->getId()]);
        $entityManager->clear();
        $this->prepareArchives($client);
        self::assertSame(['failed', TakeAwayPreparation::CLOSED], $connection->fetchNumeric('SELECT state, failure FROM dossier_take_away WHERE dossier_id = ? AND person_id = ?', [$id, $ines->getId()]));
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $client->request('GET', '/d/'.$id.'/take-away/archive.zip');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Inès's dossier and Lucas's, made from a template whose mission has a recorded answer key.
     *
     * @param list<string> $modules
     *
     * @return array{int, int} the ids of Inès's dossier and of the other one; Inès signed in
     */
    private function classroom(KernelBrowser $client, array $modules): array
    {
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel') ?? throw new \LogicException('Signed in.');
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $durand = $entityManager->find(User::class, $durand->getId()) ?? throw new \LogicException('Signed in.');
        $context = $container->get(DossierContext::class);
        $at = new \DateTimeImmutable('2026-11-28 10:00');

        $template = $this->ledgerDossier();
        $copy = $this->savedDossier(DossierKind::Student, $ines);
        $this->installPlan($copy);
        $this->prepareLedger($copy);
        $this->entry($copy, 'ACH', '2026-01-12', 'FA-77', ['607000 D 100.00', '401000/F0001 C 100.00'], true, 'ECRITURE-VISIBLE');
        $this->pieces($copy, $durand);
        $entityManager->persist(self::leaveFiling($copy, 'DSN-2026-000009'));
        // The mission closes the sales and the purchases: neither the till nor what it transmits.
        $entityManager->persist(new TillReport($copy, 'SECRET-TICKET-Z', new \DateTimeImmutable('2026-01-10'), ['B' => [new VatLine('20', Money::cents(10_000), Money::cents(2_000))]], Money::zero(), null));
        $entityManager->persist(new SqlQuery($copy, 'Requête visible', 'SELECT code FROM tiers', new SqlResult(['code'], [['F0001']]), $at));
        $trail = $container->get(AuditTrail::class);
        $trail->inDossier($copy, AuditAction::EntryDrafted, $ines, 'GESTE-VISIBLE');
        $trail->inDossier($copy, AuditAction::PayslipValidated, $durand, 'GESTE-PAIE');
        foreach ([AuditAction::DocumentErrorSlipped, AuditAction::DocumentErrorRemoved, AuditAction::DocumentProposalFixed, AuditAction::DocumentDuplicateAdded, AuditAction::DocumentDuplicateWithdrawn, AuditAction::DocumentArrivalScheduled, AuditAction::MissionAnswerKeyRecorded, AuditAction::MissionAnswerKeyReviewed, AuditAction::MissionAssessed, AuditAction::MissionChanged] as $action) {
            $trail->inDossier($copy, $action, $durand, 'SECRET-PISTE '.$action->value);
        }
        $neighbour = $this->savedDossier(DossierKind::Group, null, denomination: 'SECRET-VOISIN');
        $entityManager->flush();

        $year = new SchoolYear(new \DateTimeImmutable('2030-09-01'), new \DateTimeImmutable('2031-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 bis', ClassLevel::First, $at);
        $distribution = new Distribution($template, $durand, $class, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), $at);
        $line = DistributionCopy::forStudent($distribution, $ines);
        $line->markReady($copy, $at);
        foreach ([$year, $class, $distribution, $line] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Janvier', $durand, $at);
        $sheet->describe($mission, 'Janvier', '', $modules, $durand);
        $keys = $container->get(AnswerKeys::class);
        $answerKey = $keys->play($mission, $durand, $at);
        $context->within($answerKey, function () use ($answerKey): void {
            $this->entry($answerKey, 'ACH', '2026-01-13', 'SECRET-CORRIGE', ['607000 D 250.00', '401000/F0001 C 250.00'], true, 'SECRET-CORRIGE');
        });
        $keys->record($mission, $durand, $at);
        $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+1 week'), $durand, $at);
        $ids = [(int) $copy->getId(), (int) $neighbour->getId()];
        $entityManager->clear();
        $context->reset();

        return $ids;
    }

    /** A pièce with an error slipped in, its duplicate, and one that arrives later than the dossier's date. */
    private function pieces(Dossier $copy, User $teacher): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $files = static::getContainer()->get(DossierFiles::class);
        $first = null;
        foreach ([['FA-2026-77', $copy->getDossierDate()], ['FA-2026-77', $copy->getDossierDate()], ['SECRET-A-VENIR', $copy->getDossierDate()->modify('+1 month')]] as [$number, $day]) {
            $key = $files->storeContents((int) $copy->getId(), 'pieces', 'pdf', '%PDF-1.7 '.$number);
            $piece = new Document($copy, DocumentType::PurchaseInvoice, $key, 'SECRET-A-VENIR' === $number ? 'SECRET-NOM-DU-FICHIER.pdf' : 'fa-2026-77-secret.pdf', 'application/pdf', $day, $teacher);
            $piece->read(DocumentType::PurchaseInvoice, null, $number, new \DateTimeImmutable('2026-01-10'), null, null, [], null, null, null);
            $piece->keepAnswerKey(['reading' => ['number' => 'SECRET-BONNE-VALEUR']]);
            if (null === $first) {
                $first = $piece;
            } elseif ('FA-2026-77' === $number) {
                $piece->markDuplicateOf($first);
            }
            $entityManager->persist($piece);
        }
        $entityManager->flush();
    }
}
