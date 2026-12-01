<?php

namespace App\Tests\Service;

use App\Repository\DossardRetraitRepository;
use App\Service\EvenementActifService;
use App\Service\ImportDossierOptionsService;
use App\Service\QrCodeRetraitService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tests d'intégration des services QR code et import CSV options/repas.
 */
class RetraitDistributionUnitTest extends KernelTestCase
{
    public function testQrCodeRetraitServiceGenerePngEtUrlScan(): void
    {
        self::bootKernel();

        /** @var QrCodeRetraitService $qrService */
        $qrService = static::getContainer()->get(QrCodeRetraitService::class);

        $token = '0123456789abcdef0123456789abcdef';
        $url = $qrService->buildScanUrl($token);
        $this->assertStringContainsString('/rc/retrait/scan/' . $token, $url);

        $png = $qrService->genererPngBytes($token);
        // Signature binaire standard d'un fichier PNG
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);

        $dataUri = $qrService->genererDataUri($token);
        $this->assertStringStartsWith('data:image/png;base64,', $dataUri);
    }

    public function testImportCsvDetecteEntetesOnsinscritEtMetAJourRepasSansToucherRun(): void
    {
        self::bootKernel();

        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        /** @var EvenementActifService $evtService */
        $evtService = static::getContainer()->get(EvenementActifService::class);
        /** @var ImportDossierOptionsService $importService */
        $importService = static::getContainer()->get(ImportDossierOptionsService::class);
        /** @var DossardRetraitRepository $retraitRepo */
        $retraitRepo = static::getContainer()->get(DossardRetraitRepository::class);

        $evenement = $evtService->trouverEvenementParId('20260919_Trail_Cone_dOr_Avanton');
        $this->assertNotNull($evenement);

        $coureur = $db->fetchAssociative("SELECT dossard, nom, prenom, nom_prenom FROM `{$evenement['table_run']}` LIMIT 1");
        $this->assertIsArray($coureur);

        $maxIdAvant = (int) $db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM rc_dossard_retrait');
        $tmpFile = tempnam(sys_get_temp_dir(), 'rc_csv_');
        $this->assertNotFalse($tmpFile);

        $csv = <<<CSV
"ID Evenmt";Nom;Prénom;Mail;Dossard;Formule;"Repas accompagnateurs";"Parcours Prévention Santé (PPS) FFA / licence Statut"
2254;{$coureur['nom']};{$coureur['prenom']};csv.test@example.fr;{$coureur['dossard']};"Course + repas";2;Validé
Frais de transfert : 0,80 €
2254;INCONNU;Personne;inconnu@example.fr;999999;"Course seule";0;"Aucun fichier"
CSV;
        file_put_contents($tmpFile, mb_convert_encoding($csv, 'Windows-1252', 'UTF-8'));

        try {
            $entetes = $importService->extraireEntetes($tmpFile);
            $this->assertContains('Formule', $entetes);
            $this->assertContains('Repas accompagnateurs', $entetes);
            $this->assertContains('Prénom', $entetes);

            $rapport = $importService->importerCsv($evenement, $tmpFile, false);
            $this->assertSame(1, $rapport['apparies']);
            $this->assertSame(1, $rapport['avec_repas']);
            $this->assertSame(3, $rapport['total_repas']);
            $this->assertCount(1, $rapport['non_trouves']);

            $fiche = $retraitRepo->findOneByEventAndDossard('20260919_Trail_Cone_dOr_Avanton', (string) $coureur['dossard']);
            $this->assertNotNull($fiche);
            $this->assertSame(3, $fiche->getRepasNb());
            $this->assertSame('csv.test@example.fr', $fiche->getEmailOverride());
        } finally {
            @unlink($tmpFile);
            $db->executeStatement('DELETE FROM rc_dossard_retrait WHERE id > :maxId', ['maxId' => $maxIdAvant]);
        }
    }
}

