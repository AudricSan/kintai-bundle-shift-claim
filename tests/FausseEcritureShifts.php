<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Support\Facades\DB;
use Kintai\Contract\Shifts\EcritureRefusee;
use Kintai\Contract\Shifts\EcritureShifts;
use LogicException;

/**
 * Double du service du noyau : enregistre les appels `creer` et `reassigner`, écrit dans `shifts` comme lui (et refuse un
 * chevauchement d'horaires avec un autre shift du destinataire), et peut refuser l'acteur.
 */
final class FausseEcritureShifts implements EcritureShifts
{
    /** @var list<array{string, int, array<string, mixed>|int}> opération, acteur, données ou destinataire */
    public array $appels = [];

    /** L'acteur n'a pas le droit d'écrire les shifts. */
    public bool $nonAutorise = false;

    public function creer(int $acteurId, array $donnees): int
    {
        $this->appels[] = ['creer', $acteurId, $donnees];
        $this->exigerDroit();

        $debut = $donnees['date'].' '.$donnees['heure_debut'].':00';
        $fin = $donnees['date'].' '.$donnees['heure_fin'].':00';

        if ($this->chevauche((int) $donnees['user_id'], $debut, $fin, 0)) {
            throw new EcritureRefusee('Chevauchement.', ['chevauchement' => 'Ce shift chevauche un autre shift de l\'employé.']);
        }

        return (int) DB::table('shifts')->insertGetId([
            'store_id' => $donnees['store_id'], 'user_id' => $donnees['user_id'], 'debut_utc' => $debut, 'fin_utc' => $fin,
            'date_locale' => $donnees['date'], 'duree_minutes' => 480, 'notes' => $donnees['notes'] ?? null, 'created_by' => $acteurId,
        ]);
    }

    public function modifier(int $acteurId, int $shiftId, array $donnees): void
    {
        throw new LogicException('Non utilisé par le bundle.');
    }

    public function reassigner(int $acteurId, int $shiftId, int $utilisateurId): void
    {
        $this->appels[] = ['reassigner', $acteurId, $utilisateurId];
        $this->exigerDroit();

        $shift = DB::table('shifts')->where('id', $shiftId)->first();

        if ($shift === null) {
            throw new EcritureRefusee('Shift introuvable.', ['shift' => 'Shift introuvable.']);
        }

        if ($this->chevauche($utilisateurId, (string) $shift->debut_utc, (string) $shift->fin_utc, $shiftId)) {
            throw new EcritureRefusee('Chevauchement.', ['chevauchement' => 'Ce shift chevauche un autre shift de l\'employé.']);
        }

        DB::table('shifts')->where('id', $shiftId)->update(['user_id' => $utilisateurId]);
    }

    public function echanger(int $acteurId, int $shiftIdA, int $shiftIdB): void
    {
        throw new LogicException('Non utilisé par le bundle.');
    }

    public function supprimer(int $acteurId, int $shiftId): void
    {
        throw new LogicException('Non utilisé par le bundle.');
    }

    private function exigerDroit(): void
    {
        if ($this->nonAutorise) {
            throw new EcritureRefusee('Écriture non autorisée.', [], true);
        }
    }

    private function chevauche(int $utilisateurId, string $debut, string $fin, int $sauf): bool
    {
        return DB::table('shifts')->where('user_id', $utilisateurId)->where('id', '!=', $sauf)->whereNull('deleted_at')
            ->where('debut_utc', '<', $fin)->where('fin_utc', '>', $debut)->exists();
    }
}
