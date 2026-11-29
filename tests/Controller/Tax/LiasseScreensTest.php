<?php

declare(strict_types=1);

namespace App\Tests\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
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
 * Fiscalité › Liasse fiscale through HTTP (step 3.7b): ines.morel's dossier, her books written by hand -
 * sales 100 000,00 (701000), purchases 40 000,00 (601000), a fine 500,00 (658200), a first instalment of
 * 2 000,00 paid from the bank (IS-2026-AC1). Fed from them: clients 120 000 and other receivables 8 000
 * + 2 000 = 10 000 (BX, BZ), 130 000 of assets; VAT collected 20 000 (DY), suppliers 48 500 (DX), the
 * bank overdrawn 2 000 (DU) and the result 100 000 − 40 500 = 59 500 (DI), 130 000 of liabilities.
 * Amounts print with the narrow no-break space.
 */
final class LiasseScreensTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    public function testTheReturnFedTypedJustifiedControlledAndFiled(): void
    {
        [$client, $dossier, $ines] = $this->school();

        $client->request('GET', $this->url($dossier, '/tax/liasse'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Cadre C · Récapitulation des éléments d\'imposition');
        $crawler = $client->request('GET', $this->url($dossier, '/tax/liasse/2052'));
        self::assertSame(['100000', '40000', '500'], [$crawler->filter('input[name="amount[FD]"]')->attr('value'), $crawler->filter('input[name="amount[FU]"]')->attr('value'), $crawler->filter('input[name="amount[GE]"]')->attr('value')]);
        self::assertSelectorTextContains('main', "FR Total des produits d'exploitation (I) 100\u{202F}000");
        self::assertSelectorTextContains('main', "GF Total des charges d'exploitation (II) 40\u{202F}500");
        $token = (string) $crawler->filter('#liasse-form input[name="_token"]')->attr('value');

        // At « Avertissements », the 2058-A is typed: until WA says the profit, its control fails, as a warning.
        $client->request('GET', $this->url($dossier, '/tax/liasse/controls'));
        self::assertSelectorTextContains('main', "Bilan équilibré : total de l'actif net (2050, CO - 1A) égal au total du passif (2051, EE) · refusé par le portail 130\u{202F}000 130\u{202F}000 Tenu");
        self::assertSelectorTextContains('main', "Le 2058-A reprend le résultat comptable (WA - WS) de la liasse (2053, HN) 0 59\u{202F}500");
        self::assertSelectorTextContains('main', 'En échec');

        // A case that departs from the books says why; set back to them, it is no longer typed.
        $client->request('POST', $this->url($dossier, '/tax/liasse/save'), ['_token' => $token, 'view' => '2050', 'amount' => ['BX' => '119 000', 'BY' => '0'], 'note' => ['BX' => '']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Rien n’est enregistré : un champ est à corriger.');
        $client->request('POST', $this->url($dossier, '/tax/liasse/save'), ['_token' => $token, 'view' => '2050', 'amount' => ['BX' => '119 000', 'BY' => '0'], 'note' => ['BX' => 'Avoir à établir oublié']]);
        self::assertResponseRedirects($this->url($dossier, '/tax/liasse/2050'));
        $client->request('GET', $this->url($dossier, '/tax/liasse/controls'));
        self::assertSelectorTextContains('main', "(2051, EE) · refusé par le portail 129\u{202F}000 130\u{202F}000 \u{2212}\u{00A0}1\u{202F}000 En échec");

        // « B : incohérence bloquante »: at « Bloquant » the portal's button stays closed.
        $this->level($client, $ines, AssistanceLevel::Blocking);
        $crawler = $client->request('GET', $this->url($dossier, '/tax/portal/liasse'));
        self::assertSelectorTextContains('main', 'La télédéclaration attend que la liasse tienne ses contrôles de cohérence');
        self::assertCount(0, $crawler->filter('form.px-confirmbar'));
        $client->request('POST', $this->url($dossier, '/tax/portal/liasse'), ['_token' => 'any']);
        self::assertResponseStatusCodeSame(404);
        $this->level($client, $ines, AssistanceLevel::Warnings);

        $client->request('POST', $this->url($dossier, '/tax/liasse/save'), ['_token' => $token, 'view' => '2050', 'amount' => ['BX' => '120000'], 'note' => ['BX' => 'Avoir à établir oublié']]);
        self::assertResponseRedirects($this->url($dossier, '/tax/liasse/2050'));
        $crawler = $client->request('GET', $this->url($dossier, '/tax/corporate'));
        $client->request('POST', $this->url($dossier, '/tax/corporate/save'), ['_token' => (string) $crawler->filter('#corporate-tax-form input[name="_token"]')->attr('value'), 'view' => 'result', 'amount' => ['WA' => '59500', 'WJ' => '500'], 'note' => ['WJ' => 'Amende']]);
        self::assertResponseRedirects($this->url($dossier, '/tax/corporate'));
        $client->request('GET', $this->url($dossier, '/tax/liasse/controls'));
        self::assertSelectorTextNotContains('main', 'En échec');

        // On the portal: refused while the exercise runs, then accepted and frozen.
        $crawler = $client->request('GET', $this->url($dossier, '/tax/portal/liasse'));
        self::assertSelectorTextContains('main', "Bénéfice ou perte59\u{202F}500");
        $fileToken = (string) $crawler->filter('form.px-confirmbar input[name="_token"]')->attr('value');
        $client->request('POST', $this->url($dossier, '/tax/portal/liasse'), ['_token' => $fileToken]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'LIA-E01 Exercice non clos : la liasse de l’exercice clos le 31/12/2026 se dépose à partir du 01/01/2027.');

        $this->moveTo($client, $dossier, '2027-03-15');
        $client->request('POST', $this->url($dossier, '/tax/portal/liasse'), ['_token' => $fileToken]);
        self::assertResponseRedirects($this->url($dossier, '/tax/portal/liasse/receipt'));
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Liasse reçue le 15/03/2027 et enregistrée sous le n° 2065-2027-000001.');
        // 2065: 59 500 − 0 + 500 = 60 000 of fiscal profit, 42 500 at the reduced rate.
        self::assertSelectorTextContains('main', "Bénéfice imposable au taux de 15 %42\u{202F}500");

        $crawler = $client->request('GET', $this->url($dossier, '/tax/liasse/2052'));
        self::assertCount(0, $crawler->filter('input[name="amount[FD]"]'));
        self::assertSelectorTextContains('main', 'Liasse déposée sur le portail fiscal le 15/03/2027 (accusé 2065-2027-000001)');
        $client->request('POST', $this->url($dossier, '/tax/liasse/save'), ['_token' => $token, 'view' => '2052', 'amount' => ['FD' => '1']]);
        self::assertResponseStatusCodeSame(404, 'A filed return is not changed.');
        $client->request('GET', $this->url($dossier, '/tax/portal'));
        self::assertSelectorTextContains('main', '2026 Déposée le 15/03/2027 2065-2027-000001');
    }

    /**
     * The annexed tables (step 3.7c) from the same books: no fixed asset, no provision; the 2057 lists the
     * receivables - clients 120 000, VAT 8 000, the instalment 2 000, all at one year at most - and the debts -
     * VAT collected 20 000, suppliers 48 500, the overdraft 2 000 -, both equal to the balance sheet's.
     */
    public function testTheAnnexedTablesFedFromTheBooks(): void
    {
        [$client, $dossier] = $this->school();

        $crawler = $client->request('GET', $this->url($dossier, '/tax/liasse/2057'));
        self::assertResponseIsSuccessful();
        self::assertSame(['120000', '8000', '2000', '130000', '0'], array_map(static fn (string $code): ?string => $crawler->filter('input[name="amount['.$code.']"]')->attr('value'), ['UX', 'VB', 'VM', 'VU', 'VV']));
        self::assertSame(['48500', '20000', '2000', '70500'], array_map(static fn (string $code): ?string => $crawler->filter('input[name="amount['.$code.']"]')->attr('value'), ['8B', 'VW', 'VG', 'VZ']));
        self::assertSelectorTextContains('main', "VT · VU · VV Totaux 130\u{202F}000");
        foreach (['2054', '2055', '2056'] as $view) {
            $client->request('GET', $this->url($dossier, '/tax/liasse/'.$view));
            self::assertResponseIsSuccessful();
        }
        $client->request('GET', $this->url($dossier, '/tax/liasse/2059'));
        self::assertSelectorTextContains('main', 'Néant');
        self::assertSelectorTextContains('main', '2059-D-SD Réserve spéciale des plus-values à long terme');

        $client->request('GET', $this->url($dossier, '/tax/liasse/controls'));
        self::assertSelectorTextContains('main', "Créances de l'état des échéances (2057, VT) égales aux créances brutes du bilan (2050, BB + BF + BH + BX + BZ + CH) 130\u{202F}000 130\u{202F}000 Tenu");
        self::assertSelectorTextContains('main', "(2051, EC - DW - D1) 70\u{202F}500 70\u{202F}500 Tenu");

        // A case of the annex typed apart from the books says why, like any other.
        $token = (string) $crawler->filter('#liasse-form input[name="_token"]')->attr('value');
        $client->request('POST', $this->url($dossier, '/tax/liasse/save'), ['_token' => $token, 'view' => '2057', 'amount' => ['UX' => '119000'], 'note' => ['UX' => 'Avoir à établir']]);
        self::assertResponseRedirects($this->url($dossier, '/tax/liasse/2057'));
        $client->request('GET', $this->url($dossier, '/tax/liasse/controls'));
        self::assertSelectorTextContains('main', "(2050, BB + BF + BH + BX + BZ + CH) 129\u{202F}000 130\u{202F}000 \u{2212}\u{00A0}1\u{202F}000 En échec");
    }

    public function testAtNoSafetyNetEveryCaseIsTyped(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->level($client, $ines, AssistanceLevel::None);

        $crawler = $client->request('GET', $this->url($dossier, '/tax/liasse/2052'));
        self::assertSame('', $crawler->filter('input[name="amount[FD]"]')->attr('value'));
        self::assertSelectorTextNotContains('main', 'D’où vient le montant');
        $token = (string) $crawler->filter('#liasse-form input[name="_token"]')->attr('value');
        $client->request('POST', $this->url($dossier, '/tax/liasse/save'), ['_token' => $token, 'view' => '2052', 'amount' => ['FD' => '100000', 'FU' => '−40 000']]);
        self::assertResponseRedirects($this->url($dossier, '/tax/liasse/2052'));
        $crawler = $client->request('GET', $this->url($dossier, '/tax/liasse/2052'));
        self::assertSame(['100000', '-40000'], [$crawler->filter('input[name="amount[FD]"]')->attr('value'), $crawler->filter('input[name="amount[FU]"]')->attr('value')]);
        $client->request('GET', $this->url($dossier, '/tax/liasse/controls'));
        self::assertSelectorTextContains('main', 'Contrôles non affichés');
        $crawler = $client->request('GET', $this->url($dossier, '/tax/liasse'));
        self::assertCount(1, $crawler->filter('input[name="amount[2065-normal]"]'));
    }

    private function level(KernelBrowser $client, User $user, AssistanceLevel $level): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        ($entityManager->find(User::class, $user->getId()) ?? throw new \LogicException('The student.'))->setAssistanceLevel($level);
        $entityManager->flush();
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
