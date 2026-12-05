<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Company;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\Period;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountOrigin;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\LegalForm;
use App\Enum\Dossier\ProfitTaxRegime;
use App\Enum\Dossier\VatRegime;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportEntry;
use App\Service\Accounting\Fec\Import\FecImportJournal;
use App\Service\Accounting\Fec\Import\FecImportRehearsal;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;
use App\Service\Accounting\Ledger\EntryRules;
use App\Service\Shared\Money;
use App\Service\ThirdParty\ThirdPartyRules;
use App\Service\ThirdParty\ThirdPartySheet;

/**
 * The student's copy rebuilt in memory from its DossierPlan - never persisted -, with what a Sage
 * deposit would create, so that a third party is asked of ThirdPartyRules and an entry of
 * EntryRules **before** anything is written: the very rules the doors apply, as FecImportRehearsal
 * does for a FEC import. A refusal comes back as the rules' own sentences.
 */
final class SageRehearsal
{
    private readonly Dossier $dossier;

    /** @var array<string, Account> by « #number » */
    private array $accounts = [];

    /** @var array<string, Journal> by code */
    private array $journals = [];

    /** @var array<string, ThirdParty> by code */
    private array $thirdParties = [];

    /** @var list<Period> */
    private array $periods = [];

    public function __construct(DossierPlan $plan)
    {
        $day = ($plan->exercises[0] ?? null)->startsOn ?? new \DateTimeImmutable('2000-01-01');
        $company = new Company('Dépôt', LegalForm::Sarl, Money::zero(), '', null, null, '', '', null, '', '', VatRegime::RealNormalMonthly, ProfitTaxRegime::CorporateRealNormal);
        $this->dossier = new Dossier(DossierKind::Template, $company, $day, null, null, $day, null);

        foreach ($plan->exercises as $read) {
            $exercise = new Exercise($this->dossier, $read->code, $read->startsOn, $read->endsOn);
            if ($read->closed) {
                $exercise->close();
            }
            foreach ($read->periods as $bounds) {
                $period = new Period($exercise, $bounds['start'], $bounds['end']);
                if ($bounds['closed']) {
                    $period->close();
                }
                $this->periods[] = $period;
            }
        }
        foreach ($plan->accounts as $read) {
            $this->accounts['#'.$read->number] = new Account($this->dossier, $read->number, $read->label, $read->lettrable, $read->collective, AccountOrigin::Reference);
        }
        foreach ($plan->journals as $read) {
            $this->journals[$read->code] = new Journal($this->dossier, $read->code, $read->label, $read->type, null === $read->counterpart ? null : $this->account($read->counterpart));
        }
        foreach ($plan->thirdParties as $read) {
            $thirdParty = new ThirdParty($this->dossier, $read->code, $read->kind, $read->name);
            $thirdParty->keepOn(null === $read->account ? null : $this->account($read->account), $read->auxiliaryCode);
            $this->thirdParties[$read->code] = $thirdParty;
        }
    }

    public function addAccount(FecImportAccount $read): void
    {
        $this->accounts['#'.$read->number] ??= new Account($this->dossier, $read->number, $read->label, $read->lettrable, $read->collective, AccountOrigin::Imported);
    }

    public function addJournal(FecImportJournal $read): void
    {
        $this->journals[$read->code] ??= new Journal($this->dossier, $read->code, $read->label, $read->type, null === $read->counterpart ? null : $this->account($read->counterpart));
    }

    /**
     * Adds the third party when ThirdPartyRules accepts it.
     *
     * @return list<string> the rules' sentences when it does not
     */
    public function addThirdParty(FecImportThirdParty $read): array
    {
        $draft = FecImportRehearsal::thirdPartyDraft($read);
        $fields = ThirdPartyRules::check(
            $draft,
            $this->account(...),
            fn (string $code): ?string => ($this->thirdParties[$code] ?? null)?->getName(),
            function (string $code): ?string {
                foreach ($this->thirdParties as $thirdParty) {
                    if ($thirdParty->getAuxiliaryCode() === $code) {
                        return $thirdParty->getName();
                    }
                }

                return null;
            },
        );
        if (null === $fields) {
            return array_values(array_unique(array_values($draft->errors)));
        }
        $thirdParty = new ThirdParty($this->dossier, $draft->code, $fields->kind, $draft->name);
        ThirdPartySheet::write($thirdParty, $draft, $fields);
        $this->thirdParties[$draft->code] = $thirdParty;

        return [];
    }

    /**
     * What EntryRules refuses of the entry, its sentences in their order; nothing when it is valid.
     *
     * @return list<string>
     */
    public function entryErrors(FecImportEntry $entry): array
    {
        $draft = FecImportRehearsal::entryDraft($entry);
        $fields = EntryRules::check(
            $draft,
            fn (string $code): ?Journal => $this->journals[$code] ?? null,
            function (\DateTimeImmutable $day): ?Period {
                foreach ($this->periods as $period) {
                    if ($day >= $period->getStartsOn() && $day <= $period->getEndsOn()) {
                        return $period;
                    }
                }

                return null;
            },
            $this->account(...),
            fn (string $code): ?ThirdParty => $this->thirdParties[$code] ?? null,
        );

        return null === $fields ? array_values(array_unique(array_values($draft->errors))) : [];
    }

    private function account(string $number): ?Account
    {
        return $this->accounts['#'.$number] ?? null;
    }
}
