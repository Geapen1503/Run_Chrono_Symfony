<?php

namespace App\Service;

use App\Entity\DossardRetrait;
use App\Repository\DossardRetraitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Préparation et envoi des e-mails de retrait de dossard avec QR code PNG embarqué en CID.
 */
final class RetraitMailerService
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly QrCodeRetraitService $qrCodeService,
        private readonly DossardDistributionService $distributionService,
        private readonly DossardRetraitRepository $retraitRepository,
        private readonly EntityManagerInterface $em,
        #[Autowire('%env(default:runchrono_mail_from_default:RUNCHRONO_MAIL_FROM)%')]
        private readonly string $mailFrom = 'contact@runchrono.fr',
        #[Autowire('%env(default:runchrono_mail_from_name_default:RUNCHRONO_MAIL_FROM_NAME)%')]
        private readonly string $mailFromName = 'RunChrono',
    ) {
    }

    /**
     * Construit le message TemplatedEmail prêt à l'envoi (avec QR PNG inline `cid:qrcode`).
     *
     * @param array<string, mixed> $evenement
     * @param array<string, mixed> $fiche
     */
    public function creerEmailRetrait(
        array $evenement,
        array $fiche,
        string $destinataire,
        bool $estTest = false,
    ): TemplatedEmail {
        $qrToken = (string) ($fiche['qr_token'] ?? '');
        $pngBytes = $this->qrCodeService->genererPngBytes($qrToken);
        $nomEvenement = (string) ($evenement['evenement'] ?? 'Course RunChrono');

        $sujet = sprintf(
            '%sVotre dossard #%s — %s',
            $estTest ? '[TEST] ' : '',
            $fiche['dossard'],
            $nomEvenement
        );

        // Image inline CID : fiable sur Gmail, Outlook et clients mobiles contrairement au base64/SVG
        $qrPart = (new DataPart($pngBytes, 'qrcode.png', 'image/png'))->asInline();
        $qrCid = $qrPart->getContentId();

        $email = (new TemplatedEmail())
            ->from(new Address($this->mailFrom, $this->mailFromName))
            ->to($destinataire)
            ->subject($sujet)
            ->htmlTemplate('emails/retrait_dossard.html.twig')
            ->context([
                'evenement' => $evenement,
                'fiche' => $fiche,
                'qr_cid' => 'cid:' . $qrCid,
                'url_scan' => $this->qrCodeService->buildScanUrl($qrToken),
                'url_affiche' => $this->construireUrlAffiche($evenement),
                'est_test' => $estTest,
            ])
            ->addPart($qrPart);

        return $email;
    }

    /**
     * Envoie un e-mail individuel (réel, test ou simulation).
     *
     * @param array<string, mixed> $evenement
     * @param array<string, mixed> $fiche
     * @return array{statut: 'ok'|'simulation'|'ignore'|'erreur', message: string}
     */
    public function envoyerUnitaire(
        array $evenement,
        array $fiche,
        ?string $adresseTest = null,
        bool $simulation = false,
    ): array {
        $destinataire = $adresseTest !== null ? trim($adresseTest) : (string) ($fiche['email_effectif'] ?? '');
        if ($destinataire === '' || !filter_var($destinataire, \FILTER_VALIDATE_EMAIL)) {
            return [
                'statut' => 'ignore',
                'message' => sprintf('Dossard #%s : aucune adresse e-mail valide.', $fiche['dossard']),
            ];
        }

        if ($simulation) {
            return [
                'statut' => 'simulation',
                'message' => sprintf('[Simulation] Dossard #%s → %s (%s)', $fiche['dossard'], $destinataire, $fiche['dossier_statut_label']),
            ];
        }

        try {
            $email = $this->creerEmailRetrait($evenement, $fiche, $destinataire, $adresseTest !== null);
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            return [
                'statut' => 'erreur',
                'message' => sprintf('Dossard #%s (%s) : %s', $fiche['dossard'], $destinataire, $e->getMessage()),
            ];
        }

        if ($adresseTest === null && isset($fiche['retrait_id'])) {
            $retrait = $this->retraitRepository->find((int) $fiche['retrait_id']);
            if ($retrait instanceof DossardRetrait) {
                $retrait->enregistrerEnvoiMail($destinataire);
                $this->em->flush();
            }
        }

        return [
            'statut' => 'ok',
            'message' => sprintf('Dossard #%s envoyé à %s.', $fiche['dossard'], $destinataire),
        ];
    }

    /**
     * Envoie un lot contrôlé d'e-mails pour permettre un suivi AJAX sans timeout PHP.
     *
     * @param array<string, mixed> $evenement
     * @return array{envoyes: int, simules: int, ignores: int, erreurs: int, restants: int, details: list<string>}
     */
    public function envoyerLot(
        array $evenement,
        int $limit = 20,
        bool $uniquementNonEnvoyes = true,
        bool $uniquementComplets = false,
        bool $simulation = false,
        int $offsetSimulation = 0,
    ): array {
        $limit = max(1, min(100, $limit));
        $tableau = $this->distributionService->getTableauPreparation($evenement);

        $eligibles = [];
        foreach ($tableau['participants'] as $fiche) {
            if ($fiche['email_effectif'] === null) {
                continue;
            }
            if ($uniquementNonEnvoyes && $fiche['mail_envoye_le'] !== null) {
                continue;
            }
            if ($uniquementComplets && !$fiche['dossier_complet']) {
                continue;
            }
            $eligibles[] = $fiche;
        }

        $slice = $simulation
            ? array_slice($eligibles, max(0, $offsetSimulation), $limit)
            : array_slice($eligibles, 0, $limit);

        $envoyes = 0;
        $simules = 0;
        $ignores = 0;
        $erreurs = 0;
        $details = [];

        foreach ($slice as $fiche) {
            $res = $this->envoyerUnitaire($evenement, $fiche, null, $simulation);
            $details[] = $res['message'];

            match ($res['statut']) {
                'ok' => ++$envoyes,
                'simulation' => ++$simules,
                'ignore' => ++$ignores,
                'erreur' => ++$erreurs,
            };
        }

        $restants = $simulation
            ? max(0, count($eligibles) - ($offsetSimulation + count($slice)))
            : max(0, count($eligibles) - ($envoyes + $ignores + $erreurs));

        return [
            'envoyes' => $envoyes,
            'simules' => $simules,
            'ignores' => $ignores,
            'erreurs' => $erreurs,
            'restants' => $restants,
            'total_eligibles' => count($eligibles),
            'details' => $details,
        ];
    }

    /**
     * Construit l'URL de l'affiche de l'événement (compatible champ legacy arg_2).
     *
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
