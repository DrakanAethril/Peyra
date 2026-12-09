<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

/**
 * A tool that removes what was installed: `destructiveHint: true` in its annotations, so claude.ai asks the teacher with
 * the warning a destructive tool carries. Only `dossier_rewind` is one - going back before a chunk takes it, and the
 * chunks after it, out of the template (the documents stay in the construction's history). The connector deletes no
 * template, construction, distribution or mission (conception § 17.7.2): that is not what this marks.
 */
interface McpDestructiveTool extends McpTool
{
}
