<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim;

use Kintai\Contract\Notifications\TypeDeNotification;

/** Type de notification « shift ouvert » (identifiant global `shift-claim:ouvert`) : publication, retrait, shift pourvu ; réglable dans les préférences. */
final class TypeOuvert implements TypeDeNotification
{
    public function cle(): string
    {
        return 'ouvert';
    }

    public function libelle(): string
    {
        return 'shift_claim.notif_type';
    }
}
