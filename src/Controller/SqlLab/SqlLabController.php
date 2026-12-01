<?php

declare(strict_types=1);

namespace App\Controller\SqlLab;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\SqlLab\SqlQuery;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Security\Voter\DossierRightVoter;
use App\Security\Voter\DossierVoter;
use App\Service\Shared\JsonRequestPayload;
use App\Service\SqlLab\HiddenTables;
use App\Service\SqlLab\SchemaDiagram;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use App\Service\SqlLab\TeachingSchema;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Système d'information › Requêteur SQL (lot 5, step 5.6; maquette 5, gabarit A; conception § 7):
 * the dossier's base in the teaching schema, queried **in the browser** by sql.js - the page fetches
 * the SQLite file (`database.sqlite`, the same one a student downloads) and runs every query there,
 * read-only; the server receives no query to run. « Mes requêtes » are saved with the result the
 * browser printed (SqlQueries), and one may be joined to a query task of the mission. « Schéma des
 * données » documents the tables. The tables a viewer hides on the editor's schema and diagram are a
 * cookie of this computer (HiddenTables); the full page « Schéma des données » shows them all. Read by whoever opens the dossier (DossierRouteListener asked
 * DossierVoter::VIEW); saved with DossierVoter::EDIT.
 */
#[Route('/d/{dossier}/sql', requirements: ['dossier' => '\d+'])]
final class SqlLabController extends AbstractController
{
    #[Route('', name: 'app_sql_lab', methods: ['GET'])]
    public function index(Dossier $dossier, Request $request, SqlQueryRepository $queries, SqlQueries $door): Response
    {
        return $this->editor($dossier, $request, null, $queries, $door);
    }

    #[Route('/{query}', name: 'app_sql_lab_query', requirements: ['query' => '\d+'], methods: ['GET'])]
    public function query(Dossier $dossier, int $query, Request $request, SqlQueryRepository $queries, SqlQueries $door): Response
    {
        return $this->editor($dossier, $request, $queries->find($query) ?? throw new NotFoundHttpException('No such query in this dossier.'), $queries, $door);
    }

    /** The diagram under the editor, drawn again once the viewer changed the tables shown (the cookie). */
    #[Route('/diagram', name: 'app_sql_lab_diagram', methods: ['GET'])]
    public function diagram(Dossier $dossier, Request $request): Response
    {
        $hidden = HiddenTables::fromCookie($request->cookies->getString(HiddenTables::COOKIE));

        return $this->render('sql_lab/_diagram.html.twig', [
            'dossier' => $dossier,
            'diagram' => SchemaDiagram::layout(HiddenTables::shown($hidden)),
            'in_editor' => true,
        ]);
    }

    /** Ctrl S / F10: the query, its title, the result the browser printed, the task it is joined to. */
    #[Route('/save', name: 'app_sql_lab_save', methods: ['POST'])]
    public function save(Dossier $dossier, Request $request, SqlQueryRepository $queries, SqlQueries $door, #[CurrentUser] User $me): JsonResponse
    {
        if (!$this->isGranted(DossierVoter::EDIT, $dossier) || !$this->isCsrfTokenValid('sql-lab-'.$dossier->getId(), (string) $request->headers->get('X-Peyra-Token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
        $payload = JsonRequestPayload::fromRequest($request);
        $id = $payload->int('id');
        $existing = null === $id ? null : ($queries->find($id) ?? throw new NotFoundHttpException('No such query in this dossier.'));
        $saved = $door->save($dossier, $existing, $payload->string('title'), $payload->string('sql'), $payload->object('result')->toArray(), $payload->string('task'), $me);
        if (null === $saved['query']) {
            return new JsonResponse(['errors' => $saved['errors']], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'id' => $saved['query']->getId(),
            'url' => $this->generateUrl('app_sql_lab_query', ['dossier' => $dossier->getId(), 'query' => $saved['query']->getId()]),
            'message' => \sprintf('Requête « %s » enregistrée.', $saved['query']->getTitle()),
        ]);
    }

    /**
     * The dossier's base: what the page queries, and what « Télécharger la base » saves. A table the
     * viewer's profile does not read on its screens comes empty (review 5.8): the payroll without
     * PAYROLL_READ, the invoices without SALES_READ, the fixed assets without ASSETS_READ.
     */
    #[Route('/database.sqlite', name: 'app_sql_lab_database', methods: ['GET'])]
    public function database(Dossier $dossier, SqlDatabaseFile $databases): Response
    {
        $withheld = [];
        foreach ([DossierRightVoter::PAYROLL_READ => ['salarie', 'bulletin'], DossierRightVoter::SALES_READ => ['facture', 'ligne_facture'], DossierRightVoter::ASSETS_READ => ['immobilisation']] as $right => $tables) {
            if (!$this->isGranted($right, $dossier)) {
                $withheld = [...$withheld, ...$tables];
            }
        }
        $path = $databases->write($dossier, $withheld);
        try {
            $bytes = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $response = new Response($bytes, headers: ['Content-Type' => 'application/vnd.sqlite3', 'Cache-Control' => 'no-store']);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, (new AsciiSlugger('fr'))->slug('base '.$dossier->getName())->lower()->toString().'.sqlite'));

        return $response;
    }

    /** Schéma des données: every table, column and key, and the diagram (design-ux.md § 3.2, gabarit D). */
    #[Route('/schema', name: 'app_sql_lab_schema', methods: ['GET'])]
    public function schema(Dossier $dossier): Response
    {
        return $this->render('sql_lab/schema.html.twig', [
            'dossier' => $dossier,
            'tables' => TeachingSchema::tables(),
            'diagram' => SchemaDiagram::layout(TeachingSchema::tables()),
            'in_editor' => false,
        ]);
    }

    private function editor(Dossier $dossier, Request $request, ?SqlQuery $query, SqlQueryRepository $queries, SqlQueries $door): Response
    {
        $hidden = HiddenTables::fromCookie($request->cookies->getString(HiddenTables::COOKIE));

        return $this->render('sql_lab/index.html.twig', [
            'dossier' => $dossier,
            'query' => $query,
            'saved' => $queries->findAllByTitle(),
            'tables' => TeachingSchema::tables(),
            'hidden' => $hidden,
            'diagram' => SchemaDiagram::layout(HiddenTables::shown($hidden)),
            'in_editor' => true,
            'cookie' => ['name' => HiddenTables::COOKIE, 'separator' => HiddenTables::SEPARATOR, 'path' => $this->generateUrl('app_sql_lab', ['dossier' => $dossier->getId()])],
            'tasks' => $door->queryTasks($dossier),
            'can_save' => $this->isGranted(DossierVoter::EDIT, $dossier),
        ]);
    }
}
