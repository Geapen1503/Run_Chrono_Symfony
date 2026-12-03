<?php

namespace App\Model;

/**
 * Mode d'inscription collective (DUO ou TRIO) avec ses conventions legacy de stockage dans run_*.
 */
enum EquipeMode: int
{
    case Duo = 2;
    case Trio = 3;

    public function taille(): int
    {
        return $this->value;
    }

    public function prefixe(): string
    {
        return match ($this) {
            self::Duo => 'DUO',
            self::Trio => 'TRIO',
        };
    }

    /**
     * Séparateur utilisé lors de la concaténation des coureurs dans nom_prenom / prenom.
     */
    public function separateur(): string
    {
        return match ($this) {
            self::Duo => ' ',
            self::Trio => '-',
        };
    }

    public function slug(): string
    {
        return match ($this) {
            self::Duo => 'duo',
            self::Trio => 'trio',
        };
    }

    public function libelle(): string
    {
        return $this->prefixe();
    }

    public function routeName(): string
    {
        return match ($this) {
            self::Duo => 'rc_inscriptions_duo',
            self::Trio => 'rc_inscriptions_trio',
        };
    }

    public function titrePage(): string
    {
        return match ($this) {
            self::Duo => 'DUO (2 coureurs)',
            self::Trio => 'TRIO (3 coureurs)',
        };
    }

    public static function tryFromSlug(string $slug): ?self
    {
        return match (strtolower(trim($slug))) {
            'duo' => self::Duo,
            'trio' => self::Trio,
            default => null,
        };
    }
}
