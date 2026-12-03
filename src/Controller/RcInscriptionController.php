<?php

namespace App\Controller;

use App\Form\CoureurSoloType;
use App\Form\EquipeInscriptionType;
use App\Model\CoureurSoloData;
use App\Model\EquipeInscriptionData;
use App\Model\EquipeMode;
use App\Service\DossardResolverService;
use App\Service\EvenementActifService;
use App\Service\InscriptionEquipeService;
use App\Service\InscriptionSoloService;
use App\Service\InscriptionTableRunService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gestion des inscriptions sur place et modifications à la volée (/rc/inscriptions/*).
 */
#[Route('/rc/inscriptions')]
#[IsGranted('ROLE_ADMIN')]
class RcInscriptionController extends AbstractController
{
    public function __construct(
        private readonly EvenementActifService $evenementActifService,
        private readonly InscriptionTableRunService $tableRunService,
        private readonly DossardResolverService $dossardResolver,
    ) {
    }

    #[Route('/solo', name: 'rc_inscriptions_solo', methods: ['GET', 'POST'])]
    public function solo(
        Request $request,
        InscriptionSoloService $inscriptionSoloService,
    ): Response {
        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            return $this->render('rc/inscriptions/solo.html.twig', $this->parametresVueVide());
        }

        $contexte = $this->tableRunService->getContexte($evenement);
        $dossardRecherche = $this->extraireDossardQuery($request);

        $dto = new CoureurSoloData();
        $ficheExistante = null;
        $courseDetectee = null;

        if ($dossardRecherche !== null) {
            $ficheExistante = $this->tableRunService->rechercherParDossard($evenement, $dossardRecherche);
            if ($ficheExistante !== null) {
                $dto = $inscriptionSoloService->hydraterDtoDepuisFiche($ficheExistante);
            } else {
                $dto->dossard = $dossardRecherche;
            }
            $courseDetectee = $this->dossardResolver->resoudreCoursePourDossard($evenement, $dossardRecherche);
        }

        $form = $this->createForm(CoureurSoloType::class, $dto, [
            'courses_disponibles' => $contexte['courses_noms'],
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($dto->dossard !== null && $dto->dossard > 0) {
                $ficheExistante = $this->tableRunService->rechercherParDossard($evenement, $dto->dossard);
                $courseDetectee = $this->dossardResolver->resoudreCoursePourDossard($evenement, $dto->dossard);
            }

            if ($form->isValid() && $contexte['table_run_existe']) {
                $operateur = $this->getUser()?->getUserIdentifier() ?? 'admin';
                $resultat = $inscriptionSoloService->enregistrerCoureur($evenement, $dto, $operateur);
                $this->ajouterFlashesEnregistrement($resultat);

                return $this->redirectToRoute('rc_inscriptions_solo');
            }

            if (!$contexte['table_run_existe']) {
                $this->addFlash('error', sprintf("La table '%s' est absente en base locale.", $evenement['table_run'] ?? ''));
            }
        }

        return $this->render('rc/inscriptions/solo.html.twig', [
            'evenement' => $evenement,
            'contexte' => $contexte,
            'form' => $form->createView(),
            'dossard_recherche' => $dossardRecherche,
            'fiche_existante' => $ficheExistante,
            'course_detectee' => $courseDetectee,
        ]);
    }

    #[Route('/duo', name: 'rc_inscriptions_duo', methods: ['GET', 'POST'])]
    public function duo(
        Request $request,
        InscriptionEquipeService $inscriptionEquipeService,
    ): Response {
        return $this->gererInscriptionEquipe($request, EquipeMode::Duo, $inscriptionEquipeService);
    }

    #[Route('/trio', name: 'rc_inscriptions_trio', methods: ['GET', 'POST'])]
    public function trio(
        Request $request,
        InscriptionEquipeService $inscriptionEquipeService,
    ): Response {
        return $this->gererInscriptionEquipe($request, EquipeMode::Trio, $inscriptionEquipeService);
    }

    #[Route('/lookup', name: 'rc_inscriptions_lookup', methods: ['GET'])]
    #[Route('/solo/lookup', name: 'rc_inscriptions_solo_lookup', methods: ['GET'])]
    public function lookupDossard(
        Request $request,
        InscriptionEquipeService $inscriptionEquipeService,
    ): JsonResponse {
        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            return $this->json(['error' => 'Aucun événement actif'], Response::HTTP_BAD_REQUEST);
        }

        $dossard = $this->extraireDossardQuery($request);
        if ($dossard === null) {
            return $this->json([
                'found' => false,
                'coureur' => null,
                'membres' => null,
                'course_resolue' => null,
                'hors_plage' => false,
            ]);
        }

        $coureur = $this->tableRunService->rechercherParDossard($evenement, $dossard);
        $courseResolue = $this->dossardResolver->resoudreCoursePourDossard($evenement, $dossard);
        $reglesActives = $this->dossardResolver->possedeReglesDossards($evenement);

        $mode = EquipeMode::tryFromSlug((string) $request->query->get('mode', ''));
        $membres = ($coureur !== null && $mode !== null)
            ? $inscriptionEquipeService->extraireMembresDepuisFiche($coureur, $mode)
            : null;

        return $this->json([
            'found' => $coureur !== null,
            'coureur' => $coureur,
            'membres' => $membres,
            'course_resolue' => $courseResolue,
            'hors_plage' => $reglesActives && $courseResolue === null,
        ]);
    }

    private function gererInscriptionEquipe(
        Request $request,
        EquipeMode $mode,
        InscriptionEquipeService $inscriptionEquipeService,
    ): Response {
        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            return $this->render('rc/inscriptions/equipe.html.twig', array_merge(
                $this->parametresVueVide(),
                ['mode' => $mode]
            ));
        }

        $contexte = $this->tableRunService->getContexte($evenement);
        $dossardRecherche = $this->extraireDossardQuery($request);

        $dto = EquipeInscriptionData::pourMode($mode);
        $ficheExistante = null;
        $courseDetectee = null;

        if ($dossardRecherche !== null) {
            $ficheExistante = $this->tableRunService->rechercherParDossard($evenement, $dossardRecherche);
            if ($ficheExistante !== null) {
                $dto = $inscriptionEquipeService->hydraterDtoDepuisFiche($ficheExistante, $mode);
            } else {
                $dto->dossard = $dossardRecherche;
            }
            $courseDetectee = $this->dossardResolver->resoudreCoursePourDossard($evenement, $dossardRecherche);
        }

        $form = $this->createForm(EquipeInscriptionType::class, $dto, [
            'courses_disponibles' => $contexte['courses_noms'],
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($dto->dossard !== null && $dto->dossard > 0) {
                $ficheExistante = $this->tableRunService->rechercherParDossard($evenement, $dto->dossard);
                $courseDetectee = $this->dossardResolver->resoudreCoursePourDossard($evenement, $dto->dossard);
            }

            if ($form->isValid() && $contexte['table_run_existe']) {
                $operateur = $this->getUser()?->getUserIdentifier() ?? 'admin';
                $resultat = $inscriptionEquipeService->enregistrerEquipe($evenement, $mode, $dto, $operateur);
                $this->ajouterFlashesEnregistrement($resultat, $mode);

                return $this->redirectToRoute($mode->routeName());
            }

            if (!$contexte['table_run_existe']) {
                $this->addFlash('error', sprintf("La table '%s' est absente en base locale.", $evenement['table_run'] ?? ''));
            }
        }

        return $this->render('rc/inscriptions/equipe.html.twig', [
            'mode' => $mode,
            'evenement' => $evenement,
            'contexte' => $contexte,
            'form' => $form->createView(),
            'dossard_recherche' => $dossardRecherche,
            'fiche_existante' => $ficheExistante,
            'course_detectee' => $courseDetectee,
        ]);
    }

    private function extraireDossardQuery(Request $request): ?int
    {
        $param = trim((string) $request->query->get('dossard', ''));
        if (!ctype_digit($param)) {
            return null;
        }
        $val = (int) $param;

        return $val > 0 ? $val : null;
    }

    /**
     * @param array<string, mixed> $resultat
     */
    private function ajouterFlashesEnregistrement(array $resultat, ?EquipeMode $mode = null): void
    {
        $verbe = $resultat['action'] === 'insert' ? 'ajouté' : 'mis à jour';
        if ($mode !== null) {
            $verbe = $resultat['action'] === 'insert' ? 'ajoutée' : 'mise à jour';
            $sujet = sprintf('Équipe %s — Dossard #%d (%s)', $mode->libelle(), $resultat['dossard'], $resultat['nom_prenom']);
        } else {
            $sujet = sprintf('Dossard #%d (%s)', $resultat['dossard'], $resultat['nom_prenom']);
        }

        $this->addFlash('success', sprintf(
            '%s %s sur %s (%s). Total : %d participants. Prise en compte dans les classements au prochain import DAG.',
            $sujet,
            $verbe,
            $resultat['distance'],
            $resultat['categorie'],
            $resultat['total_participants']
        ));

        if ($resultat['hors_plage']) {
            $this->addFlash('warning', sprintf(
                'Le dossard #%d est hors des plages codées pour cet événement (enregistré sur « %s »).',
                $resultat['dossard'],
                $resultat['distance']
            ));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parametresVueVide(): array
    {
        return [
            'evenement' => null,
            'contexte' => null,
            'form' => null,
            'dossard_recherche' => null,
            'fiche_existante' => null,
            'course_detectee' => null,
        ];
    }
}
