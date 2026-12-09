<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\StripePaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Throwable;

class RegistrationController extends Controller implements CreatesNewUsers
{
    public function __construct(
        private StripePaymentService $stripe,
    ) {}

    /**
     * Validate registration data and create the account, business, and membership.
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        $data = Validator::make($input, [
            'company_name' => ['required', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'url', 'max:255'],
            'category' => ['required', 'string', 'max:100'],
            'category_other' => ['required_if:category,Other', 'nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:30'],
            'plan_id' => ['nullable', 'integer', Rule::exists('membership_plans', 'id')->where('is_active', true)],
            'billing_interval' => ['nullable', Rule::in(['month', 'year', 'monthly', 'yearly'])],
            'password' => ['required', 'confirmed', Password::min(8)],
            'terms' => ['accepted'],
        ])->validate();

        if ($data['category'] === 'Other') {
            $data['category'] = $data['category_other'];
        }
        unset($data['category_other']);

        [$user, $business, $membership, $plan, $interval] = DB::transaction(function () use ($data): array {
            $user = User::create([
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => true,
            ]);

            $fullName = trim($data['first_name'].' '.$data['last_name']);
            $user->profile()->create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'] ?? null,
            ]);

            $business = Business::create([
                'company_name' => $data['company_name'],
                'slug' => $this->uniqueBusinessSlug($data['company_name']),
                'description' => $data['description'] ?? null,
                'contact_name' => $fullName,
                'contact_email' => $data['email'],
                'contact_phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'address_line_1' => $data['address_line_1'] ?? null,
                'city' => $data['city'] ?? null,
                'state' => $data['state'] ?? null,
                'postal_code' => $data['postal_code'] ?? null,
                'country' => 'US',
                'status' => 'active',
                'is_active' => true,
                'is_published' => false,
                'directory_visibility' => 'private',
                'settings' => [
                    'category' => $data['category'],
                ],
            ]);
            $categoryName = trim($data['category']);
            $category = BusinessCategory::query()->firstOrCreate(
                ['name' => $categoryName],
                ['slug' => $this->uniqueCategorySlug(Str::slug($categoryName) ?: 'category')]
            );
            $business->categories()->attach($category->id, ['is_primary' => true]);

            $business->users()->attach($user->id, [
                'role' => 'owner',
                'access_level' => 'owner',
                'status' => 'active',
                'is_primary' => true,
                'accepted_at' => now(),
            ]);

            $plan = isset($data['plan_id'])
                ? MembershipPlan::query()->where('is_active', true)->findOrFail($data['plan_id'])
                : $this->registrationPlan();

            $requestedInterval = MembershipPlan::normalizeInterval((string) ($data['billing_interval'] ?? $plan->billing_interval ?: 'month'));
            $interval = $plan->supportsInterval($requestedInterval)
                ? $requestedInterval
                : ($plan->supportsInterval('month') ? 'month' : 'year');

            $selectedPrice = $plan->priceForInterval($interval);
            $requiresStripeCheckout = $this->stripe->isConfigured()
                && $selectedPrice !== null
                && Order::amountInCents($selectedPrice) > 0;

            $lockInMonths = max(0, (int) ($plan->lock_in_months ?? 0));

            if ($requiresStripeCheckout) {
                $membership = Membership::create([
                    'business_id' => $business->id,
                    'plan_id' => $plan->id,
                    'billing_interval' => $interval,
                    'status' => 'pending_activation',
                    'payment_status' => 'unpaid',
                    'lock_in_months' => $lockInMonths,
                    'metadata' => [
                        'payment_provider' => 'stripe',
                        'payment_mode' => 'checkout_pending',
                    ],
                ]);
            } else {
                $now = now();
                $membership = Membership::create([
                    'business_id' => $business->id,
                    'plan_id' => $plan->id,
                    'billing_interval' => $interval,
                    'status' => 'active',
                    'payment_status' => 'paid',
                    'start_date' => $now->toDateString(),
                    'activated_at' => $now,
                    'lock_in_months' => $lockInMonths,
                    'lock_in_ends_at' => $lockInMonths > 0 ? $now->copy()->addMonths($lockInMonths) : null,
                    'metadata' => [
                        'payment_provider' => 'placeholder',
                        'payment_mode' => 'simulated',
                        'note' => 'No payment was collected. Stripe checkout was not invoked for this plan.',
                    ],
                ]);
            }

            return [$user, $business, $membership, $plan, $interval];
        });

        if ($membership->status === 'pending_activation' && $this->stripe->isConfigured()) {
            try {
                $checkout = $this->stripe->createMembershipCheckoutSession(
                    $business,
                    $user,
                    $membership,
                    $plan,
                    $interval,
                    route('dashboard.billing.membership.success').'?session_id={CHECKOUT_SESSION_ID}',
                    route('dashboard.spa', ['path' => 'membership']).'?checkout=cancelled',
                );
                if (request()->hasSession()) {
                    request()->session()->put('stripe_checkout_redirect', $checkout['url']);
                }
            } catch (Throwable $exception) {
                Log::warning('Unable to start Stripe checkout immediately after registration.', [
                    'business_id' => $business->id,
                    'membership_id' => $membership->id,
                    'error' => $exception->getMessage(),
                ]);
                if (request()->hasSession()) {
                    request()->session()->flash('payment_error', [
                        'type' => 'membership',
                        'message' => 'Your account was created, but Stripe checkout could not be started. Please complete membership payment from the Membership page.',
                        'membership_id' => $membership->id,
                    ]);
                    request()->session()->flash('stripe_checkout_retry', route('dashboard.spa', ['path' => 'membership']).'?checkout=retry');
                }
            }
        }

        return $user;
    }

    private function uniqueBusinessSlug(string $companyName): string
    {
        $baseSlug = Str::slug($companyName) ?: 'roanoke-business';
        $slug = $baseSlug;
        $suffix = 2;

        while (Business::query()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    private function uniqueCategorySlug(string $baseSlug): string
    {
        $slug = $baseSlug;
        $suffix = 2;

        while (BusinessCategory::query()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix++;
        }

        return $slug;
    }

    private function registrationPlan(): MembershipPlan
    {
        $plan = MembershipPlan::query()
            ->where('is_active', true)
            ->where('is_default', true)
            ->first();

        if ($plan !== null) {
            return $plan;
        }

        $plan = MembershipPlan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        if ($plan !== null) {
            return $plan;
        }

        $configuredAmount = PlatformSetting::getValue('membership.amount', config('membership.amount'));
        $configuredPeriod = MembershipPlan::normalizeInterval(
            (string) PlatformSetting::getValue('membership.period', config('membership.period', 'year'))
        );
        $price = is_numeric($configuredAmount) ? max(0, (float) $configuredAmount) : 0;

        return MembershipPlan::query()->updateOrCreate(
            ['slug' => 'rediscover-roanoke'],
            [
                'name' => 'The Argyle Buzz Membership',
                'description' => 'Local business growth initiative membership.',
                'features' => [
                    'A business profile in the local directory',
                    'A place in a connected community of local owners',
                    'Monthly marketing reports and educational resources',
                ],
                'price' => $price,
                'monthly_price' => $configuredPeriod === 'month' ? $price : null,
                'yearly_price' => $configuredPeriod === 'year' ? $price : null,
                'currency' => 'USD',
                'billing_interval' => $configuredPeriod,
                'is_active' => true,
                'is_default' => true,
                'trial_days' => 0,
                'lock_in_months' => 0,
                'sort_order' => 0,
            ]
        );
    }
}
