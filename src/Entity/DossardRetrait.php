<?php

namespace App\Entity;

use App\Repository\DossardRetraitRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Suivi de distribution des dossards, QR codes et options repas (table compagnon rc_dossard_retrait).
 * Lié logiquement au couple (id_html, dossard) afin de ne jamais modifier la structure des tables dynamiques run_*.
 */
#[ORM\Entity(repositoryClass: DossardRetraitRepository::class)]
#[ORM\Table(name: 'rc_dossard_retrait')]
#[ORM\UniqueConstraint(name: 'uniq_rc_retrait_event_dossard', columns: ['id_html', 'dossard'])]
#[ORM\UniqueConstraint(name: 'uniq_rc_retrait_qr_token', columns: ['qr_token'])]
#[ORM\Index(name: 'idx_rc_retrait_event', columns: ['id_html'])]
#[ORM\HasLifecycleCallbacks]
class DossardRetrait
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    private string $idHtml;

    #[ORM\Column(length: 16)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 16)]
    private string $dossard;

    #[ORM\Column(length: 64)]
    private string $qrToken;

    #[ORM\Column(options: ['default' => 0])]
    #[Assert\PositiveOrZero(message: 'Le nombre de repas doit être positif ou nul.')]
    private int $repasNb = 0;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $optionsDetail = null;

    /**
     * Adresse e-mail saisie/importée en complément si absente ou obsolète dans la table run_*.
     */
    #[ORM\Column(length: 120, nullable: true)]
    #[Assert\Email(message: "L'adresse e-mail n'est pas valide.")]
    #[Assert\Length(max: 120)]
    private ?string $emailOverride = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $mailEnvoyeLe = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $mailDestinataire = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $retireLe = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $retirePar = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $regulariseLe = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $regularisePar = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $regulariseNote = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $nbScans = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $modifieLe;

    public function __construct(string $idHtml, string $dossard)
    {
        $now = new \DateTimeImmutable();
        $this->idHtml = trim($idHtml);
        $this->dossard = trim($dossard);
        $this->qrToken = self::genererNouveauToken();
        $this->creeLe = $now;
        $this->modifieLe = $now;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->modifieLe = new \DateTimeImmutable();
    }

    public static function genererNouveauToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdHtml(): string
    {
        return $this->idHtml;
    }

    public function getDossard(): string
    {
        return $this->dossard;
    }

    public function getQrToken(): string
    {
        return $this->qrToken;
    }

    public function regenererQrToken(): void
    {
        $this->qrToken = self::genererNouveauToken();
        $this->touch();
    }

    public function getRepasNb(): int
    {
        return $this->repasNb;
    }

    public function setRepasNb(int $repasNb): void
    {
        $this->repasNb = max(0, $repasNb);
    }

    public function getOptionsDetail(): ?string
    {
        return $this->optionsDetail;
    }

    public function setOptionsDetail(?string $optionsDetail): void
    {
        $clean = $optionsDetail !== null ? trim($optionsDetail) : '';
        $this->optionsDetail = $clean !== '' ? mb_substr($clean, 0, 255) : null;
    }

    public function getEmailOverride(): ?string
    {
        return $this->emailOverride;
    }

    public function setEmailOverride(?string $emailOverride): void
    {
        $clean = $emailOverride !== null ? trim($emailOverride) : '';
        $this->emailOverride = $clean !== '' ? mb_substr($clean, 0, 120) : null;
    }

    public function getMailEnvoyeLe(): ?\DateTimeImmutable
    {
        return $this->mailEnvoyeLe;
    }

    public function getMailDestinataire(): ?string
    {
        return $this->mailDestinataire;
    }

    public function enregistrerEnvoiMail(string $destinataire): void
    {
        $this->mailEnvoyeLe = new \DateTimeImmutable();
        $this->mailDestinataire = mb_substr(trim($destinataire), 0, 120);
        $this->touch();
    }

    public function estRetire(): bool
    {
        return $this->retireLe !== null;
    }

    public function getRetireLe(): ?\DateTimeImmutable
    {
        return $this->retireLe;
    }

    public function getRetirePar(): ?string
    {
        return $this->retirePar;
    }

    public function marquerRetire(string $operateur): void
    {
        $this->retireLe = new \DateTimeImmutable();
        $this->retirePar = mb_substr(trim($operateur) ?: 'benevole', 0, 100);
        $this->touch();
    }

    public function annulerRetrait(): void
    {
        $this->retireLe = null;
        $this->retirePar = null;
        $this->touch();
    }

    public function estRegularise(): bool
    {
        return $this->regulariseLe !== null;
    }

    public function getRegulariseLe(): ?\DateTimeImmutable
    {
        return $this->regulariseLe;
    }

    public function getRegularisePar(): ?string
    {
        return $this->regularisePar;
    }

    public function getRegulariseNote(): ?string
    {
        return $this->regulariseNote;
    }

    public function marquerRegularise(string $operateur, ?string $note = null): void
    {
        $this->regulariseLe = new \DateTimeImmutable();
        $this->regularisePar = mb_substr(trim($operateur) ?: 'benevole', 0, 100);
        $cleanNote = $note !== null ? trim($note) : '';
        $this->regulariseNote = $cleanNote !== '' ? mb_substr($cleanNote, 0, 255) : 'Justificatif vérifié sur place';
        $this->touch();
    }

    public function annulerRegularisation(): void
    {
        $this->regulariseLe = null;
        $this->regularisePar = null;
        $this->regulariseNote = null;
        $this->touch();
    }

    public function getNbScans(): int
    {
        return $this->nbScans;
    }

    public function incrementerScans(): void
    {
        ++$this->nbScans;
        $this->touch();
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }

    public function getModifieLe(): \DateTimeImmutable
    {
        return $this->modifieLe;
    }
}
