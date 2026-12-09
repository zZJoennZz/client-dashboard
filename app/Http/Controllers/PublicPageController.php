<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\MembershipPlan;
use App\Models\PlatformSetting;
use App\Services\StripePaymentService;
use Illuminate\Contracts\View\View;

class PublicPageController extends Controller
{
    public function home(): View
    {
        $featuredBusinesses = Business::query()
            ->where('is_active', true)
            ->where('is_published', true)
            ->where('is_featured', true)
            ->where('directory_visibility', 'public')
            ->with('categories')
            ->orderBy('company_name')
            ->limit(3)
            ->get()
            ->map(fn (Business $business): array => [
                'name' => $business->company_name,
                'slug' => $business->slug,
                'category' => $business->categories->firstWhere('pivot.is_primary', true)?->name
                    ?? data_get($business->settings, 'category', 'Local business'),
                'description' => $business->short_description ?: $business->description ?: $business->tagline,
            ])
            ->all();
        $membership = $this->membershipDetails();
        $plans = $this->activePlans();

        return view('pages.home', compact('featuredBusinesses', 'membership', 'plans'));
    }

    public function benefits(): View
    {
        return view('pages.benefits');
    }

    public function pricing(): View
    {
        $membership = $this->membershipDetails();
        $plans = $this->activePlans();

        return view('pages.pricing', compact('membership', 'plans'));
    }

    public function contact(): View
    {
        return view('pages.contact');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activePlans(): array
    {
        return MembershipPlan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MembershipPlan $plan): array => $plan->toTierArray())
            ->all();
    }

    /**
     * @return array{amount: mixed, currency_symbol: string, period: string, price_label: string, stripe_configured: bool}
     */
    private function membershipDetails(): array
    {
        $membership = config('membership');
        $membership['amount'] = PlatformSetting::getValue('membership.amount', $membership['amount']);
        $membership['currency_symbol'] = PlatformSetting::getValue('membership.currency_symbol', $membership['currency_symbol']);
        $membership['period'] = PlatformSetting::getValue('membership.period', $membership['period']);

        $defaultPlan = MembershipPlan::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->first();

        $amount = $membership['amount'];
        if (! is_numeric($amount) && $defaultPlan !== null) {
            $planAmount = $defaultPlan->priceForInterval('month') ?? $defaultPlan->priceForInterval('year');
            if (is_numeric($planAmount) && (float) $planAmount > 0) {
                $amount = $planAmount;
                $membership['amount'] = $planAmount;
                $membership['period'] = $defaultPlan->priceForInterval('month') !== null ? 'month' : 'year';
            }
        }

        $membership['price_label'] = is_numeric($amount)
            ? $membership['currency_symbol'].number_format((float) $amount, 2).' / '.$membership['period']
            : 'Pricing coming soon';
        $membership['stripe_configured'] = app(StripePaymentService::class)->isConfigured();

        return $membership;
    }
}
