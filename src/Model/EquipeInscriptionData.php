<?php

namespace App\Model;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO du formulaire d'ajout / modification d'une équipe DUO ou TRIO (console live /rc).
 */
class EquipeInscriptionData
{
    #[Assert\NotBlank(message: 'Le numéro de dossard est obligatoire.')]
    #[Assert\Positive(message: 'Le numéro de dossard doit être un entier positif.')]
    #[Assert\LessThanOrEqual(value: 999999, message: 'Le numéro de dossard est trop grand.')]
    public ?int $dossard = null;

    /**
     * Nom de l'équipe (stocké dans la colonne `club` de la table run_*).
     */
    #[Assert\Length(max: 50, maxMessage: "Le nom d'équipe ne peut pas dépasser {{ limit }} caractères.")]
    public ?string $nomEquipe = null;

    /**
     * Course de repli sélectionnable uniquement si le dossard n'est couvert par aucune plage codée.
     */
    #[Assert\Length(max: 100)]
    public ?string $distanceManuelle = null;

    /**
     * Liste ordonnée des membres (2 pour DUO, 3 pour TRIO).
     *
     * @var list<MembreEquipeData>
     */
    #[Assert\Valid]
    public array $membres = [];

    public static function pourMode(EquipeMode $mode): self
    {
        $dto = new self();
        for ($i = 0; $i < $mode->taille(); ++$i) {
            $dto->membres[] = new MembreEquipeData();
        }

        return $dto;
    }
}
