<?php

declare(strict_types=1);

namespace App\Tests\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Fiscalité › Impôt sur les sociétés through HTTP (step 3.7a): ines.morel's dossier, at the default level
 * (« Avertissements »: she types her 2058-A). Her books, written by hand: sales 100 000,00, purchases
 * 40 000,00, a fine 500,00 (658200), a first instalment of 2 000,00 (IS-2026-AC1 on 10/03). The profit
 * is 59 500, the fine reintegrated: a fiscal result of 60 000, a tax of 42 500 × 15 % + 17 500 × 25 % =
 * 6 375 + 4 375 = 10 750; on a tax of reference of 8 000, each instalment is 2 000, and the balance once
 * two are paid 10 750 − 4 000 = 6 750. Amounts print with the narrow no-break space.
 */
final class CorporateTaxScreensTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    public function testTheFiscalResultTheTaxItsInstalmentsAndItsEntry(): void
    {
        [$client, $dossier, $ines] = $this->school();

        $crawler = $client->request('GET', $this->url($dossier, '/tax/corporate'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Bénéfice comptable de l\'exercice');
        self::assertSelectorTextContains('main', "59\u{202F}500,00");
        self::assertSelectorTextContains('main', 'ne reprennent pas la comptabilité (WA, WJ)');
        $token = (string) $crawler->filter('#corporate-tax-form input[name="_token"]')->attr('value');

        $client->request('POST', $this->url($dossier, '/tax/corporate/save'), ['_token' => $token, 'view' => 'result', 'amount' => ['WA' => '59 500', 'WJ' => '500', 'WQ' => '12,50'], 'note' => ['WJ' => 'Amende de stationnement']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Rien n’est enregistré : un champ est à corriger.');
        $client->request('POST', $this->url($dossier, '/tax/corporate/save'), ['_token' => $token, 'view' => 'result', 'amount' => ['WA' => '59 500', 'WJ' => '500', 'WQ' => ''], 'note' => ['WJ' => 'Amende de stationnement']]);
        self::assertResponseRedirects($this->url($dossier, '/tax/corporate'));
        $client->followRedirect();
        self::assertSelectorTextNotContains('main', 'ne reprend pas la comptabilité');
        self::assertSelectorTextContains('main', 'XN Résultat fiscal : bénéfice 60 000');

        $client->request('GET', $this->url($dossier, '/tax/corporate/tax'));
        self::assertSelectorTextContains('main', 'Taux réduit des PME 42 500 15 % 6 375');
        self::assertSelectorTextContains('main', 'Taux normal 17 500 25 % 4 375');
        self::assertSelectorTextContains('main', 'Impôt sur les sociétés, arrondi à l’euro 10 750');
        self::assertSelectorTextContains('main', 'se propose quand la date du dossier atteint le 31/12/2026');

        $client->request('POST', $this->url($dossier, '/tax/corporate/save'), ['_token' => $token, 'view' => 'payments', 'reference_tax' => '8000', 'reference_tax_before' => '']);
        self::assertResponseRedirects($this->url($dossier, '/tax/corporate/payments'));
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Premier acompte d’IS 2026 · dernier exercice clos 15/03/2026 2 000 Faite IS-2026-AC1');
        self::assertSelectorTextContains('main', 'Deuxième acompte d’IS 2026 · dernier exercice clos 15/06/2026 2 000 À venir');
        self::assertSelectorTextContains('main', 'Solde de l’IS de l’exercice 2026 15/05/2027 8 750');

        $client->request('GET', $this->url($dossier, '/tax/portal/corporate/2026/ac2'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Le relevé se dépose à partir du 01/06/2026.');

        $this->moveTo($client, $dossier, '2026-06-10');
        $crawler = $client->request('GET', $this->url($dossier, '/tax/portal/corporate/2026/ac2'));
        self::assertSelectorTextContains('main', 'Relevé d’acompte 2571');
        $payToken = (string) $crawler->filter('form.px-confirmbar input[name="_token"]')->attr('value');
        $client->request('POST', $this->url($dossier, '/tax/portal/corporate/2026/ac2/pay'), ['_token' => $payToken]);
        self::assertResponseRedirects($this->url($dossier, '/tax/portal/corporate/2026/ac2'));
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Relevé reçu et payé le 10/06/2026');
        $client->request('POST', $this->url($dossier, '/tax/portal/corporate/2026/ac2/pay'), ['_token' => $payToken]);
        self::assertResponseStatusCodeSame(404, 'Paid once.');

        $client->request('GET', $this->url($dossier, '/tax/calendar'));
        self::assertSelectorTextContains('main', '15/06/2026 Deuxième acompte d’IS 2026 (2571) Faite');
        $client->request('GET', $this->url($dossier, '/tax/portal'));
        self::assertSelectorTextContains('main', 'Deuxième acompte d’IS 2026 (2571) Faite');

        // The exercise's last day: the tax's entry, 695000 / 444000, through the gateway.
        $this->moveTo($client, $dossier, '2026-12-31');
        $crawler = $client->request('GET', $this->url($dossier, '/tax/corporate/tax'));
        $client->request('POST', $this->url($dossier, '/tax/corporate/tax/post'), ['_token' => (string) $crawler->filter('form[action$="/tax/corporate/tax/post"] button[name="_token"]')->attr('value')]);
        self::assertResponseRedirects($this->url($dossier, '/tax/corporate/tax'));
        $client->getContainer()->get(DossierContext::class)->within($dossier, function () use ($client, $dossier): void {
            $entries = $client->getContainer()->get(EntryRepository::class)->findByDocumentReference($dossier, 'IS-2026');
            self::assertCount(1, $entries);
            self::assertSame([['695000', 1_075_000, 0], ['444000', 0, 1_075_000]], array_map(static fn ($line): array => [$line->getAccount()->getNumber(), $line->getDebit()->cents, $line->getCredit()->cents], $entries[0]->getLines()));
        });
        // The books now carry the tax: the profit typed no longer matches them, the tax is to reintegrate.
        $client->request('GET', $this->url($dossier, '/tax/corporate'));
        self::assertSelectorTextContains('main', '(WA, I7)');

        // At « Guidé », the lines Peyra reads come from the books.
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        ($entityManager->find(User::class, $ines->getId()) ?? throw new \LogicException('Inès.'))->setAssistanceLevel(AssistanceLevel::Guided);
        $entityManager->flush();
        $crawler = $client->request('GET', $this->url($dossier, '/tax/corporate'));
        self::assertCount(0, $crawler->filter('input[name="amount[WA]"]'));
        self::assertCount(1, $crawler->filter('input[name="amount[WQ]"]'));
        self::assertSelectorTextContains('main', 'XN Résultat fiscal : bénéfice 60 000');
        $client->request('GET', $this->url($dossier, '/tax/corporate/payments'));
        self::assertSelectorTextContains('main', 'Solde de l’IS de l’exercice 2026 15/05/2027 6 750');
    }

    private function moveTo(KernelBrowser $client, Dossier $dossier, string $day): void
    {
        $dossier = $client->getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $dossier->moveDate(new \DateTimeImmutable($day), new \DateTimeImmutable('2026-11-29 10:00'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /** @return array{KernelBrowser, Dossier, User} the client signed in as ines.morel, her dossier with its books, her account */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $client->getContainer()->get(SchoolClasses::class)->addTeacher($cg1, $martin, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        \assert($ines instanceof User && $year instanceof SchoolYear);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $this->installPlan($dossier);
        $this->prepareLedger($dossier);
        $this->entry($dossier, 'VTE', '2026-02-15', 'FV-0001', ['411000/C0019 D 120000.00', '701000 C 100000.00', '445710 C 20000.00']);
        $this->entry($dossier, 'ACH', '2026-02-20', 'FA-0001', ['601000 D 40000.00', '445660 D 8000.00', '401000/F0001 C 48000.00']);
        $this->entry($dossier, 'ACH', '2026-03-01', 'AMENDE-01', ['658200 D 500.00', '401000/F0001 C 500.00']);
        $this->entry($dossier, 'BQ', '2026-03-10', 'IS-2026-AC1', ['444000 D 2000.00', '512000 C 2000.00']);
        $client->getContainer()->get(DossierContext::class)->leave();

        return [$client, $dossier, $ines];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
