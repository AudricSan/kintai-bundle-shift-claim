<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Kintai\Bundles\ShiftClaim\Ouverts;

/** Droits par magasin : le bundle passe par `DroitsMagasin` du contrat (ici un faux lié au conteneur), sans lire les rôles. */
final class DroitsTest extends TestCase
{
    public function test_un_droit_global_permet_de_publier_dans_tous_les_magasins(): void
    {
        $this->donner(1, 'shift_claim.publish', null);

        $this->assertNotSame(0, Ouverts::publier(1, ['store_id' => 2, 'date' => '2099-06-10', 'heure_debut' => '09:00', 'heure_fin' => '17:00']));
        $this->assertSame([1, 2], array_map(fn (object $m): int => $m->id, Ouverts::magasinsDePublication(1)));
    }

    public function test_un_droit_de_magasin_ne_vaut_que_pour_ce_magasin(): void
    {
        $this->donner(1, 'shift_claim.publish', 1);

        $this->assertSame([1], array_map(fn (object $m): int => $m->id, Ouverts::magasinsDePublication(1)));

        $this->expectException(AuthorizationException::class);
        Ouverts::publier(1, ['store_id' => 2, 'date' => '2099-06-10', 'heure_debut' => '09:00', 'heure_fin' => '17:00']);
    }

    public function test_sans_droit_rien_n_est_propose_ni_permis(): void
    {
        $this->donner(1, 'shift_claim.view', null);

        $this->assertSame([], Ouverts::magasinsDePublication(1));
        $this->assertSame(0, DB::table('shift_claim_ouverts')->count());

        $this->expectException(AuthorizationException::class);
        Ouverts::publier(1, ['store_id' => 1, 'date' => '2099-06-10', 'heure_debut' => '09:00', 'heure_fin' => '17:00']);
    }
}
