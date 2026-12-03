<?php

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests fonctionnels des pages « Inscription > DUO » (/rc/inscriptions/duo) et « TRIO » (/rc/inscriptions/trio).
 */
class InscriptionEquipeTest extends WebTestCase
{
    public function testPagesEtLookupNecessitentAuthentification(): void
    {
        $client = static::createClient();

        $client->request('GET', '/rc/inscriptions/duo');
        $this->assertResponseRedirects('/login');

        $client->request('GET', '/rc/inscriptions/trio');
        $this->assertResponseRedirects('/login');

        $client->request('GET', '/rc/inscriptions/lookup?mode=duo&dossard=336');
        $this->assertResponseRedirects('/login');
    }

    public function testAfficheEtatVideSansEvenementActif(): void
    {
        $client = static::createClient();
        $this->connecterAdmin($client);

        foreach (['/rc/inscriptions/duo', '/rc/inscriptions/trio'] as $url) {
            $client->request('GET', $url);
            $this->assertResponseIsSuccessful();
            $this->assertAnySelectorTextContains('h5', "Il n'y a pas d'événement actuellement.");
            $this->assertSelectorExists('a[href="/rc/participants/evenement-actif"]');
        }
    }

    public function testCycleCompletDuoEtTrioSurEvenementActif(): void
    {
        $client = static::createClient();
        $this->connecterAdmin($client);

        // Activation de l'événement Avanton en session
        $crawlerEvt = $client->request('GET', '/rc/participants/evenement-actif');
        $tokenEvt = $crawlerEvt->filter('form[action="/rc/evenement-actif"] input[name="_token"]')->first()->attr('value');
        $client->request('POST', '/rc/evenement-actif', [
            '_token' => $tokenEvt,
            '_redirect' => '/rc/inscriptions/duo',
            'id_html' => '20260919_Trail_Cone_dOr_Avanton',
        ]);
        $this->assertResponseRedirects('/rc/inscriptions/duo');

        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $tableRun = 'run_trail_avanton_2026';
        $dossardDuo = 9997;
        $dossardTrio = 9998;

        $db->delete($tableRun, ['dossard' => (string) $dossardDuo]);
        $db->delete($tableRun, ['dossard' => (string) $dossardTrio]);

        try {
            // === PARTIE 1 : DUO ===
            $crawlerDuo = $client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('#equipeInscriptionForm');
            $this->assertCount(2, $crawlerDuo->filter('.js-membre-bloc'));

            $formDuo = $crawlerDuo->selectButton("Enregistrer l'équipe DUO")->form([
                'equipe_inscription[dossard]' => (string) $dossardDuo,
                'equipe_inscription[nomEquipe]' => 'EPA86',
                'equipe_inscription[distanceManuelle]' => 'Course 6KM',
                'equipe_inscription[membres][0][nom]' => 'Testé',
                'equipe_inscription[membres][0][prenom]' => 'Luc',
                'equipe_inscription[membres][0][sexe]' => 'H',
                'equipe_inscription[membres][0][annee]' => '1990',
                'equipe_inscription[membres][1][nom]' => 'Martin',
                'equipe_inscription[membres][1][prenom]' => 'Élodie',
                'equipe_inscription[membres][1][sexe]' => 'F',
                'equipe_inscription[membres][1][annee]' => '1993',
            ]);
            $client->submit($formDuo);
            $this->assertResponseRedirects('/rc/inscriptions/duo');

            $duoInsere = $db->fetchAssociative(
                "SELECT * FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
                ['dossard' => (string) $dossardDuo]
            );
            $this->assertIsArray($duoInsere);
            $this->assertSame('DUO TESTE LUC', $duoInsere['nom']);
            $this->assertSame('MARTIN ELODIE', $duoInsere['prenom']);
            $this->assertSame('DUO TESTE LUC MARTIN ELODIE', $duoInsere['nom_prenom']);
            $this->assertSame('X', $duoInsere['sexe']);
            $this->assertSame('1992', $duoInsere['annee']);
            $this->assertSame('ENTENTE POITIERS ATHLE 86', $duoInsere['club']);

            // Lookup JSON avec décodage des membres DUO
            $client->request('GET', '/rc/inscriptions/lookup?mode=duo&dossard='.$dossardDuo);
            $this->assertResponseIsSuccessful();
            $jsonDuo = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertTrue($jsonDuo['found']);
            $this->assertCount(2, $jsonDuo['membres']);
            $this->assertSame('TESTE', $jsonDuo['membres'][0]['nom']);
            $this->assertSame('ELODIE', $jsonDuo['membres'][1]['prenom']);

            // Modification DUO vers équipe 100% Féminine
            $crawlerDuoModif = $client->request('GET', '/rc/inscriptions/duo?dossard='.$dossardDuo);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('#etatModeBadge', 'Mode modification');

            $formDuoModif = $crawlerDuoModif->selectButton("Mettre à jour l'équipe DUO")->form([
                'equipe_inscription[dossard]' => (string) $dossardDuo,
                'equipe_inscription[nomEquipe]' => 'Les Gazelles',
                'equipe_inscription[distanceManuelle]' => 'Course 6KM',
                'equipe_inscription[membres][0][nom]' => 'Testé',
                'equipe_inscription[membres][0][prenom]' => 'Julie',
                'equipe_inscription[membres][0][sexe]' => 'F',
                'equipe_inscription[membres][0][annee]' => '1990',
                'equipe_inscription[membres][1][nom]' => 'Martin',
                'equipe_inscription[membres][1][prenom]' => 'Élodie',
                'equipe_inscription[membres][1][sexe]' => 'F',
                'equipe_inscription[membres][1][annee]' => '1994',
            ]);
            $client->submit($formDuoModif);
            $this->assertResponseRedirects('/rc/inscriptions/duo');

            $duoMaj = $db->fetchAssociative(
                "SELECT * FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
                ['dossard' => (string) $dossardDuo]
            );
            $this->assertIsArray($duoMaj);
            $this->assertSame('F', $duoMaj['sexe']);
            $this->assertSame('1992', $duoMaj['annee']);
            $this->assertSame('LES GAZELLES', $duoMaj['club']);

            // === PARTIE 2 : TRIO (avec noms longs pour vérifier la troncature SQL) ===
            $crawlerTrio = $client->request('GET', '/rc/inscriptions/trio');
            $this->assertResponseIsSuccessful();
            $this->assertCount(3, $crawlerTrio->filter('.js-membre-bloc'));

            $formTrio = $crawlerTrio->selectButton("Enregistrer l'équipe TRIO")->form([
                'equipe_inscription[dossard]' => (string) $dossardTrio,
                'equipe_inscription[nomEquipe]' => 'CA Pictave',
                'equipe_inscription[distanceManuelle]' => 'Course 6KM',
                'equipe_inscription[membres][0][nom]' => 'Jeanpierredelamontagne',
                'equipe_inscription[membres][0][prenom]' => 'Alexandrehenri',
                'equipe_inscription[membres][0][sexe]' => 'H',
                'equipe_inscription[membres][0][annee]' => '1985',
                'equipe_inscription[membres][1][nom]' => 'Vanderbiltrousseau',
                'equipe_inscription[membres][1][prenom]' => 'Marieantoinette',
                'equipe_inscription[membres][1][sexe]' => 'F',
                'equipe_inscription[membres][1][annee]' => '1990',
                'equipe_inscription[membres][2][nom]' => 'Schwarzeneggerdupuis',
                'equipe_inscription[membres][2][prenom]' => 'Christopher',
                'equipe_inscription[membres][2][sexe]' => 'H',
                'equipe_inscription[membres][2][annee]' => '1992',
            ]);
            $client->submit($formTrio);
            $this->assertResponseRedirects('/rc/inscriptions/trio');

            $trioInsere = $db->fetchAssociative(
                "SELECT * FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
                ['dossard' => (string) $dossardTrio]
            );
            $this->assertIsArray($trioInsere);
            $this->assertStringStartsWith('TRIO ', $trioInsere['nom']);
            $this->assertLessThanOrEqual(40, mb_strlen($trioInsere['nom'], 'UTF-8'));
            $this->assertLessThanOrEqual(40, mb_strlen($trioInsere['prenom'], 'UTF-8'));
            $this->assertLessThanOrEqual(80, mb_strlen($trioInsere['nom_prenom'], 'UTF-8'));
            $this->assertSame('X', $trioInsere['sexe']);
            $this->assertSame('1989', $trioInsere['annee']);
            $this->assertSame('CA PICTAVE', $trioInsere['club']);
        } finally {
            $db->delete($tableRun, ['dossard' => (string) $dossardDuo]);
            $db->delete($tableRun, ['dossard' => (string) $dossardTrio]);
        }
    }

    private function connecterAdmin(KernelBrowser $client): void
    {
        $userProvider = static::getContainer()->get('security.user.provider.concrete.app_users');
        $user = $userProvider->loadUserByIdentifier('admin@runchrono.local');
        $client->loginUser($user, 'main');
    }
}
