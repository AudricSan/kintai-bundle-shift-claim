<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Http;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Kintai\Bundles\ShiftClaim\Ouverts;

/**
 * Page des shifts ouverts : liste (limitée aux magasins de l'utilisateur), publication et retrait. Les droits par magasin
 * sont revérifiés dans `Ouverts` (le middleware du noyau ne dit que « détenue quelque part »). La candidature elle-même est une
 * demande du moteur (`/demandes`), l'approbation aussi.
 */
final class OuvertsController
{
    public function __construct(private readonly Factory $vues) {}

    public function index(Request $request): View
    {
        $userId = (int) $request->user()?->id;

        return $this->vues->first(['shift-claim::ouverts'], [
            'ouverts' => Ouverts::visiblesPour($userId),
            'magasins' => Ouverts::magasinsDePublication($userId),
        ]);
    }

    public function publier(Request $request): RedirectResponse
    {
        Ouverts::publier((int) $request->user()?->id, $request->only(['store_id', 'date', 'heure_debut', 'heure_fin', 'pause_minutes', 'notes', 'shift_id']));

        return redirect()->route('bundle.shift-claim.index')->with('statut', __('shift_claim.published'));
    }

    public function retirer(Request $request): RedirectResponse
    {
        Ouverts::retirer((int) $request->user()?->id, (int) $request->route('ouvert'));

        return redirect()->route('bundle.shift-claim.index')->with('statut', __('shift_claim.withdrawn'));
    }
}
