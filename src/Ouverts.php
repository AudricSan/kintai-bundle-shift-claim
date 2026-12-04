<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Demandes\Statut;
use Kintai\Contract\Droits\DroitsMagasin;
use Kintai\Contract\Evenements\ShiftOuvertClos;
use Kintai\Contract\Notifications\Notificateur;
use Throwable;

/**
 * Shifts ouverts (table `shift_claim_ouverts`) : publication, retrait, liste, et lecture partagée avec le type de demande.
 * Le noyau n'a pas de shift sans titulaire : un ouvert est une donnée du bundle, le vrai shift n'est écrit qu'à l'attribution
 * (voir `TypeCandidature`). Les tables du noyau (`shifts`, `stores`, `store_user`) sont lues par requêtes, jamais écrites.
 */
final class Ouverts
{
    public const TABLE = 'shift_claim_ouverts';

    public const CANDIDATURES = 'shift_claim_candidatures';

    public const OUVERT = 'ouvert';

    public const POURVU = 'pourvu';

    public const RETIRE = 'retire';

    /** Plafond du texte de notes d'un shift ouvert. */
    private const NOTES_MAX = 500;

    private const CHEMIN = '/extensions/shift-claim/ouverts';

    /** Droits par magasin du noyau (contrat, révision 6) : le bundle ne lit pas les rôles lui-même. */
    private static function droits(): DroitsMagasin
    {
        return app(DroitsMagasin::class);
    }

    public static function trouver(int $id, bool $verrou = false): ?object
    {
        $requete = DB::table(self::TABLE)->where('id', $id);

        if ($verrou) {
            $requete->lockForUpdate();
        }

        return $requete->first();
    }

    /** Le shift a commencé (instants stockés en UTC). */
    public static function estPasse(object $ouvert): bool
    {
        return (string) $ouvert->debut_utc <= gmdate('Y-m-d H:i:s');
    }

    /**
     * Publie un shift ouvert : soit un créneau libre (`store_id`, `date`, `heure_debut`, `heure_fin`, facultatifs `shift_type_id`,
     * `pause_minutes`, `notes`), soit un shift existant mis à disposition (`shift_id`). Le gérant doit avoir `shift_claim.publish`
     * sur le magasin ; les membres du magasin qui peuvent candidater en sont prévenus.
     *
     * @param  array<string, mixed>  $donnees
     * @return int identifiant du shift ouvert
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function publier(int $acteurId, array $donnees): int
    {
        $ligne = trim((string) ($donnees['shift_id'] ?? '')) !== ''
            ? self::ligneDepuisShift($acteurId, (int) $donnees['shift_id'])
            : self::ligneDepuisCreneau($acteurId, $donnees);

        $id = (int) DB::table(self::TABLE)->insertGetId([
            ...$ligne,
            'statut' => self::OUVERT,
            'publie_par' => $acteurId,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $membres = DB::table('store_user')->where('store_id', $ligne['store_id'])->where('actif', true)->pluck('user_id')->map(intval(...))->all();
        $destinataires = array_values(array_filter(
            $membres,
            fn (int $uid): bool => $uid !== $acteurId && $uid !== (int) ($ligne['titulaire_id'] ?? 0) && self::droits()->peut($uid, 'shift_claim.request', (int) $ligne['store_id']),
        ));

        self::notifier($destinataires, 'shift_claim.notif_published', (object) $ligne);

        return $id;
    }

    /**
     * Retire un shift ouvert encore ouvert : les candidats en attente sont prévenus ; un shift cédé est « clos sans preneur »
     * (événement `ShiftOuvertClos`, émis après le commit).
     *
     * @throws AuthorizationException ouvert inconnu ou magasin hors du périmètre (même refus : aucune fuite)
     * @throws ValidationException ouvert déjà pourvu ou retiré
     */
    public static function retirer(int $acteurId, int $ouvertId): void
    {
        $ouvert = self::trouver($ouvertId);

        if ($ouvert === null || ! self::droits()->peut($acteurId, 'shift_claim.publish', (int) $ouvert->store_id)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($ouvert): void {
            $touchees = DB::table(self::TABLE)->where('id', $ouvert->id)->where('statut', self::OUVERT)
                ->update(['statut' => self::RETIRE, 'clos_le' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);

            if ($touchees !== 1) {
                throw ValidationException::withMessages(['ouvert' => __('shift_claim.error_not_open')]);
            }

            $candidats = self::candidatsEnAttente((int) $ouvert->id);

            DB::afterCommit(function () use ($ouvert, $candidats): void {
                self::notifier($candidats, 'shift_claim.notif_withdrawn', $ouvert);

                if ($ouvert->shift_id !== null) {
                    Event::dispatch(new ShiftOuvertClos((int) $ouvert->shift_id, (int) $ouvert->store_id, null));
                }
            });
        });
    }

    /**
     * Shifts ouverts à venir, des magasins de l'utilisateur (affecté, ou périmètre de publication), avec sa candidature.
     *
     * @return list<object{id: int, magasin: string, date_locale: string, heure_debut: string, heure_fin: string, notes: ?string, cede: bool, retirable: bool, ma_candidature: ?string}>
     */
    public static function visiblesPour(int $userId): array
    {
        // `null` = droit sur toute l'organisation (tous les magasins), sinon la liste des magasins concernés.
        $publication = self::droits()->magasinsPour($userId, 'shift_claim.publish')
            ?? DB::table('stores')->pluck('id')->map(intval(...))->all();
        $affectes = DB::table('store_user')->where('user_id', $userId)->where('actif', true)->pluck('store_id')->map(intval(...))->all();
        $magasins = array_values(array_unique([...$affectes, ...$publication]));

        if ($magasins === []) {
            return [];
        }

        $mes = DB::table(self::CANDIDATURES)->where('demandeur_id', $userId)->whereIn('statut', [Statut::EnAttente->value, Statut::Approuvee->value])->pluck('statut', 'ouvert_id');

        $resultat = [];

        foreach (DB::table(self::TABLE.' as o')->leftJoin('stores as s', 's.id', '=', 'o.store_id')
            ->whereIn('o.store_id', $magasins)->where('o.statut', self::OUVERT)->where('o.debut_utc', '>', gmdate('Y-m-d H:i:s'))
            ->orderBy('o.debut_utc')->orderBy('o.id')
            ->get(['o.id', 'o.store_id', 's.nom as magasin', 'o.date_locale', 'o.heure_debut', 'o.heure_fin', 'o.notes', 'o.shift_id']) as $ligne) {
            $resultat[] = (object) [
                'id' => (int) $ligne->id,
                'magasin' => (string) ($ligne->magasin ?? ''),
                'date_locale' => (string) $ligne->date_locale,
                'heure_debut' => (string) $ligne->heure_debut,
                'heure_fin' => (string) $ligne->heure_fin,
                'notes' => $ligne->notes,
                'cede' => $ligne->shift_id !== null,
                'retirable' => in_array((int) $ligne->store_id, $publication, true),
                'ma_candidature' => isset($mes[$ligne->id]) ? (string) $mes[$ligne->id] : null,
            ];
        }

        return $resultat;
    }

    /**
     * Magasins où l'utilisateur peut publier (pour le formulaire de la page).
     *
     * @return list<object{id: int, nom: string}>
     */
    public static function magasinsDePublication(int $userId): array
    {
        $requete = DB::table('stores')->orderBy('nom');

        $perimetre = self::droits()->magasinsPour($userId, 'shift_claim.publish');

        if ($perimetre !== null) {
            $requete->whereIn('id', $perimetre);
        }

        return array_values(array_map(fn (object $s): object => (object) ['id' => (int) $s->id, 'nom' => (string) $s->nom], $requete->get(['id', 'nom'])->all()));
    }

    /**
     * Candidats en attente (demande du moteur `en_attente`) d'un shift ouvert, sauf une demande.
     *
     * @return list<int>
     */
    public static function candidatsEnAttente(int $ouvertId, int $saufDemandeId = 0): array
    {
        return array_values(array_unique(array_map(intval(...), DB::table(self::CANDIDATURES)
            ->where('ouvert_id', $ouvertId)->where('statut', Statut::EnAttente->value)->where('demande_id', '!=', $saufDemandeId)
            ->pluck('demandeur_id')->all())));
    }

    /**
     * Prévient des utilisateurs d'un changement d'un shift ouvert. Appelé après coup : une panne d'envoi ne défait jamais
     * l'opération qui l'a déclenchée.
     *
     * @param  list<int>  $destinataires
     */
    public static function notifier(array $destinataires, string $titre, object $ouvert): void
    {
        if ($destinataires === []) {
            return;
        }

        try {
            $magasin = DB::table('stores')->where('id', $ouvert->store_id)->value('nom');

            app(Notificateur::class)->envoyer($destinataires, 'shift-claim:ouvert', $titre, [
                'date' => (string) $ouvert->date_locale,
                'start' => (string) $ouvert->heure_debut,
                'end' => (string) $ouvert->heure_fin,
                'store' => is_string($magasin) ? $magasin : '#'.$ouvert->store_id,
            ], self::CHEMIN);
        } catch (Throwable) {
            // Notification perdue : l'opération est déjà faite.
        }
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    private static function ligneDepuisCreneau(int $acteurId, array $donnees): array
    {
        $storeId = (int) ($donnees['store_id'] ?? 0);

        // Droit d'abord : un magasin hors périmètre n'apprend rien (ni existence, ni fuseau).
        if ($storeId <= 0 || ! self::droits()->peut($acteurId, 'shift_claim.publish', $storeId)) {
            throw new AuthorizationException;
        }

        $fuseau = DB::table('stores')->where('id', $storeId)->value('fuseau');

        if (! is_string($fuseau)) {
            throw ValidationException::withMessages(['store_id' => __('shift_claim.error_store')]);
        }

        $date = (string) ($donnees['date'] ?? '');
        $debut = (string) ($donnees['heure_debut'] ?? '');
        $fin = (string) ($donnees['heure_fin'] ?? '');
        $jour = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($jour === false || $jour->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date' => __('shift_claim.error_date')]);
        }

        foreach (['heure_debut' => $debut, 'heure_fin' => $fin] as $champ => $heure) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $heure) !== 1) {
                throw ValidationException::withMessages([$champ => __('shift_claim.error_time')]);
            }
        }

        if ($debut === $fin) {
            throw ValidationException::withMessages(['heure_fin' => __('shift_claim.error_duration')]);
        }

        // Fin avant début = le lendemain (nuit), comme le noyau.
        $zone = new DateTimeZone($fuseau);
        $debutUtc = CarbonImmutable::parse($date.' '.$debut, $zone)->utc();
        $finUtc = CarbonImmutable::parse(($fin < $debut ? $jour->modify('+1 day') : $jour)->format('Y-m-d').' '.$fin, $zone)->utc();

        if ($finUtc->lessThanOrEqualTo($debutUtc)) {
            throw ValidationException::withMessages(['heure_fin' => __('shift_claim.error_duration')]);
        }

        if ($debutUtc->format('Y-m-d H:i:s') <= gmdate('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['date' => __('shift_claim.error_past')]);
        }

        $pause = trim((string) ($donnees['pause_minutes'] ?? ''));
        $brut = intdiv($finUtc->getTimestamp() - $debutUtc->getTimestamp(), 60);

        if ($pause !== '' && (! ctype_digit($pause) || (int) $pause >= $brut)) {
            throw ValidationException::withMessages(['pause_minutes' => __('shift_claim.error_break')]);
        }

        $notes = trim((string) ($donnees['notes'] ?? ''));

        if (mb_strlen($notes) > self::NOTES_MAX) {
            throw ValidationException::withMessages(['notes' => __('shift_claim.error_notes')]);
        }

        $type = trim((string) ($donnees['shift_type_id'] ?? ''));

        return [
            'store_id' => $storeId,
            'date_locale' => $debutUtc->setTimezone($zone)->format('Y-m-d'),
            'heure_debut' => $debut,
            'heure_fin' => $fin,
            'debut_utc' => $debutUtc->format('Y-m-d H:i:s'),
            'fin_utc' => $finUtc->format('Y-m-d H:i:s'),
            'shift_type_id' => ctype_digit($type) ? (int) $type : null,
            'pause_minutes' => $pause === '' ? null : (int) $pause,
            'notes' => $notes === '' ? null : $notes,
        ];
    }

    /** @return array<string, mixed> */
    private static function ligneDepuisShift(int $acteurId, int $shiftId): array
    {
        $shift = DB::table('shifts')->where('id', $shiftId)->whereNull('deleted_at')->first();

        // Introuvable et hors périmètre : même message, un shift d'un autre magasin n'est pas révélé.
        if ($shift === null || ! self::droits()->peut($acteurId, 'shift_claim.publish', (int) $shift->store_id)) {
            throw ValidationException::withMessages(['shift_id' => __('shift_claim.error_shift_missing')]);
        }

        if ((string) $shift->debut_utc <= gmdate('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['shift_id' => __('shift_claim.error_past')]);
        }

        if (DB::table(self::TABLE)->where('shift_id', $shiftId)->where('statut', self::OUVERT)->exists()) {
            throw ValidationException::withMessages(['shift_id' => __('shift_claim.error_already_open')]);
        }

        $fuseau = (string) (DB::table('stores')->where('id', $shift->store_id)->value('fuseau') ?? 'UTC');
        $zone = new DateTimeZone($fuseau);

        return [
            'store_id' => (int) $shift->store_id,
            'date_locale' => (string) $shift->date_locale,
            'heure_debut' => CarbonImmutable::parse((string) $shift->debut_utc, 'UTC')->setTimezone($zone)->format('H:i'),
            'heure_fin' => CarbonImmutable::parse((string) $shift->fin_utc, 'UTC')->setTimezone($zone)->format('H:i'),
            'debut_utc' => (string) $shift->debut_utc,
            'fin_utc' => (string) $shift->fin_utc,
            'shift_type_id' => $shift->shift_type_id === null ? null : (int) $shift->shift_type_id,
            'pause_minutes' => (int) $shift->pause_minutes,
            'notes' => $shift->notes,
            'shift_id' => $shiftId,
            'titulaire_id' => (int) $shift->user_id,
        ];
    }
}
