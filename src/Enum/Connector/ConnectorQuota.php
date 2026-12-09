<?php

declare(strict_types=1);

namespace App\Enum\Connector;

/**
 * The connector's quotas per teacher and per hour (conception § 17.7.7), each a rate limiter of the same name
 * (config/packages/framework.yaml): what a loop of calls - a conversation gone wrong, a script - hits before it fills
 * the worker or the database.
 */
enum ConnectorQuota: string
{
    /** `dossier_create`, `dossier_add`, `dossier_rewind`, `dossier_finish`: 60 an hour. */
    case BuildWrite = 'dossier_build_write';
    /** `dossier_validate` and `dossier_add` in `dryRun`: 120 an hour. */
    case BuildValidate = 'dossier_build_validate';
    /** The classes' writing tools (`distribution_create`, `mission_create`, `mission_update`, `mission_assign`, out of `dryRun`): 30 an hour. */
    case ClassWrite = 'connector_class_write';

    /** What the quota counts, in the teacher's words. */
    public function label(): string
    {
        return match ($this) {
            self::BuildWrite => 'écritures sur tes constructions (dossier_create, dossier_add, dossier_rewind, dossier_finish)',
            self::BuildValidate => 'validations de morceaux (dossier_validate, dossier_add en dryRun)',
            self::ClassWrite => 'écritures sur tes classes (distribution_create, mission_create, mission_update, mission_assign)',
        };
    }
}
