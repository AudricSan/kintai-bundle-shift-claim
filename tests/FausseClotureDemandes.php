<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Support\Facades\DB;
use Kintai\Contract\Demandes\ClotureDemandes;
use Kintai\Contract\Demandes\ClotureRefusee;

/**
 * Faux service de clôture du contrat (révision 6) : garde les appels et reproduit ce que fait le moteur du noyau, vu du
 * bundle (les demandes `en_attente` dont `donnees[$cleDonnee]` vaut la valeur, sauf `$sauf`, passent à `refusee` dans le miroir).
 * `$refus` simule le refus du noyau (droit manquant) : rien n'est alors clos.
 */
final class FausseClotureDemandes implements ClotureDemandes
{
    /** @var list<array{acteur: int, type: string, cle: string, valeur: int|string, sauf: ?int, commentaire: ?string}> */
    public array $appels = [];

    public ?ClotureRefusee $refus = null;

    public function clore(int $acteurId, string $typeId, string $cleDonnee, int|string $valeur, ?int $sauf = null, ?string $commentaire = null): int
    {
        $this->appels[] = ['acteur' => $acteurId, 'type' => $typeId, 'cle' => $cleDonnee, 'valeur' => $valeur, 'sauf' => $sauf, 'commentaire' => $commentaire];

        if ($this->refus !== null) {
            throw $this->refus;
        }

        // La table du bundle est le miroir de la clé `ouvert` des données.
        return DB::table('shift_claim_candidatures')
            ->where('ouvert_id', $valeur)->where('statut', 'en_attente')
            ->when($sauf !== null, fn ($q) => $q->where('demande_id', '!=', $sauf))
            ->update(['statut' => 'refusee']);
    }
}
