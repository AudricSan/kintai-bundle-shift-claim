<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim;

use Kintai\Contract\Bundle;
use Kintai\Contract\Navigation;

/**
 * Bundle officiel « shifts ouverts » : un gérant publie un shift ouvert, des employés du magasin candidatent (type de
 * demande du moteur du noyau), un gérant approuve et le shift est attribué par le service d'écriture du noyau. Il ne
 * dépend que du contrat du noyau (`Kintai\Contract`, révision 4).
 */
final class ShiftClaimBundle extends Bundle
{
    public function routes(): string
    {
        return 'routes.php';
    }

    public function vues(): string
    {
        return 'resources/views';
    }

    public function langues(): string
    {
        return 'lang';
    }

    public function migrations(): string
    {
        return 'database/migrations';
    }

    /**
     * `request` : candidater à un shift ouvert ; `approve` : approuver les candidatures de son périmètre (l'attribution
     * exige en plus `shifts.create`, ou `shifts.update` pour un shift cédé, du noyau sur le magasin) ; `view` : voir les shifts
     * ouverts ; `publish` : publier et retirer des shifts ouverts, par magasin.
     *
     * @return array<string, list<string>>
     */
    public function permissions(): array
    {
        return ['shift_claim' => ['request', 'approve', 'view', 'publish']];
    }

    /** @return list<Navigation> */
    public function navigation(): array
    {
        return [new Navigation('shift_claim.nav', 'index', 'shift_claim.view', 71)];
    }

    public function typesDeDemande(): array
    {
        return [new TypeCandidature];
    }

    public function typesNotification(): array
    {
        return [new TypeOuvert];
    }
}
