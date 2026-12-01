<?php

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests fonctionnels complets de la Commande 3 :
 * préparation admin, droits ROLE_BENEVOLE, envoi de mail avec QR code, scan et distribution sans doublon.
 */
class RcRetraitControllerTest extends WebTestCase
{
    private const ID_HTML_TEST = '20260919_Trail_Cone_dOr_Avanton';

    public function testControleAccesAnonymeBenevoleEtAdmin(): void
    {
        $client = static::createClient();

        // 1. Anonyme -> redirection login
        $client->request('GET', '/rc/retrait');
        $this->assertResponseRedirects('/login');

        $client->request('GET', '/rc/retrait/scanner');
        $this->assertResponseRedirects('/login');

        // 2. Bénévole -> /rc redirige vers /rc/retrait/scanner, mais /rc/retrait (admin) est interdit (403)
        $this->connecterUtilisateur($client, 'benevole@runchrono.local');

        $client->request('GET', '/rc');
        $this->assertResponseRedirects('/rc/retrait/scanner');

        $client->request('GET', '/rc/retrait/scanner');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h4', 'Poste bénévole');

        $client->request('GET', '/rc/retrait');
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', '/rc/participants/liste');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testWorkflowCompletPreparationMailScanEtDistribution(): void
    {
        $client = static::createClient();
        $this->connecterUtilisateur($client, 'admin@runchrono.local');

        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $maxIdAvant = (int) $db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM rc_dossard_retrait');

        try {
            // 1. Sélection de l'événement Avanton en session
            $crawlerEvt = $client->request('GET', '/rc/participants/evenement-actif');
            $tokenEvt = $crawlerEvt->filter('form[action="/rc/evenement-actif"] input[name="_token"]')->first()->attr('value');
            $client->request('POST', '/rc/evenement-actif', [
                '_token' => $tokenEvt,
                '_redirect' => '/rc/retrait',
                'id_html' => self::ID_HTML_TEST,
            ]);
            $crawlerIndex = $client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('h4.fw-bold', 'Trail du Cone d or d Avanton 2026 (86)');

            // Récupération d'un participant complet et d'un participant en litige depuis rc_dossard_retrait + table run
            $lignesTable = $crawlerIndex->filter('#tablePreparationRetrait tbody tr[data-search]');
            $this->assertGreaterThan(10, $lignesTable->count());

            $btnComplet = $crawlerIndex->filter('#tablePreparationRetrait tbody tr[data-complet="1"] .js-edit-options')->first();
            $idRetraitComplet = (int) $btnComplet->attr('data-id');
            $dossardComplet = (string) $btnComplet->attr('data-dossard');
            $this->assertGreaterThan(0, $idRetraitComplet);

            $btnIncomplet = $crawlerIndex->filter('#tablePreparationRetrait tbody tr[data-complet="0"] .js-edit-options')->first();
            $idRetraitIncomplet = (int) $btnIncomplet->attr('data-id');
            $this->assertGreaterThan(0, $idRetraitIncomplet);

            // 2. Mise à jour des repas + e-mail de surcharge sans toucher run_*
            $tokenOptions = $crawlerIndex->filter('#formEditOptions input[name="_token"]')->attr('value');
            $client->request('POST', '/rc/retrait/' . $idRetraitComplet . '/options', [
                '_token' => $tokenOptions,
                'repas_nb' => '2',
                'options_detail' => 'Course + 2 repas test',
                'email_override' => 'coureur.qr@example.fr',
            ]);
            $this->assertResponseRedirects('/rc/retrait');
            $client->followRedirect();

            // 3. Aperçu du mail & QR code
            $client->request('GET', '/rc/retrait/mail/apercu/' . $idRetraitComplet);
            $this->assertResponseIsSuccessful();
            $this->assertAnySelectorTextContains('body', '#' . $dossardComplet);
            $this->assertAnySelectorTextContains('body', 'Course + 2 repas test');

            // 4. Envoi unitaire d'e-mail avec QR inline (Mailer Assertions)
            $crawlerIndex = $client->request('GET', '/rc/retrait');
            $tokenMail = $crawlerIndex->filter('form[action="/rc/retrait/mail/test"] input[name="_token"]')->attr('value');

            $client->request('POST', '/rc/retrait/' . $idRetraitComplet . '/mail/envoyer', [
                '_token' => $tokenMail,
            ]);
            $this->assertEmailCount(1);
            $email = $this->getMailerMessage();
            $this->assertEmailAddressContains($email, 'To', 'coureur.qr@example.fr');
            $this->assertEmailHtmlBodyContains($email, '#' . $dossardComplet);
            $this->assertEmailHtmlBodyContains($email, 'Complet');
            $this->assertCount(1, $email->getAttachments());
            $this->assertResponseRedirects('/rc/retrait');

            // 5. Simulation envoi par lot JSON
            $client->request(
                'POST',
                '/rc/retrait/mail/lot',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-TOKEN' => $tokenMail],
                json_encode([
                    'limit' => 5,
                    'uniquementNonEnvoyes' => true,
                    'uniquementComplets' => false,
                    'simulation' => true,
                    'offsetSimulation' => 0,
                ], \JSON_THROW_ON_ERROR)
            );
            $this->assertResponseIsSuccessful();
            $lotJson = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertGreaterThanOrEqual(1, $lotJson['simules']);

            // 6. Connexion en tant que Bénévole et scan du QR code
            $qrToken = (string) $db->fetchOne('SELECT qr_token FROM rc_dossard_retrait WHERE id = :id', ['id' => $idRetraitComplet]);
            $this->assertNotEmpty($qrToken);

            $this->connecterUtilisateur($client, 'benevole@runchrono.local');

            $client->request('GET', '/rc/retrait/scan/' . $qrToken);
            $this->assertResponseRedirects('/rc/retrait/scanner?token=' . $qrToken);

            $crawlerScanner = $client->followRedirect();
            $this->assertResponseIsSuccessful();

            // Extraction du jeton CSRF de validation depuis le script de la page scanner
            $htmlScanner = (string) $client->getResponse()->getContent();
            $this->assertMatchesRegularExpression("/'X-CSRF-TOKEN':\s*'([^']+)'/", $htmlScanner);
            preg_match("/'X-CSRF-TOKEN':\s*'([^']+)'/", $htmlScanner, $mCsrf);
            $csrfValider = $mCsrf[1];

            // 7. Validation du retrait -> statut ok + compteur incrémenté
            $client->request(
                'POST',
                '/rc/retrait/' . $idRetraitComplet . '/valider',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-TOKEN' => $csrfValider],
                json_encode(['regulariserSurPlace' => false], \JSON_THROW_ON_ERROR)
            );
            $this->assertResponseIsSuccessful();
            $resValider = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertSame('ok', $resValider['statut']);
            $this->assertSame(1, $resValider['compteurs']['dossards_distribues']);
            $this->assertSame(2, $resValider['compteurs']['repas_distribues']);

            // 8. Double scan / double validation bloquée
            $client->request(
                'POST',
                '/rc/retrait/' . $idRetraitComplet . '/valider',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-TOKEN' => $csrfValider],
                json_encode(['regulariserSurPlace' => false], \JSON_THROW_ON_ERROR)
            );
            $this->assertResponseIsSuccessful();
            $resDoublon = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertSame('deja_retire', $resDoublon['statut']);
            $this->assertSame(1, $resDoublon['compteurs']['dossards_distribues']);

            // 9. Dossier incomplet bloqué sans régularisation, puis accepté avec régularisation
            $client->request(
                'POST',
                '/rc/retrait/' . $idRetraitIncomplet . '/valider',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-TOKEN' => $csrfValider],
                json_encode(['regulariserSurPlace' => false], \JSON_THROW_ON_ERROR)
            );
            $resIncomplet = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertSame('dossier_incomplet', $resIncomplet['statut']);

            $client->request(
                'POST',
                '/rc/retrait/' . $idRetraitIncomplet . '/valider',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-TOKEN' => $csrfValider],
                json_encode([
                    'regulariserSurPlace' => true,
                    'noteRegularisation' => 'PPS papier vérifié',
                ], \JSON_THROW_ON_ERROR)
            );
            $resReg = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertSame('ok', $resReg['statut']);
            $this->assertTrue($resReg['fiche']['est_regularise']);
            $this->assertSame(2, $resReg['compteurs']['dossards_distribues']);

            // 10. Recherche manuelle JSON sur le scanner
            $client->request('GET', '/rc/retrait/api/lookup?q=' . urlencode($dossardComplet));
            $this->assertResponseIsSuccessful();
            $resSearch = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertTrue($resSearch['found']);
            $this->assertNotEmpty($resSearch['resultats']);
        } finally {
            $db->executeStatement('DELETE FROM rc_dossard_retrait WHERE id > :maxId', ['maxId' => $maxIdAvant]);
        }
    }

    private function connecterUtilisateur(KernelBrowser $client, string $identifier): void
    {
        $userProvider = static::getContainer()->get('security.user.provider.concrete.app_users');
        $user = $userProvider->loadUserByIdentifier($identifier);
        $client->loginUser($user, 'main');
    }
}
