<?php

namespace App\Enums;

enum AddonPricingType: string
{
    case OneTime = 'one_time';
    case MonthlyLockin = 'monthly_lockin';
    case MonthlySetupFee = 'monthly_setup_fee';
    case Rfq = 'rfq';
}
