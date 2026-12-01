<?php

namespace App\Model;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload JSON pour l'envoi d'e-mails de retrait par lots AJAX.
 */
final readonly class RetraitMailLotPayload
{
    public function __construct(
        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 20,
        public bool $uniquementNonEnvoyes = true,
        public bool $uniquementComplets = false,
        public bool $simulation = false,
        #[Assert\PositiveOrZero]
        public int $offsetSimulation = 0,
    ) {
    }
}
