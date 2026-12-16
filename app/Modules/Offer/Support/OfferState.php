<?php

namespace App\Modules\Offer\Support;

/** What the admin set. The shown status also depends on the schedule (see OfferStatus). */
enum OfferState: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Paused = 'paused';
    case Ended = 'ended';
}
