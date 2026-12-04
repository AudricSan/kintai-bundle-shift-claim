<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Demandes\Champ;
use Kintai\Contract\Demandes\ClotureDemandes;
use Kintai\Contract\Demandes\ClotureRefusee;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\DestinatairesSupplementaires;
use Kintai\Contract\Demandes\DonneesInvalides;
use Kintai\Contract\Demandes\Statut;
use Kintai\Contract\Demandes\TypeDeDemande;
use Kintai\Contract\Evenements\ShiftOuvertClos;
use Kintai\Contract\Shifts\EcritureRefusee;
use Kintai\Contract\Shifts\EcritureShifts;

/**
 * Candidature à un shift ouvert : une demande du moteur du noyau (statuts, approbateurs, historique, notifications, écrans
 * `/demandes`, annulation par le demandeur). Le bundle tient sa table `shift_claim_candidatures` et, à l'approbation,
 * attribue le shift : création (créneau libre) ou réassignation (shift cédé) par `EcritureShifts`, avec les droits, le
 * chevauchement, les absences et le journal d'activité du noyau. Les autres candidatures du même ouvert sont alors refusées par le moteur (`ClotureDemandes`). Puis `ShiftOuvertClos` est émis,
 * après le commit.
 */
final class TypeCandidature implements DestinatairesSupplementaires, TypeDeDemande
{
    /** Plafond d'un identifiant : le maximum par défaut d'un champ entier (1000) rejetterait les vrais identifiants. */
    private const ID_MAX = 2147483647;

    /** Identifiant du type dans le moteur : `<slug du bundle>.<clé du type>`. */
    private const TYPE_ID = 'shift-claim.candidature';

    public function cle(): string
    {
        return 'candidature';
    }

    public function libelle(): string
    {
        return 'shift_claim.type';
    }

    public function permissionDemander(): string
    {
        return 'shift_claim.request';
    }

    public function permissionApprouver(): string
    {
        return 'shift_claim.approve';
    }

    public function champs(): array
    {
        return [
            new Champ('ouvert', Champ::ENTIER, 'shift_claim.field_open', true, self::ID_MAX),
            new Champ('note', Champ::TEXTE_LONG, 'shift_claim.field_note', false, 500),
        ];
    }

    public function valider(array $donnees, int $demandeurId, int $storeId, ?int $demandeId): array
    {
        $ouvertId = (int) ($donnees['ouvert'] ?? 0);
        $ouvert = Ouverts::trouver($ouvertId);

        // Inconnu ou d'un autre magasin : même message, un ouvert d'un autre magasin n'est pas révélé.
        if ($ouvert === null || (int) $ouvert->store_id !== $storeId) {
            throw new DonneesInvalides(['ouvert' => __('shift_claim.error_unknown')]);
        }

        if ($ouvert->statut !== Ouverts::OUVERT) {
            throw new DonneesInvalides(['ouvert' => __('shift_claim.error_not_open')]);
        }

        if (Ouverts::estPasse($ouvert)) {
            throw new DonneesInvalides(['ouvert' => __('shift_claim.error_past')]);
        }

        $affecte = DB::table('store_user')->where('store_id', $storeId)->where('user_id', $demandeurId)->where('actif', true)->exists();

        if (! $affecte) {
            throw new DonneesInvalides(['ouvert' => __('shift_claim.error_not_member')]);
        }

        if ($ouvert->titulaire_id !== null && (int) $ouvert->titulaire_id === $demandeurId) {
            throw new DonneesInvalides(['ouvert' => __('shift_claim.error_own_shift')]);
        }

        $doublon = DB::table(Ouverts::CANDIDATURES)
            ->where('ouvert_id', $ouvertId)->where('demandeur_id', $demandeurId)
            ->whereIn('statut', [Statut::EnAttente->value, Statut::Approuvee->value])
            ->when($demandeId !== null, fn ($q) => $q->where('demande_id', '!=', $demandeId))
            ->exists();

        if ($doublon) {
            throw new DonneesInvalides(['ouvert' => __('shift_claim.error_already')]);
        }

        return ['ouvert' => $ouvertId, 'note' => trim((string) ($donnees['note'] ?? ''))];
    }

    public function resume(DemandeVue $demande): string
    {
        $ouvertId = (int) ($demande->donnees['ouvert'] ?? 0);
        $ouvert = Ouverts::trouver($ouvertId);

        return __('shift_claim.summary', [
            'date' => $ouvert === null ? '#'.$ouvertId : (string) $ouvert->date_locale,
            'start' => $ouvert === null ? '' : (string) $ouvert->heure_debut,
            'end' => $ouvert === null ? '' : (string) $ouvert->heure_fin,
        ]);
    }

    /** L'ancien titulaire d'un shift cédé est prévenu de l'approbation (le noyau écarte le demandeur et l'acteur). */
    public function destinatairesSupplementaires(DemandeVue $demande, Statut $nouveau): array
    {
        if ($nouveau !== Statut::Approuvee) {
            return [];
        }

        $ouvert = Ouverts::trouver((int) ($demande->donnees['ouvert'] ?? 0));

        return $ouvert !== null && $ouvert->titulaire_id !== null ? [(int) $ouvert->titulaire_id] : [];
    }

    public function apresChangement(DemandeVue $demande, ?Statut $ancien): void
    {
        DB::transaction(function () use ($demande): void {
            if ($demande->statut === Statut::Approuvee) {
                $this->attribuer($demande);

                return;
            }

            $this->enregistrer($demande);
        });
    }

    /** Reflète la demande dans la table du bundle (insertion à la création, mise à jour ensuite). */
    private function enregistrer(DemandeVue $demande): void
    {
        DB::table(Ouverts::CANDIDATURES)->updateOrInsert(['demande_id' => $demande->id], [
            'ouvert_id' => (int) $demande->donnees['ouvert'],
            'demandeur_id' => $demande->demandeurId,
            'store_id' => $demande->storeId,
            'statut' => $demande->statut->value,
        ]);
    }

    /**
     * Approbation : attribue le shift. Les vérifications passent avant la première écriture ; au moindre refus (les siens ou
     * celui du service du noyau), une exception annule, côté noyau, le changement de statut (le hook tourne dans la
     * transaction du moteur). Le moteur ne verrouille que la ligne du demandeur : la garde de concurrence est ici (ligne de
     * l'ouvert verrouillée, puis passage `ouvert` -> `pourvu` conditionnel), donc une seule approbation passe par ouvert.
     */
    private function attribuer(DemandeVue $demande): void
    {
        $candidature = DB::table(Ouverts::CANDIDATURES)->where('demande_id', $demande->id)->lockForUpdate()->first();

        if ($candidature === null) {
            throw $this->refus('shift_claim.error_unknown_claim');
        }

        $ouvertId = (int) $candidature->ouvert_id;
        $ouvert = Ouverts::trouver($ouvertId, verrou: true);

        if ($ouvert === null || (int) $ouvert->store_id !== $demande->storeId) {
            throw $this->refus('shift_claim.error_unknown');
        }

        if ($ouvert->statut !== Ouverts::OUVERT) {
            throw $this->refus('shift_claim.error_not_open');
        }

        if (Ouverts::estPasse($ouvert)) {
            throw $this->refus('shift_claim.error_past_apply');
        }

        $candidatId = $demande->demandeurId;
        $cede = $ouvert->shift_id !== null;

        if ($cede) {
            $shift = DB::table('shifts')->where('id', $ouvert->shift_id)->whereNull('deleted_at')->lockForUpdate()->first();

            // Supprimé, réaffecté ou déplacé depuis la publication : le shift cédé n'est plus celui qui a été mis à disposition.
            if ($shift === null || (int) $shift->user_id !== (int) $ouvert->titulaire_id || (int) $shift->store_id !== $demande->storeId) {
                throw $this->refus('shift_claim.error_shift_changed');
            }

            if ((int) $shift->user_id === $candidatId) {
                throw $this->refus('shift_claim.error_own_shift');
            }
        }

        // L'acteur de l'écriture est celui qui approuve : le service du noyau exige son droit sur les shifts du magasin.
        $acteurId = $this->acteur($demande->id) ?? throw $this->refus('shift_claim.error_write_forbidden');

        // Garde de concurrence : un seul passage `ouvert` -> `pourvu`, même sans verrou de ligne (SQLite).
        $touchees = DB::table(Ouverts::TABLE)->where('id', $ouvertId)->where('statut', Ouverts::OUVERT)
            ->update(['statut' => Ouverts::POURVU, 'attribue_a' => $candidatId, 'clos_le' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);

        if ($touchees !== 1) {
            throw $this->refus('shift_claim.error_not_open');
        }

        try {
            $shiftId = $cede ? $this->reassigner($acteurId, (int) $ouvert->shift_id, $candidatId) : $this->creer($acteurId, $ouvert, $candidatId);
        } catch (EcritureRefusee $e) {
            // Droit manquant : message du bundle ; sinon (chevauchement, absence...) le message, déjà traduit, du noyau.
            throw $e->nonAutorise ? $this->refus('shift_claim.error_write_forbidden') : ValidationException::withMessages(['action' => $this->message($e)]);
        }

        DB::table(Ouverts::TABLE)->where('id', $ouvertId)->update(['shift_id' => $shiftId]);
        DB::table(Ouverts::CANDIDATURES)->where('demande_id', $demande->id)->update(['statut' => Statut::Approuvee->value]);

        // Les autres candidatures du même ouvert sont refusées par le moteur (historique et notification de leurs auteurs
        // compris), AVANT d'enregistrer l'événement post-commit : un échec ici annule toute l'approbation (voir `clore()`).
        $this->clore($acteurId, $ouvertId, $demande->id);

        $magasinId = $demande->storeId;

        // Après le commit de la transaction du moteur seulement : un échec ultérieur ne laisse ni événement ni message fantôme.
        DB::afterCommit(function () use ($shiftId, $magasinId, $candidatId): void {
            Event::dispatch(new ShiftOuvertClos($shiftId, $magasinId, $candidatId));
        });
    }

    /**
     * Refuse les autres candidatures en attente du même ouvert, par le service de clôture du noyau (jamais par écriture
     * directe). Le hook tourne dans la transaction du moteur, après le passage de la candidature à `approuvee` et de l'ouvert à
     * `pourvu` : si le noyau refuse la clôture (l'approbateur ne peut pas refuser l'une de ces demandes, par exemple parce qu'il en est
     * lui-même l'auteur), on lève une erreur de validation et le moteur annule TOUT, approbation comprise. Aucun état
     * intermédiaire : soit shift attribué ET perdantes refusées, soit rien. Le noyau vérifie les droits sur toutes les demandes
     * avant d'en refuser une, donc un refus ne laisse pas de clôture partielle ; la transaction couvre aussi les pannes
     * imprévues. Une candidature décidée entre-temps est ignorée par le noyau.
     */
    private function clore(int $acteurId, int $ouvertId, int $demandeRetenueId): void
    {
        try {
            app(ClotureDemandes::class)->clore(
                $acteurId,
                self::TYPE_ID,
                'ouvert',
                $ouvertId,
                $demandeRetenueId,
                __('shift_claim.auto_refusal'),
            );
        } catch (ClotureRefusee $e) {
            throw $this->refus($e->nonAutorise ? 'shift_claim.error_close_forbidden' : 'shift_claim.error_close_failed');
        }
    }

    private function creer(int $acteurId, object $ouvert, int $candidatId): int
    {
        $donnees = [
            'store_id' => (int) $ouvert->store_id,
            'user_id' => $candidatId,
            'date' => (string) $ouvert->date_locale,
            'heure_debut' => (string) $ouvert->heure_debut,
            'heure_fin' => (string) $ouvert->heure_fin,
        ];

        foreach (['shift_type_id', 'pause_minutes', 'notes'] as $cle) {
            $ouvert->{$cle} !== null && $donnees[$cle] = $ouvert->{$cle};
        }

        return app(EcritureShifts::class)->creer($acteurId, $donnees);
    }

    private function reassigner(int $acteurId, int $shiftId, int $candidatId): int
    {
        app(EcritureShifts::class)->reassigner($acteurId, $shiftId, $candidatId);

        return $shiftId;
    }

    /** Auteur du changement en cours : le moteur le trace dans l'historique de la demande avant d'appeler le hook. */
    private function acteur(int $demandeId): ?int
    {
        $acteur = DB::table('demande_evenements')->where('demande_id', $demandeId)->orderByDesc('id')->value('acteur_id');

        return $acteur === null ? null : (int) $acteur;
    }

    private function message(EcritureRefusee $e): string
    {
        $premier = array_values($e->erreurs)[0] ?? '';

        return $premier !== '' ? $premier : $e->getMessage();
    }

    private function refus(string $cle): ValidationException
    {
        return ValidationException::withMessages(['action' => __($cle)]);
    }
}
