<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Kintai\Contract\Droits\DroitsMagasin;

/**
 * Faux service de droits du contrat (révision 6), en mémoire : même sémantique que le noyau (rôle global = toute
 * l'organisation, sinon rôle limité à des magasins ; sans magasin, `peut()` ne regarde que le rôle global).
 */
final class FauxDroitsMagasin implements DroitsMagasin
{
    /** @var array<int, array<string, array{global: bool, magasins: list<int>}>> */
    private array $droits = [];

    /**
     * Accorde des clés à un utilisateur : globalement (`$magasinId` nul) ou sur un magasin.
     *
     * @param  list<string>  $cles
     */
    public function accorder(int $utilisateurId, array $cles, ?int $magasinId = null): void
    {
        foreach ($cles as $cle) {
            $entree = $this->droits[$utilisateurId][$cle] ?? ['global' => false, 'magasins' => []];

            if ($magasinId === null) {
                $entree['global'] = true;
            } elseif (! in_array($magasinId, $entree['magasins'], true)) {
                $entree['magasins'][] = $magasinId;
            }

            $this->droits[$utilisateurId][$cle] = $entree;
        }
    }

    public function peut(int $utilisateurId, string $cle, ?int $storeId = null): bool
    {
        $perimetre = $this->magasinsPour($utilisateurId, $cle);

        return $perimetre === null || ($storeId !== null && in_array($storeId, $perimetre, true));
    }

    public function magasinsPour(int $utilisateurId, string $cle): ?array
    {
        $entree = $this->droits[$utilisateurId][$cle] ?? null;

        if ($entree === null) {
            return [];
        }

        if ($entree['global']) {
            return null;
        }

        sort($entree['magasins']);

        return $entree['magasins'];
    }
}
