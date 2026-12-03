<?php

namespace App\Tests\Service;

use App\Edition\Service\EditionCatalogReader;
use App\Edition\Service\LegacyPaths;
use App\Model\EquipeMode;
use App\Model\MembreEquipeData;
use App\Service\CategorieFfaCalculator;
use App\Service\ClubNormalizer;
use App\Service\DossardResolverService;
use App\Service\InscriptionEquipeService;
use App\Service\InscriptionTableRunService;
use App\Service\ParticipantsService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class InscriptionEquipeUnitTest extends TestCase
{
    private InscriptionEquipeService $service;

    protected function setUp(): void
    {
        $db = $this->createStub(Connection::class);
        $participantsService = new ParticipantsService($db);
        $paths = new LegacyPaths(sys_get_temp_dir(), sys_get_temp_dir(), 'courses');
        $dossardResolver = new DossardResolverService(new EditionCatalogReader($db, $paths), $paths);
        $tableRunService = new InscriptionTableRunService($db, $participantsService, $dossardResolver);

        $this->service = new InscriptionEquipeService(
            $tableRunService,
            new CategorieFfaCalculator(),
            new ClubNormalizer(),
            new NullLogger()
        );
    }

    public function testCalculSexeCollectif(): void
    {
        $this->assertSame('H', $this->service->calculerSexeCollectif(['H', 'H']));
        $this->assertSame('F', $this->service->calculerSexeCollectif(['f', 'F', 'F']));
        $this->assertSame('X', $this->service->calculerSexeCollectif(['H', 'F']));
        $this->assertSame('X', $this->service->calculerSexeCollectif(['H', 'H', 'F']));
    }

    public function testCalculAnneeMoyenneArrondiSuperieur(): void
    {
        $this->assertSame(1991, $this->service->calculerAnneeMoyenne([1990, 1991]));
        $this->assertSame(1991, $this->service->calculerAnneeMoyenne([1990, 1990, 1991]));
        $this->assertSame(1989, $this->service->calculerAnneeMoyenne([1985, 1990, 1992]));
    }

    public function testFormatageEtTroncatureSelonColonnesSql(): void
    {
        $m1 = $this->creerMembre('Dupont', 'Jean');
        $m2 = $this->creerMembre('Martin', 'Paul');
        $m3 = $this->creerMembre('Durand', 'Luc');

        $duo = $this->service->formaterIdentiteEquipe(EquipeMode::Duo, [$m1, $m2]);
        $this->assertSame('DUO DUPONT JEAN', $duo['nom']);
        $this->assertSame('MARTIN PAUL', $duo['prenom']);
        $this->assertSame('DUO DUPONT JEAN MARTIN PAUL', $duo['nom_prenom']);

        $trio = $this->service->formaterIdentiteEquipe(EquipeMode::Trio, [$m1, $m2, $m3]);
        $this->assertSame('TRIO DUPONT JEAN', $trio['nom']);
        $this->assertSame('MARTIN PAUL-DURAND LUC', $trio['prenom']);
        $this->assertSame('TRIO DUPONT JEAN-MARTIN PAUL-DURAND LUC', $trio['nom_prenom']);

        // Noms très longs : troncature stricte sur varchar(40) / varchar(80)
        $long1 = $this->creerMembre('JEANPIERREDELAMONTAGNE', 'ALEXANDREHENRI');
        $long2 = $this->creerMembre('VANDERBILTROUSSEAU', 'MARIEANTOINETTE');
        $long3 = $this->creerMembre('SCHWARZENEGGERDUPUIS', 'CHRISTOPHER');

        $trioTronque = $this->service->formaterIdentiteEquipe(EquipeMode::Trio, [$long1, $long2, $long3]);
        $this->assertLessThanOrEqual(40, mb_strlen($trioTronque['nom'], 'UTF-8'));
        $this->assertLessThanOrEqual(40, mb_strlen($trioTronque['prenom'], 'UTF-8'));
        $this->assertLessThanOrEqual(80, mb_strlen($trioTronque['nom_prenom'], 'UTF-8'));
        $this->assertStringStartsWith('TRIO ', $trioTronque['nom']);
    }

    public function testExtractionMembresDepuisFicheDuoEtTrio(): void
    {
        $ficheDuo = [
            'dossard' => 12,
            'nom' => 'DUO DUPONT JEAN',
            'prenom' => 'MARTIN CLAIRE',
            'nom_prenom' => 'DUO DUPONT JEAN MARTIN CLAIRE',
            'sexe' => 'X',
            'annee' => 1992,
            'club' => 'LES GALOPINS',
        ];

        $membresDuo = $this->service->extraireMembresDepuisFiche($ficheDuo, EquipeMode::Duo);
        $this->assertCount(2, $membresDuo);
        $this->assertSame(['nom' => 'DUPONT', 'prenom' => 'JEAN', 'sexe' => '', 'annee' => 1992], $membresDuo[0]);
        $this->assertSame(['nom' => 'MARTIN', 'prenom' => 'CLAIRE', 'sexe' => '', 'annee' => 1992], $membresDuo[1]);

        $ficheTrio = [
            'dossard' => 55,
            'nom' => 'TRIO DUPONT JEAN',
            'prenom' => 'MARTIN PAUL-DURAND LUC',
            'nom_prenom' => 'TRIO DUPONT JEAN-MARTIN PAUL-DURAND LUC',
            'sexe' => 'H',
            'annee' => 1989,
            'club' => 'EPA86',
        ];

        $membresTrio = $this->service->extraireMembresDepuisFiche($ficheTrio, EquipeMode::Trio);
        $this->assertCount(3, $membresTrio);
        $this->assertSame(['nom' => 'DUPONT', 'prenom' => 'JEAN', 'sexe' => 'H', 'annee' => 1989], $membresTrio[0]);
        $this->assertSame(['nom' => 'MARTIN', 'prenom' => 'PAUL', 'sexe' => 'H', 'annee' => 1989], $membresTrio[1]);
        $this->assertSame(['nom' => 'DURAND', 'prenom' => 'LUC', 'sexe' => 'H', 'annee' => 1989], $membresTrio[2]);
    }

    private function creerMembre(string $nom, string $prenom): MembreEquipeData
    {
        $m = new MembreEquipeData();
        $m->nom = $nom;
        $m->prenom = $prenom;
        $m->sexe = 'H';
        $m->annee = 1990;

        return $m;
    }
}
