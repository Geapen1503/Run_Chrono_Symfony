<?php

namespace App\Model;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO d'un coureur appartenant à une équipe (DUO ou TRIO).
 */
class MembreEquipeData
{
    #[Assert\NotBlank(message: 'Le nom du coureur est obligatoire.')]
    #[Assert\Length(max: 40, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    public string $nom = '';

    #[Assert\NotBlank(message: 'Le prénom du coureur est obligatoire.')]
    #[Assert\Length(max: 40, maxMessage: 'Le prénom ne peut pas dépasser {{ limit }} caractères.')]
    public string $prenom = '';

    #[Assert\NotBlank(message: 'Le sexe du coureur est obligatoire.')]
    #[Assert\Choice(choices: ['H', 'F'], message: 'Le sexe doit être Homme (H) ou Femme (F).')]
    public string $sexe = '';

    #[Assert\NotBlank(message: "L'année de naissance est obligatoire.")]
    #[Assert\Range(min: 1920, max: 2026, notInRangeMessage: "L'année de naissance doit être comprise entre {{ min }} et {{ max }}.")]
    public ?int $annee = null;
}
