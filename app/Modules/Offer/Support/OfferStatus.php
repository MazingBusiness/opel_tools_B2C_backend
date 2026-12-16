<?php

namespace App\Modules\Offer\Support;

enum OfferStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Paused = 'paused';
    case Ended = 'ended';
}
