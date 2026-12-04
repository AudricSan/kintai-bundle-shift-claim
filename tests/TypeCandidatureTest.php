<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Support\Facades\DB;
use Kintai\Bundles\ShiftClaim\TypeCandidature;
use Kintai\Contract\Demandes\Champ;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\DestinatairesSupplementaires;
use Kintai\Contract\Demandes\DonneesInvalides;
use Kintai\Contract\Demandes\Statut;

/** Règles imposées côté serveur à une candidature (`valider()`), description du type, résumé et destinataires. */
final class TypeCandidatureTest extends TestCase
{
    private TypeCandidature $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = new TypeCandidature;
        DB::table('users')->insert([['id' => 10, 'nom' => 'Emma'], ['id' => 11, 'nom' => 'Hugo'], ['id' => 12, 'nom' => 'Lea']]);
        $this->affecter(10, 1);
        $this->affecter(11, 1);
        $this->affecter(12, 2);
    }

    /** @return array<string, string> les champs en erreur */
    private function erreurs(int $ouvertId, int $demandeurId = 10, int $storeId = 1, ?int $demandeId = null): array
    {
        try {
            $this->type->valider(['ouvert' => $ouvertId, 'note' => ''], $demandeurId, $storeId, $demandeId);
        } catch (DonneesInvalides $e) {
            return $e->erreurs;
        }

        return [];
    }

    public function test_la_declaration_du_type(): void
    {
        $this->assertSame('candidature', $this->type->cle());
        $this->assertSame('shift_claim.request', $this->type->permissionDemander());
        $this->assertSame('shift_claim.approve', $this->type->permissionApprouver());
        $this->assertInstanceOf(DestinatairesSupplementaires::class, $this->type);

        $champs = array_column($this->type->champs(), null, 'nom');
        $this->assertSame(Champ::ENTIER, $champs['ouvert']->type);
        $this->assertTrue($champs['ouvert']->requis);
        $this->assertGreaterThan(1000, $champs['ouvert']->max, 'un vrai identifiant dépasse le maximum par défaut');
        $this->assertFalse($champs['note']->requis);
    }

    public function test_cas_nominal_renvoie_les_donnees_normalisees(): void
    {
        $id = $this->ouvert();

        $this->assertSame(['ouvert' => $id, 'note' => 'Dispo'], $this->type->valider(['ouvert' => (string) $id, 'note' => '  Dispo '], 10, 1, null));
    }

    public function test_ouvert_inconnu(): void
    {
        $this->assertArrayHasKey('ouvert', $this->erreurs(9999));
    }

    public function test_ouvert_retire_ou_pourvu(): void
    {
        foreach (['retire', 'pourvu'] as $statut) {
            $this->assertArrayHasKey('ouvert', $this->erreurs($this->ouvert(['statut' => $statut])), $statut);
        }
    }

    public function test_ouvert_d_un_autre_magasin_refuse_sans_fuite(): void
    {
        $autre = $this->ouvert(['store_id' => 2]);

        // Demande déposée sur le magasin 1 pour l'ouvert du magasin 2 : même message qu'un ouvert inconnu.
        $this->assertSame($this->erreurs(9999), $this->erreurs($autre));
    }

    public function test_ouvert_passe(): void
    {
        $passe = $this->ouvert(['debut_utc' => '2020-01-01 09:00:00', 'fin_utc' => '2020-01-01 17:00:00', 'date_locale' => '2020-01-01']);

        $this->assertArrayHasKey('ouvert', $this->erreurs($passe));
    }

    public function test_candidat_non_affecte_au_magasin(): void
    {
        $this->assertArrayHasKey('ouvert', $this->erreurs($this->ouvert(), 12));
        DB::table('store_user')->where('user_id', 10)->update(['actif' => false]);
        $this->assertArrayHasKey('ouvert', $this->erreurs($this->ouvert(), 10));
    }

    public function test_le_titulaire_ne_candidate_pas_a_son_propre_shift(): void
    {
        $ouvert = $this->ouvert(['shift_id' => $this->shift(10, 1, '2099-06-10'), 'titulaire_id' => 10]);

        $this->assertArrayHasKey('ouvert', $this->erreurs($ouvert, 10));
        $this->assertSame([], $this->erreurs($ouvert, 11));
    }

    public function test_doublon_actif_du_meme_candidat(): void
    {
        $ouvert = $this->ouvert();

        foreach (['en_attente', 'approuvee'] as $statut) {
            DB::table('shift_claim_candidatures')->delete();
            DB::table('shift_claim_candidatures')->insert(['demande_id' => 3, 'ouvert_id' => $ouvert, 'demandeur_id' => 10, 'store_id' => 1, 'statut' => $statut]);

            $this->assertArrayHasKey('ouvert', $this->erreurs($ouvert), $statut);
            $this->assertSame([], $this->erreurs($ouvert, 10, 1, 3), 'la demande elle-même est exclue');
            $this->assertSame([], $this->erreurs($ouvert, 11), 'un autre candidat peut candidater aussi');
        }
    }

    public function test_une_ancienne_candidature_annulee_ou_refusee_n_empeche_pas_de_recandidater(): void
    {
        $ouvert = $this->ouvert();
        DB::table('shift_claim_candidatures')->insert([
            ['demande_id' => 3, 'ouvert_id' => $ouvert, 'demandeur_id' => 10, 'store_id' => 1, 'statut' => 'annulee'],
            ['demande_id' => 4, 'ouvert_id' => $ouvert, 'demandeur_id' => 10, 'store_id' => 1, 'statut' => 'refusee'],
        ]);

        $this->assertSame([], $this->erreurs($ouvert));
    }

    public function test_resume_dans_la_langue_courante(): void
    {
        $ouvert = $this->ouvert();
        $vue = new DemandeVue(1, 'shift-claim.candidature', 10, 1, Statut::EnAttente, ['ouvert' => $ouvert]);

        $this->assertStringContainsString('2099-06-10', $this->type->resume($vue));
        $this->assertStringContainsString('09:00', $this->type->resume($vue));
        $this->assertStringContainsString('#9999', $this->type->resume(new DemandeVue(1, 'x', 10, 1, Statut::EnAttente, ['ouvert' => 9999])));
    }

    public function test_l_ancien_titulaire_est_prevenu_de_l_approbation_seulement(): void
    {
        $cede = $this->ouvert(['shift_id' => $this->shift(11, 1, '2099-06-10'), 'titulaire_id' => 11]);
        $libre = $this->ouvert();

        $vue = fn (int $ouvert): DemandeVue => new DemandeVue(1, 'x', 10, 1, Statut::Approuvee, ['ouvert' => $ouvert]);

        $this->assertSame([11], $this->type->destinatairesSupplementaires($vue($cede), Statut::Approuvee));
        $this->assertSame([], $this->type->destinatairesSupplementaires($vue($cede), Statut::Refusee));
        $this->assertSame([], $this->type->destinatairesSupplementaires($vue($libre), Statut::Approuvee));
    }
}
