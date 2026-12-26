<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Enum\Mission\MissionModule;
use App\Security\Voter\DossierRightVoter;
use App\Service\Mission\MissionModuleAccess;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What of a dossier the person's archive may hold (step 6.4, rule 2): the modules its mission opens to them, narrowed
 * by their profile's rights. A module left out leaves nothing behind - no folder, no table, no line of the
 * trail, no word in LISEZ-MOI: the archive never says that something was left out.
 */
final readonly class TakeAwayScope
{
    /** Which right reads the module, besides the mission. */
    private const array RIGHTS = [
        MissionModule::Sales->value => DossierRightVoter::SALES_READ,
        MissionModule::Purchases->value => DossierRightVoter::PURCHASES_READ,
        MissionModule::Payroll->value => DossierRightVoter::PAYROLL_READ,
        MissionModule::Tax->value => DossierRightVoter::TAX_READ,
        MissionModule::Steering->value => DossierRightVoter::ANALYTICS_READ,
    ];

    /** @param list<MissionModule> $modules */
    public function __construct(private array $modules, private bool $assets, private bool $eReporting = false)
    {
    }

    /** For the person signed in (or whose token the background work set). */
    public static function of(Dossier $dossier, MissionModuleAccess $missions, AuthorizationCheckerInterface $authorization): self
    {
        $modules = array_values(array_filter(MissionModule::cases(), static function (MissionModule $module) use ($dossier, $missions, $authorization): bool {
            $right = self::RIGHTS[$module->value] ?? null;

            return $missions->allows($dossier, $module) && (null === $right || $authorization->isGranted($right, $dossier));
        }));

        return new self(
            $modules,
            \in_array(MissionModule::Closing, $modules, true) && $authorization->isGranted(DossierRightVoter::ASSETS_READ, $dossier),
            // Its screens are among the Pièces and ask for the right on the taxes (EReportingController); it tells sales and
            // purchases, and goes with them as the trail's lines do (TakeAwayTrail).
            \in_array(MissionModule::Documents, $modules, true) && array_any($modules, static fn (MissionModule $module): bool => \in_array($module, [MissionModule::Sales, MissionModule::Purchases], true))
                && $authorization->isGranted(DossierRightVoter::TAX_READ, $dossier),
        );
    }

    /** Whether one of the modules is open. */
    public function opens(MissionModule ...$modules): bool
    {
        return array_any($modules, fn (MissionModule $module): bool => \in_array($module, $this->modules, true));
    }

    public function opensAssets(): bool
    {
        return $this->assets;
    }

    /** The e-reporting and the days of the till it reads. */
    public function opensEReporting(): bool
    {
        return $this->eReporting;
    }
}
