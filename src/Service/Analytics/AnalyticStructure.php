<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Accounting\Account;
use App\Entity\Analytics\AnalyticAccountSetting;
use App\Entity\Analytics\AnalyticAllocation;
use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticKey;
use App\Entity\Analytics\AnalyticMovementLine;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Audit\AuditAction;
use App\Repository\Analytics\AnalyticAccountSettingRepository;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Analytics\AnalyticKeyRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Shared\Assistance\Assistance;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the analytic structure (lot 5, step 5.1; design-ux.md § 3.2, « Axes, Centres,
 * Clés de répartition »): axes, sections, keys of distribution and each account's setting (its
 * ventilation by default, « non incorporable »). Each gesture answers its faults by field - empty
 * when done -, is written to the dossier's trail and flushed here.
 *
 * Codes never change once created (the ventilations are written with them); what carries lines,
 * operations or another's text is not deleted. A key or a ventilation by default that leaves an
 * axis under 100 % is refused at assistance G and B, said at A (`notice`), let through at 0.
 */
final readonly class AnalyticStructure
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnalyticAxisRepository $axes,
        private AnalyticSectionRepository $sections,
        private AnalyticKeyRepository $keys,
        private AnalyticAccountSettingRepository $settings,
        private AnalyticAllocations $allocations,
        private AuditTrail $auditTrail,
    ) {
    }

    /** @return array<string, string> faults by field */
    public function createAxis(Dossier $dossier, string $code, string $label, User $actor): array
    {
        $code = mb_strtoupper(trim($code));
        $errors = self::codeFaults($code) + self::labelFaults($label);
        if (!isset($errors['code']) && null !== $this->axes->findOneBy(['dossier' => $dossier, 'code' => $code])) {
            $errors['code'] = \sprintf('L’axe %s existe déjà.', $code);
        }
        if ([] === $errors) {
            $this->entityManager->persist(new AnalyticAxis($dossier, $code, trim($label)));
            $this->done($dossier, $actor, \sprintf('Axe analytique %s créé', $code));
        }

        return $errors;
    }

    /** @return array<string, string> */
    public function createSection(AnalyticAxis $axis, string $code, string $label, User $actor): array
    {
        $dossier = $axis->getDossier();
        $code = mb_strtoupper(trim($code));
        $errors = self::codeFaults($code) + self::labelFaults($label);
        if (!isset($errors['code']) && $this->codeTaken($dossier, $code)) {
            $errors['code'] = \sprintf('Le code %s est déjà celui d’une section ou d’une clé.', $code);
        }
        if ([] === $errors) {
            $this->entityManager->persist(new AnalyticSection($dossier, $axis, $code, trim($label)));
            $this->done($dossier, $actor, \sprintf('Section %s créée sur l’axe %s', $code, $axis->getCode()));
        }

        return $errors;
    }

    /** @return array<string, string> */
    public function rename(AnalyticAxis|AnalyticSection $subject, string $label, User $actor): array
    {
        $errors = self::labelFaults($label);
        if ([] === $errors) {
            $subject->rename(trim($label));
            $this->done($subject->getDossier(), $actor, \sprintf('%s %s renommé « %s »', $subject instanceof AnalyticAxis ? 'Axe' : 'Section', $subject->getCode(), trim($label)));
        }

        return $errors;
    }

    /** Why the axis or the section may not be deleted, or null. */
    public function deletionRefusal(AnalyticAxis|AnalyticSection $subject): ?string
    {
        if ($subject instanceof AnalyticAxis) {
            return [] === $this->sections->findBy(['axis' => $subject], null, 1) ? null : 'Un axe qui a des sections ne se supprime pas : supprimez d’abord ses sections.';
        }
        $used = $this->entityManager->getRepository(AnalyticAllocation::class)->count(['section' => $subject])
            + $this->entityManager->getRepository(AnalyticMovementLine::class)->count(['section' => $subject]);
        if ($used > 0) {
            return 'Des lignes ou des opérations analytiques portent sur cette section : elle reste.';
        }
        $code = $subject->getCode();
        foreach ([...$this->keys->findBy(['dossier' => $subject->getDossier()]), ...$this->settings->findBy(['dossier' => $subject->getDossier()])] as $owner) {
            if (\in_array($code, self::codesOf($owner->getSpec()), true)) {
                return \sprintf('%s la nomme : changez-la d’abord.', $owner instanceof AnalyticKey ? 'La clé '.$owner->getCode() : 'La ventilation par défaut du compte '.$owner->getAccount()->getNumber());
            }
        }

        return null;
    }

    public function delete(AnalyticAxis|AnalyticSection|AnalyticKey $subject, User $actor): ?string
    {
        $refusal = $subject instanceof AnalyticKey ? null : $this->deletionRefusal($subject);
        if (null === $refusal) {
            $this->entityManager->remove($subject);
            $this->done($subject->getDossier(), $actor, \sprintf('%s %s supprimé', match (true) {
                $subject instanceof AnalyticAxis => 'Axe',
                $subject instanceof AnalyticSection => 'Section',
                default => 'Clé',
            }, $subject->getCode()));
        }

        return $refusal;
    }

    /**
     * A key created (`$key` null) or changed: its code (fixed once created), label and share-out -
     * sections of one axis only.
     *
     * @return array{errors: array<string, string>, notice: ?string}
     */
    public function saveKey(Dossier $dossier, ?AnalyticKey $key, string $code, string $label, string $spec, AssistanceLevel $level, User $actor): array
    {
        $code = null === $key ? mb_strtoupper(trim($code)) : $key->getCode();
        $errors = null === $key ? self::codeFaults($code) : [];
        $errors += self::labelFaults($label);
        if (null === $key && !isset($errors['code']) && $this->codeTaken($dossier, $code)) {
            $errors['code'] = \sprintf('Le code %s est déjà celui d’une section ou d’une clé.', $code);
        }
        $catalogue = $this->allocations->catalogue($dossier);
        $read = AnalyticSpec::resolve($spec, $catalogue->sectionAxes, $catalogue->keySpecs, false);
        $notice = null;
        if (null !== $read->error) {
            $errors['spec'] = $read->error;
        } elseif ($read->isEmpty()) {
            $errors['spec'] = 'Indiquez les sections et leurs taux, par exemple ATELIER:80 ADMINISTRATION:20.';
        } elseif (\count(AnalyticSpec::axisTotals($read->shares)) > 1) {
            $errors['spec'] = 'Une clé répartit un seul axe.';
        } else {
            $notice = $this->totalNotice($read->shares, $level, $errors);
        }
        if ([] === $errors) {
            $written = AnalyticSpec::write($read->shares);
            if (null === $key) {
                $this->entityManager->persist(new AnalyticKey($dossier, $code, trim($label), $written));
            } else {
                $key->describe(trim($label), $written);
            }
            $this->done($dossier, $actor, \sprintf('Clé %s : %s', $code, $written));
        }

        return ['errors' => $errors, 'notice' => [] === $errors ? $notice : null];
    }

    /**
     * An account's ventilation by default and its « non incorporable » mark; both left empty, the
     * setting goes.
     *
     * @return array{errors: array<string, string>, notice: ?string}
     */
    public function saveAccountSetting(Account $account, string $spec, bool $nonIncorporable, AssistanceLevel $level, User $actor): array
    {
        $dossier = $account->getDossier();
        $errors = [];
        $notice = null;
        $written = '';
        if (!\in_array($account->getClassDigit(), [6, 7], true)) {
            $errors['account'] = 'Seuls les comptes de charges (classe 6) et de produits (classe 7) se ventilent.';
        } elseif ($nonIncorporable && '' !== trim($spec)) {
            $errors['spec'] = 'Un compte non incorporable ne se ventile pas : laissez sa ventilation vide.';
        } elseif ($nonIncorporable && $this->carriesAllocations($account)) {
            $errors['nonIncorporable'] = \sprintf('Des lignes du compte %s sont déjà ventilées : il ne devient pas non incorporable.', $account->getNumber());
        } elseif ('' !== trim($spec)) {
            $catalogue = $this->allocations->catalogue($dossier);
            $read = AnalyticSpec::resolve($spec, $catalogue->sectionAxes, $catalogue->keySpecs);
            if (null !== $read->error) {
                $errors['spec'] = $read->error;
            } else {
                $notice = $this->totalNotice($read->shares, $level, $errors);
                $written = AnalyticSpec::write($read->shares);
            }
        }
        if ([] === $errors) {
            $setting = $this->settings->findOneBy(['account' => $account]);
            if ('' === $written && !$nonIncorporable) {
                if (null !== $setting) {
                    $this->entityManager->remove($setting);
                }
            } elseif (null === $setting) {
                $this->entityManager->persist(new AnalyticAccountSetting($account, $written, $nonIncorporable));
            } else {
                $setting->describe($written, $nonIncorporable);
            }
            $this->done($dossier, $actor, \sprintf('Compte %s : %s', $account->getNumber(), $nonIncorporable ? 'non incorporable' : ('' === $written ? 'sans ventilation par défaut' : 'ventilé par défaut '.$written)));
        }

        return ['errors' => $errors, 'notice' => [] === $errors ? $notice : null];
    }

    private function carriesAllocations(Account $account): bool
    {
        return (int) $this->entityManager->createQuery('SELECT COUNT(a.id) FROM '.AnalyticAllocation::class.' a JOIN a.line l WHERE l.account = :account')
            ->setParameter('account', $account)
            ->getSingleScalarResult() > 0;
    }

    /**
     * An axis under 100 %: refused at G and B (under `spec`), said at A, silent at 0.
     *
     * @param list<AnalyticShare>   $shares
     * @param array<string, string> $errors
     */
    private function totalNotice(array $shares, AssistanceLevel $level, array &$errors): ?string
    {
        $partial = AnalyticCatalogue::partialAxes($shares);
        if ([] === $partial) {
            return null;
        }
        $axis = (string) array_key_first($partial);
        $sentence = \sprintf('Le total de l’axe %s fait %s %%, pas 100 %% : le reste ne sera ventilé nulle part.', $axis, AnalyticSpec::rate($partial[$axis]));
        $assistance = Assistance::at($level);
        if ($assistance->blocks()) {
            $errors['spec'] = $sentence;

            return null;
        }

        return $assistance->runsControls() ? $sentence : null;
    }

    private function codeTaken(Dossier $dossier, string $code): bool
    {
        return null !== $this->sections->findOneBy(['dossier' => $dossier, 'code' => $code]) || null !== $this->keys->findOneBy(['dossier' => $dossier, 'code' => $code]);
    }

    /** @return list<string> */
    private static function codesOf(string $spec): array
    {
        return array_map(static fn (string $token): string => explode(':', $token)[0], preg_split('/\s+/', trim($spec), -1, \PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** @return array<string, string> */
    private static function codeFaults(string $code): array
    {
        return 1 === preg_match('/^'.AnalyticSpec::CODE_PATTERN.'$/', $code) ? [] : ['code' => 'Un code commence par une lettre, puis des lettres, des chiffres ou « _ », 20 au plus (ATELIER, BUREAU_ETUDES).'];
    }

    /** @return array<string, string> */
    private static function labelFaults(string $label): array
    {
        $label = trim($label);

        return match (true) {
            '' === $label => ['label' => 'Indiquez le libellé.'],
            mb_strlen($label) > 80 => ['label' => 'Un libellé tient en 80 caractères.'],
            default => [],
        };
    }

    private function done(Dossier $dossier, User $actor, string $summary): void
    {
        $this->auditTrail->inDossier($dossier, AuditAction::AnalyticStructureChanged, $actor, $summary, ['dossier' => $dossier->getId()]);
        $this->entityManager->flush();
    }
}
