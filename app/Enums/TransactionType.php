<?php

namespace App\Enums;

enum TransactionType: string
{
    case SubscriptionRenewal = 'subscription_renewal';
    case AddonOneTime = 'addon_one_time';
    case AddonSetupFee = 'addon_setup_fee';
    case AddonMonthly = 'addon_monthly';
    case AddonRfq = 'addon_rfq';
}
