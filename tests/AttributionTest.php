<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\ShiftClaim\TypeCandidature;
use Kintai\Contract\Demandes\ClotureRefusee;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\Statut;

/**
 * `apresChangement` : miroir de la candidature et attribution du shift à l'approbation (créer ou réassigner par le service
 * du noyau), une seule candidature par ouvert (concurrence), refus des perdantes par `ClotureDemandes`, événement après le commit.
 */
final class AttributionTest extends TestCase
{
    private const GERANT = 5;

    private TypeCandidature $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = new TypeCandidature;
        DB::table('users')->insert([['id' => 5, 'nom' => 'Gerant'], ['id' => 10, 'nom' => 'Emma'], ['id' => 11, 'nom' => 'Hugo']]);
        $this->affecter(10, 1);
        $this->affecter(11, 1);
    }

    private function vue(int $demandeId, int $demandeur, int $ouvertId, Statut $statut): DemandeVue
    {
        return new DemandeVue($demandeId, 'shift-claim.candidature', $demandeur, 1, $statut, ['ouvert' => $ouvertId, 'note' => '']);
    }

    /** Ce que fait le moteur : crée la demande, la soumet. */
    private function soumettre(int $demandeId, int $demandeur, int $ouvertId): void
    {
        $this->type->apresChangement($this->vue($demandeId, $demandeur, $ouvertId, Statut::Brouillon), null);
        $this->type->apresChangement($this->vue($demandeId, $demandeur, $ouvertId, Statut::EnAttente), Statut::Brouillon);
    }

    /** Approbation par le gérant : le moteur trace l'acteur puis appelle le hook. */
    private function approuver(int $demandeId, int $demandeur, int $ouvertId): void
    {
        $this->tracer($demandeId, self::GERANT, 'approuvee');
        $this->type->apresChangement($this->vue($demandeId, $demandeur, $ouvertId, Statut::Approuvee), Statut::EnAttente);
    }

    private function ouvertStatut(int $id): string
    {
        return (string) DB::table('shift_claim_ouverts')->where('id', $id)->value('statut');
    }

    public function test_la_creation_et_les_changements_sont_refletes_dans_la_table_du_bundle(): void
    {
        $ouvert = $this->ouvert();
        $this->type->apresChangement($this->vue(1, 10, $ouvert, Statut::Brouillon), null);

        $ligne = DB::table('shift_claim_candidatures')->where('demande_id', 1)->first();
        $this->assertSame([$ouvert, 10, 1, 'brouillon'], [(int) $ligne->ouvert_id, (int) $ligne->demandeur_id, (int) $ligne->store_id, $ligne->statut]);

        $this->type->apresChangement($this->vue(1, 10, $ouvert, Statut::EnAttente), Statut::Brouillon);
        $this->type->apresChangement($this->vue(1, 10, $ouvert, Statut::Annulee), Statut::EnAttente);

        $this->assertSame(1, DB::table('shift_claim_candidatures')->count());
        $this->assertSame('annulee', DB::table('shift_claim_candidatures')->value('statut'));
        $this->assertSame('ouvert', $this->ouvertStatut($ouvert), 'annuler une candidature laisse l\'ouvert intact');
        $this->assertSame([], $this->ecriture->appels);
    }

    public function test_approuver_un_creneau_libre_cree_le_shift_par_le_service_du_noyau(): void
    {
        $ouvert = $this->ouvert(['notes' => 'Caisse', 'pause_minutes' => 30, 'shift_type_id' => 3]);
        $this->soumettre(1, 10, $ouvert);

        $this->approuver(1, 10, $ouvert);

        $this->assertCount(1, $this->ecriture->appels);
        [$operation, $acteur, $donnees] = $this->ecriture->appels[0];
        $this->assertSame(['creer', self::GERANT], [$operation, $acteur], 'l\'acteur est celui qui approuve');
        $this->assertSame(['store_id' => 1, 'user_id' => 10, 'date' => '2099-06-10', 'heure_debut' => '09:00', 'heure_fin' => '17:00',
            'shift_type_id' => 3, 'pause_minutes' => 30, 'notes' => 'Caisse'], $donnees);

        $shift = DB::table('shifts')->first();
        $this->assertSame(10, (int) $shift->user_id);
        $ligne = DB::table('shift_claim_ouverts')->where('id', $ouvert)->first();
        $this->assertSame(['pourvu', 10, (int) $shift->id], [$ligne->statut, (int) $ligne->attribue_a, (int) $ligne->shift_id]);
        $this->assertNotNull($ligne->clos_le);
        $this->assertSame('approuvee', DB::table('shift_claim_candidatures')->where('demande_id', 1)->value('statut'));

        $this->assertCount(1, $this->evenements);
        $this->assertSame([(int) $shift->id, 1, 10], [$this->evenements[0]->shiftId, $this->evenements[0]->magasinId, $this->evenements[0]->utilisateurId]);
    }

    public function test_approuver_un_shift_cede_le_reassigne(): void
    {
        $shiftId = $this->shift(11, 1, '2099-06-10');
        $ouvert = $this->ouvert(['shift_id' => $shiftId, 'titulaire_id' => 11]);
        $this->soumettre(1, 10, $ouvert);

        $this->approuver(1, 10, $ouvert);

        $this->assertSame([['reassigner', self::GERANT, 10]], $this->ecriture->appels);
        $this->assertSame(10, $this->proprietaire($shiftId));
        $this->assertSame($shiftId, $this->evenements[0]->shiftId);
        $this->assertSame(10, $this->evenements[0]->utilisateurId);
        $this->assertSame(1, DB::table('shifts')->count(), 'aucun shift en plus');
    }

    public function test_la_seconde_approbation_pour_le_meme_ouvert_echoue_une_seule_attribution(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        $this->soumettre(2, 11, $ouvert);

        $this->approuver(1, 10, $ouvert);
        // Course : la seconde approbation a lu la candidature avant son refus automatique (le moteur l'aurait sinon écartée).
        DB::table('shift_claim_candidatures')->where('demande_id', 2)->update(['statut' => 'en_attente']);

        try {
            $this->approuver(2, 11, $ouvert);
            $this->fail('Seconde approbation acceptée.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('action', $e->errors());
        }

        $this->assertSame(1, DB::table('shifts')->count());
        $this->assertSame(10, (int) DB::table('shifts')->value('user_id'));
        $this->assertCount(1, $this->evenements);
        $this->assertSame('en_attente', DB::table('shift_claim_candidatures')->where('demande_id', 2)->value('statut'), 'le miroir n\'a pas bougé');
    }

    public function test_l_attribution_est_gardee_par_une_mise_a_jour_conditionnelle(): void
    {
        // Même si l'ouvert est lu `ouvert`, un autre processus peut le clore entre la lecture et l'écriture : la garde est le WHERE.
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        DB::table('shift_claim_ouverts')->where('id', $ouvert)->update(['statut' => 'pourvu']);

        $this->expectException(ValidationException::class);
        $this->approuver(1, 10, $ouvert);
    }

    public function test_les_autres_candidatures_du_meme_ouvert_sont_refusees_par_le_service_du_noyau(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        $this->soumettre(2, 11, $ouvert);

        $this->approuver(1, 10, $ouvert);

        $this->assertCount(1, $this->cloture->appels);
        $appel = $this->cloture->appels[0];
        $this->assertSame([self::GERANT, 'shift-claim.candidature', 'ouvert', $ouvert, 1], [$appel['acteur'], $appel['type'], $appel['cle'], $appel['valeur'], $appel['sauf']]);
        $this->assertSame(__('shift_claim.auto_refusal'), $appel['commentaire']);
        $this->assertSame('approuvee', DB::table('shift_claim_candidatures')->where('demande_id', 1)->value('statut'), 'la candidature retenue n\'est pas refusée');
        $this->assertSame('refusee', DB::table('shift_claim_candidatures')->where('demande_id', 2)->value('statut'));
        $this->assertCount(1, $this->evenements);
    }

    public function test_une_candidature_d_un_autre_ouvert_n_est_pas_touchee(): void
    {
        $ouvert = $this->ouvert();
        $autre = $this->ouvert(['date_locale' => '2099-06-11', 'debut_utc' => '2099-06-11 09:00:00', 'fin_utc' => '2099-06-11 17:00:00']);
        $this->soumettre(1, 10, $ouvert);
        $this->soumettre(2, 11, $ouvert);
        $this->soumettre(3, 11, $autre);

        $this->approuver(1, 10, $ouvert);

        $this->assertSame('en_attente', DB::table('shift_claim_candidatures')->where('demande_id', 3)->value('statut'));
        $this->assertSame($ouvert, $this->cloture->appels[0]['valeur']);
    }

    public function test_un_refus_du_noyau_annule_l_attribution_au_lieu_de_la_laisser_a_moitie(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        $this->soumettre(2, 11, $ouvert);
        $this->cloture->refus = new ClotureRefusee('Refus non autorisé.', true);

        try {
            DB::transaction(fn () => $this->approuver(1, 10, $ouvert));
            $this->fail('Approbation acceptée.');
        } catch (ValidationException $e) {
            $this->assertSame(__('shift_claim.error_close_forbidden'), $e->errors()['action'][0]);
        }

        // La transaction (celle du moteur, ici simulée) est annulée : ouvert, candidatures et shift comme avant.
        $this->assertSame('ouvert', $this->ouvertStatut($ouvert));
        $this->assertSame('en_attente', DB::table('shift_claim_candidatures')->where('demande_id', 1)->value('statut'));
        $this->assertSame('en_attente', DB::table('shift_claim_candidatures')->where('demande_id', 2)->value('statut'));
        $this->assertSame(0, DB::table('shifts')->count());
        $this->assertSame([], $this->evenements);
    }

    public function test_un_echec_technique_de_la_cloture_est_aussi_une_erreur_de_validation(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        $this->cloture->refus = new ClotureRefusee('Type de demande indisponible.');

        try {
            DB::transaction(fn () => $this->approuver(1, 10, $ouvert));
            $this->fail('Approbation acceptée.');
        } catch (ValidationException $e) {
            $this->assertSame(__('shift_claim.error_close_failed'), $e->errors()['action'][0]);
        }

        $this->assertSame('ouvert', $this->ouvertStatut($ouvert));
    }

    public function test_approuver_un_ouvert_retire_est_refuse_sans_ecriture(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        DB::table('shift_claim_ouverts')->where('id', $ouvert)->update(['statut' => 'retire']);

        try {
            $this->approuver(1, 10, $ouvert);
            $this->fail('Approbation acceptée.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $this->ecriture->appels);
        $this->assertSame([], $this->evenements);
    }

    public function test_approuver_un_ouvert_passe_est_refuse(): void
    {
        $ouvert = $this->ouvert(['debut_utc' => '2020-01-01 09:00:00', 'fin_utc' => '2020-01-01 17:00:00', 'date_locale' => '2020-01-01']);
        $this->soumettre(1, 10, $ouvert);

        $this->expectException(ValidationException::class);
        $this->approuver(1, 10, $ouvert);
    }

    public function test_approuver_un_shift_cede_modifie_depuis_la_publication_est_refuse(): void
    {
        $shiftId = $this->shift(11, 1, '2099-06-10');
        $ouvert = $this->ouvert(['shift_id' => $shiftId, 'titulaire_id' => 11]);
        $this->soumettre(1, 10, $ouvert);

        foreach ([fn () => DB::table('shifts')->where('id', $shiftId)->update(['user_id' => 5]),
            fn () => DB::table('shifts')->where('id', $shiftId)->update(['user_id' => 11, 'deleted_at' => '2099-01-01 00:00:00'])] as $changement) {
            $changement();

            try {
                $this->approuver(1, 10, $ouvert);
                $this->fail('Approbation acceptée.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $this->ecriture->appels);
        $this->assertSame('ouvert', $this->ouvertStatut($ouvert));
    }

    public function test_un_refus_du_noyau_laisse_l_ouvert_ouvert_avec_son_message(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        // Chevauchement : Emma a déjà un shift ce jour-là.
        $this->shift(10, 1, '2099-06-10');

        try {
            $this->approuver(1, 10, $ouvert);
            $this->fail('Approbation acceptée.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('chevauche', $e->errors()['action'][0]);
        }

        $this->assertSame('ouvert', $this->ouvertStatut($ouvert));
        $this->assertNull(DB::table('shift_claim_ouverts')->where('id', $ouvert)->value('attribue_a'));
        $this->assertSame('en_attente', DB::table('shift_claim_candidatures')->where('demande_id', 1)->value('statut'));
        $this->assertSame([], $this->evenements);
        $this->assertSame([], $this->notificateur->envois);
    }

    public function test_un_acteur_sans_droit_d_ecriture_obtient_un_message_clair(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        $this->ecriture->nonAutorise = true;

        try {
            $this->approuver(1, 10, $ouvert);
            $this->fail('Approbation acceptée.');
        } catch (ValidationException $e) {
            $this->assertSame(__('shift_claim.error_write_forbidden'), $e->errors()['action'][0]);
        }

        $this->assertSame('ouvert', $this->ouvertStatut($ouvert));
        $this->assertSame([], $this->evenements);
    }

    public function test_sans_acteur_dans_l_historique_l_approbation_est_refusee(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);

        $this->expectException(ValidationException::class);
        $this->type->apresChangement($this->vue(1, 10, $ouvert, Statut::Approuvee), Statut::EnAttente);
    }

    public function test_une_candidature_inconnue_du_bundle_ne_peut_pas_etre_approuvee(): void
    {
        $ouvert = $this->ouvert();

        $this->expectException(ValidationException::class);
        $this->approuver(77, 10, $ouvert);
    }

    public function test_l_evenement_n_est_emis_qu_apres_le_commit_de_la_transaction_englobante(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);

        try {
            DB::transaction(function () use ($ouvert): void {
                $this->approuver(1, 10, $ouvert);
                $this->assertSame([], $this->evenements, 'rien avant le commit');
                throw new \RuntimeException('le moteur annule');
            });
        } catch (\RuntimeException) {
            // Annulé : ni événement, ni notification.
        }

        $this->assertSame([], $this->evenements);
        $this->assertSame([], $this->notificateur->envois);
        $this->assertSame('ouvert', $this->ouvertStatut($ouvert));
    }

    public function test_refus_et_annulation_n_ecrivent_aucun_shift(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);

        $this->type->apresChangement($this->vue(1, 10, $ouvert, Statut::Refusee), Statut::EnAttente);

        $this->assertSame('refusee', DB::table('shift_claim_candidatures')->value('statut'));
        $this->assertSame(0, DB::table('shifts')->count());
        $this->assertSame([], $this->ecriture->appels);
    }

    public function test_annuler_une_candidature_approuvee_ne_retire_pas_le_shift(): void
    {
        $ouvert = $this->ouvert();
        $this->soumettre(1, 10, $ouvert);
        $this->approuver(1, 10, $ouvert);
        $this->tracer(1, self::GERANT, 'annulee');

        $this->type->apresChangement($this->vue(1, 10, $ouvert, Statut::Annulee), Statut::Approuvee);

        $this->assertSame('annulee', DB::table('shift_claim_candidatures')->value('statut'));
        $this->assertSame(1, DB::table('shifts')->count());
        $this->assertSame('pourvu', $this->ouvertStatut($ouvert));
        $this->assertCount(1, $this->ecriture->appels, 'seule l\'attribution a écrit');
    }
}
