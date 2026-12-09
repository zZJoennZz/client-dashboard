<?php

namespace App\Enums;

enum MemberAddonStatus: string
{
    case Active = 'active';
    case PendingPayment = 'pending_payment';
    case PendingQuote = 'pending_quote';
    case Quoted = 'quoted';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
