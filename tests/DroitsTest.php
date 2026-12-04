<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Kintai\Bundles\ShiftClaim\Droits;

/** Périmètre des permissions : rôle global (toute l'organisation) ou limité à un magasin, jamais celui d'un autre. */
final class DroitsTest extends TestCase
{
    public function test_un_role_global_vaut_pour_tous_les_magasins(): void
    {
        $this->donner(1, 'shift_claim.publish', null);

        $this->assertTrue(Droits::peut(1, 'shift_claim.publish', 1));
        $this->assertTrue(Droits::peut(1, 'shift_claim.publish', 2));
    }

    public function test_un_role_de_magasin_ne_vaut_que_pour_ce_magasin(): void
    {
        $this->donner(1, 'shift_claim.publish', 1);

        $this->assertTrue(Droits::peut(1, 'shift_claim.publish', 1));
        $this->assertFalse(Droits::peut(1, 'shift_claim.publish', 2));
        $this->assertSame([1], Droits::magasins(1, 'shift_claim.publish'));
    }

    public function test_une_autre_cle_ou_un_autre_utilisateur_ne_donne_rien(): void
    {
        $this->donner(1, 'shift_claim.view', null);

        $this->assertFalse(Droits::peut(1, 'shift_claim.publish', 1));
        $this->assertFalse(Droits::peut(2, 'shift_claim.view', 1));
    }
}
