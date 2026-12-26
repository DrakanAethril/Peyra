<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * The reason of an end of contract as the DSN codes it (S21.G00.62.002; lot 13, § 2.2), the ones Peyra's exits lead to,
 * each read again in the cahier technique 2026.1.2 with the contracts it is allowed for.
 */
enum ContractEndCode: string
{
    case EconomicDismissal = '014';
    case OtherDismissal = '020';
    case FixedTermEnd = '031';
    case TrialEndedByEmployer = '034';
    case TrialEndedByEmployee = '035';
    case EarlyByEmployer = '036';
    case EarlyByEmployee = '037';
    case MandatoryRetirement = '038';
    case Retirement = '039';
    case ConventionalTermination = '043';
    case Resignation = '059';
    case ApprenticeshipEnd = '081';
    case EarlyByAgreement = '084';
    case SeriousMisconduct = '087';
    case GrossMisconduct = '088';
    case EarlyForSeriousMisconduct = '095';
    case EarlyForGrossMisconduct = '096';

    /** The code of an exit; null while it takes who broke the contract and nobody said it. */
    public static function of(ExitReason $reason, ?ExitGround $ground, ?ContractBreaker $breaker): ?self
    {
        return match ($reason) {
            ExitReason::Resignation => self::Resignation,
            ExitReason::PersonalDismissal => match ($ground) {
                ExitGround::SeriousMisconduct => self::SeriousMisconduct,
                ExitGround::GrossMisconduct => self::GrossMisconduct,
                default => self::OtherDismissal,
            },
            ExitReason::EconomicDismissal => self::EconomicDismissal,
            ExitReason::ConventionalTermination => self::ConventionalTermination,
            ExitReason::Retirement => self::Retirement,
            ExitReason::MandatoryRetirement => self::MandatoryRetirement,
            ExitReason::FixedTermEnd => self::FixedTermEnd,
            ExitReason::ApprenticeshipEnd => self::ApprenticeshipEnd,
            ExitReason::EarlyTermination => match (true) {
                ExitGround::SeriousMisconduct === $ground => self::EarlyForSeriousMisconduct,
                ExitGround::GrossMisconduct === $ground => self::EarlyForGrossMisconduct,
                ExitGround::EmployerInitiative === $ground, ContractBreaker::Employer === $breaker => self::EarlyByEmployer,
                ContractBreaker::Employee === $breaker => self::EarlyByEmployee,
                ContractBreaker::Both === $breaker => self::EarlyByAgreement,
                default => null,
            },
            ExitReason::TrialPeriod => match ($breaker) {
                ContractBreaker::Employer => self::TrialEndedByEmployer,
                ContractBreaker::Employee => self::TrialEndedByEmployee,
                default => null,
            },
        };
    }

    /** @return list<ContractBreaker> who may have broken the contract, when the fiche does not say it; empty when it does */
    public static function breakersToAsk(ExitReason $reason, ?ExitGround $ground): array
    {
        return match (true) {
            ExitReason::TrialPeriod === $reason => [ContractBreaker::Employer, ContractBreaker::Employee],
            ExitReason::EarlyTermination === $reason && null === $ground => ContractBreaker::cases(),
            default => [],
        };
    }

    /** Who ends the contract, null when it reaches its term. */
    public function breaker(): ?ContractBreaker
    {
        return match ($this) {
            self::FixedTermEnd, self::ApprenticeshipEnd => null,
            self::TrialEndedByEmployee, self::EarlyByEmployee, self::Retirement, self::Resignation => ContractBreaker::Employee,
            self::ConventionalTermination, self::EarlyByAgreement => ContractBreaker::Both,
            default => ContractBreaker::Employer,
        };
    }

    /** The day of the interview before a dismissal is asked for (62.005, CCH-12). */
    public function needsInterview(): bool
    {
        return \in_array($this, [self::EconomicDismissal, self::OtherDismissal, self::SeriousMisconduct, self::GrossMisconduct], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::EconomicDismissal => 'Licenciement pour motif économique',
            self::OtherDismissal => 'Licenciement pour autre motif',
            self::FixedTermEnd => 'Fin de contrat à durée déterminée',
            self::TrialEndedByEmployer => 'Fin de période d’essai à l’initiative de l’employeur',
            self::TrialEndedByEmployee => 'Fin de période d’essai à l’initiative du salarié',
            self::EarlyByEmployer => 'Rupture anticipée à l’initiative de l’employeur',
            self::EarlyByEmployee => 'Rupture anticipée à l’initiative du salarié',
            self::MandatoryRetirement => 'Mise à la retraite par l’employeur',
            self::Retirement => 'Départ à la retraite à l’initiative du salarié',
            self::ConventionalTermination => 'Rupture conventionnelle',
            self::Resignation => 'Démission',
            self::ApprenticeshipEnd => 'Fin de contrat d’apprentissage',
            self::EarlyByAgreement => 'Rupture anticipée d’un commun accord',
            self::SeriousMisconduct => 'Licenciement pour faute grave',
            self::GrossMisconduct => 'Licenciement pour faute lourde',
            self::EarlyForSeriousMisconduct => 'Rupture anticipée pour faute grave',
            self::EarlyForGrossMisconduct => 'Rupture anticipée pour faute lourde',
        };
    }
}
