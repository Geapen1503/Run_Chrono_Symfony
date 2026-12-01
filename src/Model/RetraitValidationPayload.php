<?php

namespace App\Model;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload JSON pour la validation d'un retrait de dossard depuis le poste bénévole.
 */
final readonly class RetraitValidationPayload
{
    public function __construct(
        public bool $regulariserSurPlace = false,
        #[Assert\Length(max: 255, maxMessage: 'La note ne peut pas dépasser {{ limit }} caractères.')]
        public ?string $noteRegularisation = null,
    ) {
    }
}
