<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Demo\DemoAnalyticsFile;
use App\Service\Dossier\Demo\DemoChartFile;
use App\Service\Dossier\Demo\DemoCompanyFile;
use App\Service\Dossier\Demo\DemoThirdPartyFile;
use App\Service\Inventory\ArticleDraft;

/**
 * A chunk `societe` once read: the company, its exercises, its date and its card (DemoCompanyFile, the SIRET composed of
 * the SIREN and the NIC), the accounts it adds and its journals (DemoChartFile), its banks, its analytic structure, its
 * third parties and its articles - each in the shape `fixtures/demo/` installs.
 */
final readonly class CompanyChunk
{
    /**
     * @param list<BuildRecord>  $banks
     * @param list<ArticleDraft> $articles
     */
    public function __construct(
        public DemoCompanyFile $company,
        public DemoChartFile $chart,
        public array $banks,
        public ?DemoAnalyticsFile $analytics,
        public DemoThirdPartyFile $thirdParties,
        public array $articles,
    ) {
    }
}
