<?php

namespace App\Service;

use Endroid\QrCode\Builder\BuilderInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Génération centralisée des QR codes de retrait via endroid/qr-code-bundle.
 */
final readonly class QrCodeRetraitService
{
    public function __construct(
        #[Target('retraitQrCodeBuilder')]
        private BuilderInterface $retraitQrCodeBuilder,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Construit l'URL absolue encodée dans le QR code du coureur.
     */
    public function buildScanUrl(string $qrToken): string
    {
        return $this->urlGenerator->generate(
            'rc_retrait_scan_token',
            ['token' => $qrToken],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }

    /**
     * Génère les octets PNG bruts du QR code (idéal pour pièce jointe inline CID dans un e-mail).
     */
    public function genererPngBytes(string $qrToken): string
    {
        $result = $this->retraitQrCodeBuilder->build(
            data: $this->buildScanUrl($qrToken),
        );

        return $result->getString();
    }

    /**
     * Génère une Data URI PNG prête pour l'affichage direct dans les vues d'aperçu web.
     */
    public function genererDataUri(string $qrToken): string
    {
        $result = $this->retraitQrCodeBuilder->build(
            data: $this->buildScanUrl($qrToken),
        );

        return $result->getDataUri();
    }
}
