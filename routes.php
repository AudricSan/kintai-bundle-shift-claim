<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kintai\Bundles\ShiftClaim\Http\OuvertsController;

// Chargé dans le groupe du noyau : préfixe /extensions/shift-claim, noms bundle.shift-claim.*, middlewares web, auth et bundle.
// La candidature et son approbation sont les écrans du moteur de demandes du noyau (/demandes) ; ici, seulement les shifts
// ouverts. Le middleware ne dit que « droit détenu quelque part » : le droit par magasin est revérifié par `Ouverts`.
Route::get('/ouverts', [OuvertsController::class, 'index'])->middleware('permission:shift_claim.view')->name('index');
Route::post('/ouverts', [OuvertsController::class, 'publier'])->middleware('permission:shift_claim.publish')->name('ouverts.publier');
Route::post('/ouverts/{ouvert}/retirer', [OuvertsController::class, 'retirer'])->middleware('permission:shift_claim.publish')->whereNumber('ouvert')->name('ouverts.retirer');
