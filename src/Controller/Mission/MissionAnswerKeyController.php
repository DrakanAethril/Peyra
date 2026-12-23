<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Enum\Document\DocumentState;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\Sage\SageAnswerKeyImport;
use App\Service\Payroll\Filing\SocialFilingFacts;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Mission › Corrigé (step 2.9b; design-ux.md § 3.3 « Corrigé (saisi dans le PGI en mode corrigé,
 * tolérances) »): « Jouer la mission en mode corrigé » - the teacher's copy of the template -, then
 * « Enregistrer comme corrigé » reads it; the recorded entries and pièces are shown with the
 * tolerances, saved by F10 (equivalent accounts, date window, optional lines). The mission's author
 * alone (MissionVoter): a 404 for anybody else, students included - the answer key never leaves. An answer key Peyra
 * played from Claude's gestures (step 10.16b) says so, and waits for « J'ai relu le corrigé ».
 */
#[Route('/teacher/library/missions/{id}/answer-key', requirements: ['id' => '\d+'])]
final class MissionAnswerKeyController extends AbstractController
{
    use MissionControllerTrait;

    #[Route('', name: 'app_mission_answer_key', methods: ['GET', 'POST'])]
    public function show(int $id, Request $request, MissionRepository $missions, MissionAnswerKeyRepository $answerKeys, AnswerKeys $doors, #[CurrentUser] User $me): Response
    {
        $mission = $this->tabMission($id, $missions, $request);
        $answerKey = $answerKeys->findOneByMission($mission);
        $form = $this->tolerances($answerKey);
        $errors = [];
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            $this->refuseBadToken($mission, $request);
            $form = ['equivalentAccounts' => PostValue::trimmed($request, 'equivalentAccounts'), 'dateWindow' => PostValue::trimmed($request, 'dateWindow')];
            try {
                $doors->tolerate($mission, $form['equivalentAccounts'], $form['dateWindow'], array_values(PostValue::stringsByKey($request, 'optional')), $me);
                $this->addFlash('status', 'Tolérances du corrigé enregistrées.');

                return $this->redirectToRoute('app_mission_answer_key', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MissionRefused $refused) {
                $errors = $refused->errors;
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        return $this->page($mission, $answerKey, $form, $errors, $status);
    }

    /** « Importer le corrigé depuis Sage » (step 8.8): the teacher's export written in the answer key's own dossier. */
    #[Route('/import-sage', name: 'app_mission_answer_key_sage', methods: ['POST'])]
    public function importSage(int $id, Request $request, MissionRepository $missions, MissionAnswerKeyRepository $answerKeys, SageAnswerKeyImport $import, #[CurrentUser] User $me): Response
    {
        $mission = $this->mission($id, $missions);
        if (!$mission->isOnSage()) {
            throw $this->createNotFoundException('This mission is not played on Sage.');
        }
        $this->refuseBadToken($mission, $request);
        $policy = SageDepositController::policy();
        $file = $request->files->get('file');
        $error = null;
        if (!$file instanceof UploadedFile) {
            $error = 'Choisissez le fichier exporté depuis Sage.';
        } elseif (null !== ($refusal = $policy->refusalOf($file))) {
            $error = $refusal;
        } else {
            try {
                $done = $import->import($mission, (string) file_get_contents($file->getPathname()), $file->getClientOriginalName(), $me);
                $this->addFlash('status', \sprintf(
                    'Export Sage lu : %d écriture%s ajoutée%s au dossier du corrigé, %d déjà dans le dossier de départ, %d écartée%s. Enregistrez-le comme corrigé pour qu’il serve à la correction.',
                    $done['written'],
                    $done['written'] > 1 ? 's' : '',
                    $done['written'] > 1 ? 's' : '',
                    $done['present'],
                    $done['setAside'],
                    $done['setAside'] > 1 ? 's' : '',
                ));

                return $this->redirectToRoute('app_mission_answer_key', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MissionRefused $refused) {
                $error = $refused->errors['sage'] ?? $refused->getMessage();
            }
        }
        $answerKey = $answerKeys->findOneByMission($mission);

        return $this->page($mission, $answerKey, $this->tolerances($answerKey), ['sage' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Route('/play', name: 'app_mission_answer_key_play', methods: ['POST'])]
    public function play(int $id, Request $request, MissionRepository $missions, AnswerKeys $doors, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $mission = $this->mission($id, $missions);
        $this->refuseBadToken($mission, $request);
        try {
            $copy = $doors->play($mission, $me, $clock->now());
        } catch (MissionRefused $refused) {
            $this->addFlash('status', $refused->getMessage());

            return $this->redirectToRoute('app_mission_answer_key', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('app_dossier_dashboard', ['dossier' => $copy->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/record', name: 'app_mission_answer_key_record', methods: ['POST'])]
    public function record(int $id, Request $request, MissionRepository $missions, AnswerKeys $doors, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $mission = $this->mission($id, $missions);
        $this->refuseBadToken($mission, $request);
        try {
            $answerKey = $doors->record($mission, $me, $clock->now());
            $count = \count($answerKey->getEntries());
            $this->addFlash('status', \sprintf('Corrigé enregistré : %d écriture%s attendue%s.', $count, $count > 1 ? 's' : '', $count > 1 ? 's' : ''));
        } catch (MissionRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('app_mission_answer_key', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * « J'ai relu le corrigé » (conception § 17.13.2, step 10.16b): the author read again the answer key Peyra recorded
     * from Claude's gestures; the mission may then be given.
     */
    #[Route('/review', name: 'app_mission_answer_key_review', methods: ['POST'])]
    public function review(int $id, Request $request, MissionRepository $missions, AnswerKeys $doors, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $mission = $this->mission($id, $missions);
        $this->refuseBadToken($mission, $request);
        try {
            $doors->review($mission, $me, $clock->now());
            $this->addFlash('status', 'Corrigé relu : la mission peut être donnée.');
        } catch (MissionRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('app_mission_answer_key', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** @return array{equivalentAccounts: string, dateWindow: string} */
    private function tolerances(?MissionAnswerKey $answerKey): array
    {
        return [
            'equivalentAccounts' => implode("\n", array_map(static fn (array $group): string => implode(' ', $group), $answerKey?->getEquivalentAccounts() ?? [])),
            'dateWindow' => (string) ($answerKey?->getDateWindowDays() ?? 0),
        ];
    }

    /**
     * @param array{equivalentAccounts: string, dateWindow: string} $form
     * @param array<string, string>                                 $errors
     */
    private function page(Mission $mission, ?MissionAnswerKey $answerKey, array $form, array $errors, int $status): Response
    {
        return $this->render('mission/answer_key.html.twig', [
            'mission' => $mission,
            'mission_tab' => 'answer_key',
            'answer_key' => $answerKey,
            'form' => $form,
            'errors' => $errors,
            'accept' => SageDepositController::policy()->accept(),
            'piece_states' => array_combine(array_map(static fn (DocumentState $state): string => $state->value, DocumentState::cases()), array_map(static fn (DocumentState $state): string => $state->label(), DocumentState::cases())),
            'social_filings' => array_map(static fn (array $fact): string => \sprintf('%s, dépôt du %s', SocialFilingFacts::subject($fact), FrenchFormat::date(new \DateTimeImmutable($fact['filedOn']))), $answerKey?->getSocialFilings() ?? []),
        ], new Response(status: $status));
    }
}
