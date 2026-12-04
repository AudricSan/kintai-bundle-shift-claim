<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\ShiftClaim\Ouverts;

/** Publication et retrait d'un shift ouvert : droits par magasin, règles de dates, notifications et événement. */
final class OuvertsTest extends TestCase
{
    private const GERANT = 5;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('users')->insert([['id' => 5, 'nom' => 'Gerant'], ['id' => 10, 'nom' => 'Emma'], ['id' => 11, 'nom' => 'Hugo'], ['id' => 12, 'nom' => 'Lea']]);
        $this->donner(self::GERANT, 'shift_claim.publish', 1);
        $this->affecter(10, 1);
        $this->affecter(11, 1);
        $this->affecter(12, 2);
        $this->donner(10, 'shift_claim.request', 1);
        $this->donner(11, 'shift_claim.request', 1);
        $this->donner(12, 'shift_claim.request', 2);
    }

    /**
     * @param  array<string, mixed>  $surcharge
     * @return array<string, mixed>
     */
    private function creneau(array $surcharge = []): array
    {
        return ['store_id' => 1, 'date' => '2099-06-10', 'heure_debut' => '09:00', 'heure_fin' => '17:00', ...$surcharge];
    }

    public function test_publier_un_creneau_libre(): void
    {
        $id = Ouverts::publier(self::GERANT, $this->creneau(['notes' => 'Caisse', 'pause_minutes' => '30']));

        $ouvert = DB::table('shift_claim_ouverts')->where('id', $id)->first();
        $this->assertSame('ouvert', $ouvert->statut);
        $this->assertSame(1, (int) $ouvert->store_id);
        $this->assertSame('2099-06-10 09:00:00', $ouvert->debut_utc);
        $this->assertSame('2099-06-10 17:00:00', $ouvert->fin_utc);
        $this->assertSame(30, (int) $ouvert->pause_minutes);
        $this->assertNull($ouvert->shift_id);
        $this->assertSame(self::GERANT, (int) $ouvert->publie_par);
        $this->assertSame(0, DB::table('shifts')->count(), 'aucun shift n\'est écrit à la publication');
    }

    public function test_les_instants_utc_suivent_le_fuseau_du_magasin_et_une_nuit_finit_le_lendemain(): void
    {
        DB::table('stores')->where('id', 1)->update(['fuseau' => 'Europe/Paris']);

        $id = Ouverts::publier(self::GERANT, $this->creneau(['date' => '2099-07-10', 'heure_debut' => '22:00', 'heure_fin' => '06:00']));

        $ouvert = DB::table('shift_claim_ouverts')->where('id', $id)->first();
        $this->assertSame('2099-07-10 20:00:00', $ouvert->debut_utc);
        $this->assertSame('2099-07-11 04:00:00', $ouvert->fin_utc);
        $this->assertSame('2099-07-10', $ouvert->date_locale);
    }

    public function test_publier_sans_le_droit_sur_ce_magasin_est_refuse(): void
    {
        $this->expectException(AuthorizationException::class);
        Ouverts::publier(self::GERANT, $this->creneau(['store_id' => 2]));
    }

    public function test_un_employe_sans_droit_de_publication_est_refuse(): void
    {
        $this->expectException(AuthorizationException::class);
        Ouverts::publier(10, $this->creneau());
    }

    public function test_les_donnees_invalides_sont_refusees(): void
    {
        $cas = [
            'heure_fin' => $this->creneau(['heure_fin' => '09:00']),
            'date' => $this->creneau(['date' => '2099-13-45']),
            'heure_debut' => $this->creneau(['heure_debut' => '9h']),
            'date passée' => $this->creneau(['date' => '2020-01-01']),
            'pause_minutes' => $this->creneau(['pause_minutes' => '600']),
        ];

        foreach ($cas as $nom => $donnees) {
            try {
                Ouverts::publier(self::GERANT, $donnees);
                $this->fail("Publication acceptée : {$nom}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, DB::table('shift_claim_ouverts')->count());
    }

    public function test_les_membres_du_magasin_avec_le_droit_de_candidater_sont_notifies(): void
    {
        Ouverts::publier(self::GERANT, $this->creneau());

        $this->assertCount(1, $this->notificateur->envois);
        $envoi = $this->notificateur->envois[0];
        $this->assertEqualsCanonicalizing([10, 11], $envoi['destinataires'], 'ni le publieur, ni un membre d\'un autre magasin');
        $this->assertSame('shift-claim:ouvert', $envoi['type']);
        $this->assertSame('shift_claim.notif_published', $envoi['titre']);
        $this->assertSame('/extensions/shift-claim/ouverts', $envoi['chemin']);
    }

    public function test_une_panne_de_notification_ne_defait_pas_la_publication(): void
    {
        $this->notificateur->enPanne = true;

        $id = Ouverts::publier(self::GERANT, $this->creneau());

        $this->assertSame(1, DB::table('shift_claim_ouverts')->where('id', $id)->count());
    }

    public function test_publier_un_shift_existant_le_cede(): void
    {
        $shiftId = $this->shift(10, 1, '2099-06-10');

        $id = Ouverts::publier(self::GERANT, ['shift_id' => (string) $shiftId]);

        $ouvert = DB::table('shift_claim_ouverts')->where('id', $id)->first();
        $this->assertSame($shiftId, (int) $ouvert->shift_id);
        $this->assertSame(10, (int) $ouvert->titulaire_id);
        $this->assertSame('2099-06-10', $ouvert->date_locale);
        $this->assertSame('09:00', $ouvert->heure_debut);
        $this->assertSame('17:00', $ouvert->heure_fin);
        $this->assertSame(10, $this->proprietaire($shiftId), 'le titulaire garde son shift jusqu\'à l\'approbation');
        $this->assertNotContains(10, $this->notificateur->envois[0]['destinataires'], 'le titulaire n\'est pas notifié comme candidat potentiel');
    }

    public function test_le_shift_cede_doit_etre_du_magasin_du_gerant_futur_et_pas_deja_ouvert(): void
    {
        $autreMagasin = $this->shift(12, 2, '2099-06-10');
        $passe = $this->shift(10, 1, '2020-06-10');
        $cede = $this->shift(10, 1, '2099-06-12');
        Ouverts::publier(self::GERANT, ['shift_id' => $cede]);

        foreach ([[$autreMagasin, ValidationException::class], [$passe, ValidationException::class], [$cede, ValidationException::class], [9999, ValidationException::class]] as [$id, $exception]) {
            try {
                Ouverts::publier(self::GERANT, ['shift_id' => $id]);
                $this->fail("Shift {$id} accepté.");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, "shift {$id}");
            }
        }
    }

    public function test_retirer_un_creneau_notifie_les_candidats_en_attente_sans_evenement(): void
    {
        $id = $this->ouvert();
        DB::table('shift_claim_candidatures')->insert([
            ['demande_id' => 1, 'ouvert_id' => $id, 'demandeur_id' => 10, 'store_id' => 1, 'statut' => 'en_attente'],
            ['demande_id' => 2, 'ouvert_id' => $id, 'demandeur_id' => 11, 'store_id' => 1, 'statut' => 'refusee'],
        ]);

        Ouverts::retirer(self::GERANT, $id);

        $ouvert = DB::table('shift_claim_ouverts')->where('id', $id)->first();
        $this->assertSame('retire', $ouvert->statut);
        $this->assertNotNull($ouvert->clos_le);
        $this->assertSame([10], $this->notificateur->envois[0]['destinataires']);
        $this->assertSame('shift_claim.notif_withdrawn', $this->notificateur->envois[0]['titre']);
        $this->assertSame([], $this->evenements, 'aucun shift : pas d\'événement');
    }

    public function test_retirer_un_shift_cede_emet_l_evenement_sans_preneur(): void
    {
        $shiftId = $this->shift(10, 1, '2099-06-10');
        $id = $this->ouvert(['shift_id' => $shiftId, 'titulaire_id' => 10]);

        Ouverts::retirer(self::GERANT, $id);

        $this->assertCount(1, $this->evenements);
        $this->assertSame($shiftId, $this->evenements[0]->shiftId);
        $this->assertSame(1, $this->evenements[0]->magasinId);
        $this->assertNull($this->evenements[0]->utilisateurId);
    }

    public function test_retirer_exige_le_droit_sur_le_magasin_et_un_ouvert_encore_ouvert(): void
    {
        $autre = $this->ouvert(['store_id' => 2]);
        $clos = $this->ouvert(['statut' => 'pourvu']);

        foreach ([[$autre, AuthorizationException::class], [$clos, ValidationException::class], [9999, AuthorizationException::class]] as [$id, $exception]) {
            try {
                Ouverts::retirer(self::GERANT, $id);
                $this->fail("Retrait {$id} accepté.");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, "ouvert {$id}");
            }
        }

        $this->assertSame('ouvert', DB::table('shift_claim_ouverts')->where('id', $autre)->value('statut'));
    }

    public function test_la_liste_ne_montre_que_les_ouverts_des_magasins_de_l_utilisateur(): void
    {
        $visible = $this->ouvert();
        $this->ouvert(['store_id' => 2]);
        $this->ouvert(['statut' => 'retire']);
        $this->ouvert(['debut_utc' => '2020-01-01 09:00:00', 'fin_utc' => '2020-01-01 17:00:00', 'date_locale' => '2020-01-01']);

        $this->assertSame([$visible], array_map(fn (object $o): int => $o->id, Ouverts::visiblesPour(10)));
        $this->assertSame([], Ouverts::visiblesPour(99), 'aucun magasin, aucune fuite');
        // Le gérant du magasin 1 (non affecté) voit ceux de son périmètre de publication.
        $this->assertSame([$visible], array_map(fn (object $o): int => $o->id, Ouverts::visiblesPour(self::GERANT)));
    }
}
