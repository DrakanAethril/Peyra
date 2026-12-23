<?php

declare(strict_types=1);

namespace App\Service\Accounting\Fec\Deposit;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountOrigin;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\JournalType;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\JournalRepository;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportEntry;
use App\Service\Accounting\Fec\Import\FecImportJournal;
use App\Service\Accounting\Fec\Import\FecImportRehearsal;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;
use App\Service\Accounting\Journal\JournalDraft;
use App\Service\Accounting\Journal\JournalSheet;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Dossier\DossierContext;
use App\Service\ThirdParty\ThirdPartyRules;
use App\Service\ThirdParty\ThirdPartySheet;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What writes a deposit made from another tool's FEC (lot 8, step 8.3; conception § 15) - a Sage
 * deposit's dossier, freshly copied from the student's copy: the accounts, journals and third parties
 * its correspondences create, through the doors of the plan (JournalSheet, ThirdPartyRules), then
 * its entries drafted and **validated** through the Ledger, Peyra numbering them. Next to the FEC
 * import of step 1.9b, which names the Ledger the same way: the mission's half (SageDeposits) never
 * does. Everything in the deposit's context; a refusal of a door is a FecDepositRefused, the caller
 * rolls back.
 */
final readonly class FecDepositWriter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AccountRepository $accounts,
        private JournalRepository $journals,
        private JournalSheet $journalSheet,
        private Ledger $ledger,
        private DossierContext $context,
    ) {
    }

    /**
     * @param list<FecImportAccount>    $accounts     to create, before what leans on them
     * @param list<FecImportJournal>    $journals     to create
     * @param list<FecImportThirdParty> $thirdParties to create
     * @param list<FecImportEntry>      $entries      to write, validated, in this order
     *
     * @return int the entries written
     *
     * @throws FecDepositRefused
     */
    public function write(Dossier $deposit, array $accounts, array $journals, array $thirdParties, array $entries, User|string $by): int
    {
        return $this->context->within($deposit, function () use ($deposit, $accounts, $journals, $thirdParties, $entries, $by): int {
            foreach ($accounts as $read) {
                if (null === $this->accounts->findOneByNumber($deposit, $read->number)) {
                    $this->entityManager->persist(new Account($deposit, $read->number, $read->label, $read->lettrable, $read->collective, AccountOrigin::Imported));
                }
            }
            $this->entityManager->flush();

            foreach ($journals as $read) {
                $journal = new JournalDraft();
                $journal->code = $read->code;
                $journal->label = $read->label;
                $journal->type = $read->type->value;
                $journal->counterpart = $read->counterpart ?? '';
                $fields = $this->journalSheet->check($journal, $deposit);
                if (null === $fields) {
                    throw new FecDepositRefused(\sprintf('Journal %s : %s', $read->code, implode(' ', $journal->errors)));
                }
                $this->journalSheet->create($deposit, $journal, $fields, $by);
                $this->entityManager->flush();
            }

            foreach ($thirdParties as $read) {
                $thirdParty = FecImportRehearsal::thirdPartyDraft($read);
                $fields = ThirdPartyRules::check(
                    $thirdParty,
                    fn (string $number): ?Account => $this->accounts->findOneByNumber($deposit, $number),
                    static fn (string $code): ?string => null,
                    static fn (string $code): ?string => null,
                );
                if (null === $fields) {
                    throw new FecDepositRefused(\sprintf('Tiers %s : %s', $read->code, implode(' ', $thirdParty->errors)));
                }
                $entity = new ThirdParty($deposit, $thirdParty->code, $fields->kind, $thirdParty->name);
                ThirdPartySheet::write($entity, $thirdParty, $fields);
                $this->entityManager->persist($entity);
            }
            $this->entityManager->flush();

            $drafted = [];
            try {
                foreach ($entries as $read) {
                    $opening = JournalType::Opening === $this->journals->findOneByCode($deposit, $read->journal)?->getType();
                    $drafted[] = $this->ledger->draft($deposit, FecImportRehearsal::entryDraft($read), $by, $opening ? EntryOrigin::Opening : EntryOrigin::Manual);
                }
                $this->ledger->validate($drafted, $by);
            } catch (EntryRefused $refused) {
                throw new FecDepositRefused(implode(' ', array_values($refused->errors)));
            }

            return \count(array_filter($drafted, static fn (Entry $entry): bool => $entry->isValidated()));
        });
    }
}
