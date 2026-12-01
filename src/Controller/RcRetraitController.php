<?php

namespace App\Controller;

use App\Entity\DossardRetrait;
use App\Model\RetraitMailLotPayload;
use App\Model\RetraitValidationPayload;
use App\Repository\DossardRetraitRepository;
use App\Service\DossardDistributionService;
use App\Service\EvenementActifService;
use App\Service\ImportDossierOptionsService;
use App\Service\QrCodeRetraitService;
use App\Service\RetraitMailerService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Distribution des dossards, vérification par QR code et envoi des e-mails de retrait (Commande 3).
 */
#[Route('/rc/retrait')]
class RcRetraitController extends AbstractController
{
    private const SESSION_SCANNER_EVENT_KEY = 'rc_scanner_event_id';

    public function __construct(
        private readonly EvenementActifService $evenementActifService,
        private readonly DossardDistributionService $distributionService,
        private readonly QrCodeRetraitService $qrCodeService,
        private readonly RetraitMailerService $mailerService,
        private readonly ImportDossierOptionsService $importService,
        private readonly DossardRetraitRepository $retraitRepository,
    ) {
    }

    // =========================================================================
    // CONSOLE ADMIN : PRÉPARATION, IMPORT OPTIONS & CAMPAGNE E-MAILS
    // =========================================================================

    #[Route('', name: 'rc_retrait_index', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function index(): Response
    {
        $evenement = $this->evenementActifService->getEvenementActif();
        $donnees = $evenement !== null ? $this->distributionService->getTableauPreparation($evenement) : null;

        return $this->render('rc/retrait/index.html.twig', [
            'evenement' => $evenement,
            'donnees' => $donnees,
        ]);
    }

    #[Route('/synchroniser', name: 'rc_retrait_sync', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function synchroniser(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('rc_retrait_sync', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            $this->addFlash('warning', 'Aucun événement actif sélectionné.');

            return $this->redirectToRoute('rc_retrait_index');
        }

        $res = $this->distributionService->synchroniserEvenement($evenement);
        if (!$res['table_run_existe']) {
            $this->addFlash('error', "La table d'inscriptions de l'événement actif est introuvable.");
        } else {
            $this->addFlash('success', sprintf(
                'Synchronisation terminée : %d fiche(s) créée(s) sur %d participant(s).',
                $res['crees'],
                $res['total']
            ));
        }

        return $this->redirectToRoute('rc_retrait_index');
    }

    #[Route('/import-csv', name: 'rc_retrait_import_csv', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function importCsv(Request $request): Response
    {
        $evenement = $this->evenementActifService->getEvenementActif();
        $rapport = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rc_retrait_import_csv', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            if ($evenement === null) {
                $this->addFlash('error', 'Sélectionnez un événement actif avant d’importer un fichier CSV.');

                return $this->redirectToRoute('rc_retrait_import_csv');
            }

            /** @var UploadedFile|null $fichier */
            $fichier = $request->files->get('fichier_csv');
            if (!$fichier instanceof UploadedFile || !$fichier->isValid()) {
                $this->addFlash('error', 'Veuillez sélectionner un fichier CSV valide.');

                return $this->redirectToRoute('rc_retrait_import_csv');
            }

            $majPps = $request->request->getBoolean('maj_pps', true);
            $colonneRepas = trim((string) $request->request->get('colonne_repas', ''));

            try {
                $rapport = $this->importService->importerCsv(
                    $evenement,
                    $fichier->getPathname(),
                    $majPps,
                    $colonneRepas !== '' ? $colonneRepas : null
                );
                $this->addFlash('success', sprintf(
                    'Import terminé : %d participant(s) apparié(s), %d avec repas (%d repas au total).',
                    $rapport['apparies'],
                    $rapport['avec_repas'],
                    $rapport['total_repas']
                ));
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('rc/retrait/import_csv.html.twig', [
            'evenement' => $evenement,
            'rapport' => $rapport,
        ]);
    }

    #[Route('/{id<\d+>}/options', name: 'rc_retrait_update_options', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function updateOptions(int $id, Request $request): Response
    {
        $retrait = $this->retraitRepository->find($id);
        if ($retrait === null) {
            throw $this->createNotFoundException('Fiche retrait introuvable.');
        }

        $token = (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-TOKEN', ''));
        if (!$this->isCsrfTokenValid('rc_retrait_options', $token)) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $repasNb = max(0, (int) $request->request->get('repas_nb', 0));
        $optionsDetail = trim((string) $request->request->get('options_detail', ''));
        $emailOverride = trim((string) $request->request->get('email_override', ''));

        if ($emailOverride !== '' && !filter_var($emailOverride, \FILTER_VALIDATE_EMAIL)) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['ok' => false, 'message' => "L'adresse e-mail saisie est invalide."], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', "L'adresse e-mail saisie est invalide.");

            return $this->redirectToRoute('rc_retrait_index');
        }

        $this->distributionService->mettreAJourOptions(
            $retrait,
            $repasNb,
            $optionsDetail !== '' ? $optionsDetail : null,
            $emailOverride !== '' ? $emailOverride : null,
        );

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'ok' => true,
                'repas_nb' => $retrait->getRepasNb(),
                'options_detail' => $retrait->getOptionsDetail(),
                'email_override' => $retrait->getEmailOverride(),
            ]);
        }

        $this->addFlash('success', sprintf('Options du dossard #%s mises à jour.', $retrait->getDossard()));

        return $this->redirectToRoute('rc_retrait_index');
    }

    #[Route('/mail/apercu/{id<\d+>?}', name: 'rc_retrait_mail_apercu', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function apercuMail(?int $id = null): Response
    {
        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            $this->addFlash('warning', 'Sélectionnez un événement actif pour afficher un aperçu.');

            return $this->redirectToRoute('rc_retrait_index');
        }

        $fiche = null;
        if ($id !== null) {
            $bundle = $this->distributionService->resoudreParRetraitId($id);
            $fiche = $bundle['fiche'] ?? null;
        }

        if ($fiche === null) {
            $tableau = $this->distributionService->getTableauPreparation($evenement);
            $fiche = $tableau['participants'][0] ?? null;
        }

        if ($fiche === null) {
            $this->addFlash('warning', 'Aucun participant disponible pour générer un aperçu.');

            return $this->redirectToRoute('rc_retrait_index');
        }

        $qrToken = (string) ($fiche['qr_token'] ?? '');

        return $this->render('rc/retrait/mail_apercu.html.twig', [
            'evenement' => $evenement,
            'fiche' => $fiche,
            'qr_data_uri' => $this->qrCodeService->genererDataUri($qrToken),
            'url_scan' => $this->qrCodeService->buildScanUrl($qrToken),
            'url_affiche' => $this->construireUrlAffiche($evenement),
        ]);
    }

    #[Route('/mail/test', name: 'rc_retrait_mail_test', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function envoyerMailTest(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('rc_retrait_mail', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            $this->addFlash('error', 'Aucun événement actif.');

            return $this->redirectToRoute('rc_retrait_index');
        }

        $adresseTest = trim((string) $request->request->get('adresse_test', ''));
        if (!filter_var($adresseTest, \FILTER_VALIDATE_EMAIL)) {
            $this->addFlash('error', "Veuillez indiquer une adresse e-mail de test valide.");

            return $this->redirectToRoute('rc_retrait_index');
        }

        $tableau = $this->distributionService->getTableauPreparation($evenement);
        $fiche = $tableau['participants'][0] ?? null;
        if ($fiche === null) {
            $this->addFlash('error', 'Aucun participant dans cet événement pour constituer le mail de test.');

            return $this->redirectToRoute('rc_retrait_index');
        }

        $res = $this->mailerService->envoyerUnitaire($evenement, $fiche, $adresseTest, false);
        if ($res['statut'] === 'ok') {
            $this->addFlash('success', sprintf('Mail de test envoyé à %s (modèle du dossard #%s).', $adresseTest, $fiche['dossard']));
        } else {
            $this->addFlash('error', $res['message']);
        }

        return $this->redirectToRoute('rc_retrait_index');
    }

    #[Route('/mail/lot', name: 'rc_retrait_mail_lot', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function envoyerMailLot(
        Request $request,
        #[MapRequestPayload] RetraitMailLotPayload $payload,
    ): JsonResponse {
        $csrfToken = (string) $request->headers->get('X-CSRF-TOKEN', '');
        if (!$this->isCsrfTokenValid('rc_retrait_mail', $csrfToken)) {
            return $this->json(['error' => 'Jeton CSRF invalide.'], Response::HTTP_FORBIDDEN);
        }

        $evenement = $this->evenementActifService->getEvenementActif();
        if ($evenement === null) {
            return $this->json(['error' => 'Aucun événement actif.'], Response::HTTP_BAD_REQUEST);
        }

        $resultat = $this->mailerService->envoyerLot(
            $evenement,
            $payload->limit,
            $payload->uniquementNonEnvoyes,
            $payload->uniquementComplets,
            $payload->simulation,
            $payload->offsetSimulation,
        );

        return $this->json($resultat);
    }

    #[Route('/{id<\d+>}/mail/envoyer', name: 'rc_retrait_mail_unitaire', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function envoyerMailUnitaire(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('rc_retrait_mail', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $bundle = $this->distributionService->resoudreParRetraitId($id);
        if ($bundle === null) {
            $this->addFlash('error', 'Participant introuvable.');

            return $this->redirectToRoute('rc_retrait_index');
        }

        $res = $this->mailerService->envoyerUnitaire($bundle['evenement'], $bundle['fiche']);
        $flashType = $res['statut'] === 'ok' ? 'success' : ($res['statut'] === 'ignore' ? 'warning' : 'error');
        $this->addFlash($flashType, $res['message']);

        return $this->redirectToRoute('rc_retrait_index');
    }

    #[Route('/{id<\d+>}/annuler', name: 'rc_retrait_annuler', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function annuler(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('rc_retrait_annuler', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $retrait = $this->retraitRepository->find($id);
        if ($retrait instanceof DossardRetrait) {
            $this->distributionService->annulerRetrait($retrait);
            $this->addFlash('info', sprintf('Retrait du dossard #%s annulé.', $retrait->getDossard()));
        }

        return $this->redirectToRoute('rc_retrait_index');
    }

    // =========================================================================
    // POSTE MOBILE BÉNÉVOLE : SCAN QR CODE, LOOKUP & VALIDATION
    // =========================================================================

    #[Route('/scanner', name: 'rc_retrait_scanner', methods: ['GET'])]
    #[IsGranted('ROLE_BENEVOLE')]
    public function scanner(Request $request): Response
    {
        $tokenParam = trim((string) $request->query->get('token', ''));
        $bundleInitial = null;

        if ($tokenParam !== '') {
            // Déjà incrémenté par /scan/{token} si arrivé par redirection ; sinon simple lecture d'affichage
            $bundleInitial = $this->distributionService->resoudreParQrToken($tokenParam, false);
            if ($bundleInitial === null) {
                $this->addFlash('error', 'QR code inconnu ou expiré.');
            } else {
                $this->memoriserEvenementScanner($request, (string) $bundleInitial['evenement']['id_html']);
            }
        }

        $evenement = $bundleInitial['evenement'] ?? $this->resoudreEvenementScanner($request);
        $compteurs = $bundleInitial['compteurs']
            ?? ($evenement !== null ? $this->distributionService->getCompteursRapides($evenement) : null);

        return $this->render('rc/retrait/scanner.html.twig', [
            'evenement' => $evenement,
            'evenements_selectionnables' => $this->evenementActifService->getEvenementsSelectionnables(50),
            'compteurs' => $compteurs,
            'fiche_initiale' => $bundleInitial['fiche'] ?? null,
        ]);
    }

    #[Route('/scanner/evenement', name: 'rc_retrait_scanner_evenement', methods: ['POST'])]
    #[IsGranted('ROLE_BENEVOLE')]
    public function definirEvenementScanner(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('rc_scanner_event', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $idHtml = trim((string) $request->request->get('id_html', ''));
        $event = $this->evenementActifService->trouverEvenementParId($idHtml);
        if ($event === null) {
            $this->addFlash('error', "L'événement sélectionné est introuvable.");
        } else {
            $this->memoriserEvenementScanner($request, $idHtml);
        }

        return $this->redirectToRoute('rc_retrait_scanner');
    }

    #[Route('/scan/{token<[A-Za-z0-9_-]+>}', name: 'rc_retrait_scan_token', methods: ['GET'])]
    #[IsGranted('ROLE_BENEVOLE')]
    public function scanDirectUrl(string $token, Request $request): Response
    {
        $bundle = $this->distributionService->resoudreParQrToken($token, true);
        if ($bundle === null) {
            $this->addFlash('error', 'QR code invalide ou participant introuvable.');

            return $this->redirectToRoute('rc_retrait_scanner');
        }

        $this->memoriserEvenementScanner($request, (string) $bundle['evenement']['id_html']);

        return $this->redirectToRoute('rc_retrait_scanner', ['token' => $token]);
    }

    #[Route('/api/lookup', name: 'rc_retrait_api_lookup', methods: ['GET'])]
    #[IsGranted('ROLE_BENEVOLE')]
    public function apiLookup(Request $request): JsonResponse
    {
        $rawToken = trim((string) $request->query->get('token', ''));
        if ($rawToken !== '') {
            $token = $this->extraireTokenDepuisTexteScanne($rawToken);
            $bundle = $this->distributionService->resoudreParQrToken($token, true);
            if ($bundle === null) {
                return $this->json([
                    'found' => false,
                    'message' => 'QR code non reconnu pour aucune course.',
                ], Response::HTTP_NOT_FOUND);
            }

            $this->memoriserEvenementScanner($request, (string) $bundle['evenement']['id_html']);

            return $this->json([
                'found' => true,
                'mode' => 'qr',
                'evenement' => [
                    'id_html' => $bundle['evenement']['id_html'],
                    'evenement' => $bundle['evenement']['evenement'],
                ],
                'fiche' => $bundle['fiche'],
                'compteurs' => $bundle['compteurs'],
            ]);
        }

        $terme = trim((string) $request->query->get('q', ''));
        $evenement = $this->resoudreEvenementScanner($request);
        if ($evenement === null) {
            return $this->json([
                'found' => false,
                'message' => 'Sélectionnez d’abord un événement pour la recherche manuelle.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $resultats = $this->distributionService->rechercherParticipants($evenement, $terme);

        return $this->json([
            'found' => $resultats !== [],
            'mode' => 'search',
            'resultats' => $resultats,
            'compteurs' => $this->distributionService->getCompteursRapides($evenement),
        ]);
    }

    #[Route('/{id<\d+>}/valider', name: 'rc_retrait_valider', methods: ['POST'])]
    #[IsGranted('ROLE_BENEVOLE')]
    public function valider(
        int $id,
        Request $request,
        #[MapRequestPayload] RetraitValidationPayload $payload,
    ): JsonResponse {
        $csrfToken = (string) $request->headers->get('X-CSRF-TOKEN', '');
        if (!$this->isCsrfTokenValid('rc_retrait_valider', $csrfToken)) {
            return $this->json(['statut' => 'erreur', 'message' => 'Jeton CSRF invalide.'], Response::HTTP_FORBIDDEN);
        }

        $operateur = $this->getUser()?->getUserIdentifier() ?? 'benevole';
        $resultat = $this->distributionService->validerRetrait(
            $id,
            $operateur,
            $payload->regulariserSurPlace,
            $payload->noteRegularisation,
        );

        $code = match ($resultat['statut']) {
            'introuvable' => Response::HTTP_NOT_FOUND,
            default => Response::HTTP_OK,
        };

        return $this->json($resultat, $code);
    }

    /**
     * Extrait le jeton depuis une URL complète scannée par la caméra (ex. https://.../rc/retrait/scan/<token>)
     * ou retourne la valeur brute si un jeton nu est passé.
     */
    private function extraireTokenDepuisTexteScanne(string $texte): string
    {
        if (preg_match('~/rc/retrait/scan/([A-Za-z0-9_-]+)~', $texte, $m)) {
            return $m[1];
        }

        return $texte;
    }

    /**
     * Résout l'événement utilisé par le poste bénévole :
     * priorité à la session scanner locale, sinon événement actif admin.
     *
     * @return array<string, mixed>|null
     */
    private function resoudreEvenementScanner(Request $request): ?array
    {
        if ($request->hasSession()) {
            $idScanner = trim((string) $request->getSession()->get(self::SESSION_SCANNER_EVENT_KEY, ''));
            if ($idScanner !== '') {
                $evt = $this->evenementActifService->trouverEvenementParId($idScanner);
                if ($evt !== null) {
                    return $evt;
                }
            }
        }

        return $this->evenementActifService->getEvenementActif();
    }

    private function memoriserEvenementScanner(Request $request, string $idHtml): void
    {
        if ($request->hasSession() && trim($idHtml) !== '') {
            $request->getSession()->set(self::SESSION_SCANNER_EVENT_KEY, trim($idHtml));
        }
    }

    /**
     * @param array<string, mixed> $evenement
     */
    private function construireUrlAffiche(array $evenement): ?string
    {
        $arg2 = trim((string) ($evenement['arg_2'] ?? ''));
        if ($arg2 === '') {
            return null;
        }
        if (str_starts_with($arg2, 'http://') || str_starts_with($arg2, 'https://')) {
            return $arg2;
        }

        return 'https://www.runchrono.fr/load_images/' . rawurlencode(basename($arg2));
    }
}
