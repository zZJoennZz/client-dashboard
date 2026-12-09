<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\StripePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class MemberBillingController extends Controller
{
    public function checkoutMembership(Request $request, StripePaymentService $stripe): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('membership_plans', 'id')->where('is_active', true)],
            'billing_interval' => ['required', Rule::in(['month', 'year', 'monthly', 'yearly'])],
            'business_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $business = $this->resolveManageableBusiness($user, $data['business_id'] ?? null);
        $plan = MembershipPlan::query()->where('is_active', true)->findOrFail($data['plan_id']);
        $interval = MembershipPlan::normalizeInterval($data['billing_interval']);

        if (! $plan->supportsInterval($interval)) {
            throw ValidationException::withMessages([
                'billing_interval' => 'The selected tier does not offer '.$interval.'ly billing.',
            ]);
        }

        $membership = $business->memberships()->with('plan')->latest()->first();

        if ($membership && $membership->status === 'active' && $membership->isLockedIn()) {
            $currentPrice = $membership->plan?->priceForInterval($membership->billing_interval ?: 'month');
            $targetPrice = $plan->priceForInterval($interval);

            if ($currentPrice !== null && $targetPrice !== null && Order::amountInCents($targetPrice) < Order::amountInCents($currentPrice)) {
                throw ValidationException::withMessages([
                    'plan_id' => sprintf(
                        'Your current plan is locked in until %s. You can upgrade to a higher tier, but downgrades are not permitted during the lock-in period.',
                        $membership->lock_in_ends_at->format('M j, Y')
                    ),
                ]);
            }
        }

        if (! $membership) {
            $membership = Membership::query()->create([
                'business_id' => $business->id,
                'plan_id' => $plan->id,
                'billing_interval' => $interval,
                'status' => 'pending_activation',
                'payment_status' => 'unpaid',
                'lock_in_months' => (int) ($plan->lock_in_months ?? 0),
                'metadata' => [
                    'payment_provider' => 'stripe',
                    'payment_mode' => 'checkout_pending',
                ],
            ]);
        }

        $session = $stripe->createMembershipCheckoutSession(
            $business,
            $user,
            $membership,
            $plan,
            $interval,
            route('dashboard.billing.membership.success').'?session_id={CHECKOUT_SESSION_ID}',
            route('dashboard.spa', ['path' => 'membership']).'?checkout=cancelled',
        );

        return response()->json([
            'url' => $session['url'],
            'session_id' => $session['id'],
        ]);
    }

    public function membershipSuccess(Request $request, StripePaymentService $stripe): RedirectResponse
    {
        $sessionId = (string) $request->query('session_id', '');
        if ($sessionId === '') {
            return redirect('/dashboard/membership?checkout=missing');
        }

        /** @var User $user */
        $user = $request->user();
        $businessIds = $user->businesses()
            ->wherePivot('status', 'active')
            ->pluck('clients.id')
            ->all();

        $membership = Membership::query()
            ->where('stripe_checkout_session_id', $sessionId)
            ->first();

        if ($membership && ! in_array($membership->business_id, $businessIds, true) && ! $user->isSuperAdmin()) {
            abort(403);
        }

        try {
            $completed = $stripe->completeMembershipCheckoutSession($sessionId, $user);
        } catch (Throwable $exception) {
            Log::warning('Membership Stripe success verification failed.', [
                'session_id' => $sessionId,
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);

            return redirect('/dashboard/membership?checkout=failed&reason='.urlencode('Stripe could not confirm the payment. No membership charge should be considered successful until confirmation appears.'));
        }

        if (! in_array($completed->business_id, $businessIds, true) && ! $user->isSuperAdmin()) {
            abort(403);
        }

        return redirect('/dashboard/membership?checkout=success');
    }

    public function cancelMembership(Request $request, StripePaymentService $stripe): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['sometimes', 'nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $business = $this->resolveManageableBusiness($user, $data['business_id'] ?? null);
        $membership = $business->memberships()->latest()->first();

        if (! $membership) {
            throw ValidationException::withMessages([
                'membership' => 'No membership record was found for this business.',
            ]);
        }

        $updated = $stripe->cancelMembership($membership, $user, $data['reason'] ?? null);

        return response()->json([
            'message' => $updated->cancel_at_period_end && $updated->status === 'active'
                ? 'Your membership is scheduled to cancel at the end of the current billing period.'
                : 'Your membership has been cancelled.',
            'membership' => [
                'status' => $updated->status,
                'cancel_at_period_end' => (bool) $updated->cancel_at_period_end,
                'cancelled_at' => $updated->cancelled_at?->toDateTimeString(),
            ],
        ]);
    }

    public function billingPortal(Request $request, StripePaymentService $stripe): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $business = $this->resolveManageableBusiness($user, $data['business_id'] ?? null);

        $url = $stripe->createBillingPortalSession(
            $business,
            route('dashboard.spa', ['path' => 'membership'])
        );

        return response()->json(['url' => $url]);
    }

    public function checkoutAddon(Request $request, StripePaymentService $stripe): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')->whereNull('deleted_at')],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'business_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $business = $this->resolveMemberBusiness($user, $data['business_id'] ?? null);
        $service = Service::query()->findOrFail($data['service_id']);
        $quantity = (int) ($data['quantity'] ?? 1);

        $session = $stripe->createServiceOrderCheckoutSession(
            $business,
            $user,
            $service,
            $quantity,
            $data['notes'] ?? null,
            route('dashboard.addons.success').'?session_id={CHECKOUT_SESSION_ID}',
            route('dashboard.spa', ['path' => 'addons']).'?checkout=cancelled',
        );

        return response()->json([
            'url' => $session['url'],
            'session_id' => $session['id'],
            'order_id' => $session['order']->id,
            'order_number' => $session['order']->order_number,
        ]);
    }

    public function addonSuccess(Request $request, StripePaymentService $stripe): RedirectResponse
    {
        $sessionId = (string) $request->query('session_id', '');
        if ($sessionId === '') {
            return redirect('/dashboard/addons?checkout=missing');
        }

        /** @var User $user */
        $user = $request->user();
        $businessIds = $user->businesses()
            ->wherePivot('status', 'active')
            ->pluck('clients.id')
            ->all();

        $order = Order::query()
            ->where('stripe_checkout_session_id', $sessionId)
            ->first();

        if ($order && ! in_array($order->business_id, $businessIds, true) && ! $user->isSuperAdmin()) {
            abort(403);
        }

        try {
            $completed = $stripe->completeOrderCheckoutSession($sessionId, $user);
        } catch (Throwable $exception) {
            Log::warning('Add-on Stripe success verification failed.', [
                'session_id' => $sessionId,
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);

            return redirect('/dashboard/addons?checkout=failed&reason='.urlencode('Stripe could not confirm the payment. Return to your add-ons and retry; do not retry if a pending payment is already recorded.'));
        }

        if (! in_array($completed->business_id, $businessIds, true) && ! $user->isSuperAdmin()) {
            abort(403);
        }

        return redirect('/dashboard/addons?checkout=success&order='.urlencode($completed->order_number));
    }

    private function resolveManageableBusiness(User $user, ?int $businessId = null): Business
    {
        $query = $user->businesses()
            ->wherePivot('status', 'active')
            ->where(function ($pivot): void {
                $pivot->whereIn('business_user.role', ['owner', 'admin'])
                    ->orWhereIn('business_user.access_level', ['owner', 'admin']);
            })
            ->orderByPivot('is_primary', 'desc');

        if ($businessId !== null) {
            $query->where('clients.id', $businessId);
        }

        $business = $query->first();
        if (! $business) {
            throw ValidationException::withMessages([
                'business' => 'Only a business owner or administrator can manage membership billing.',
            ]);
        }

        return $business;
    }

    private function resolveMemberBusiness(User $user, ?int $businessId = null): Business
    {
        $query = $user->businesses()
            ->wherePivot('status', 'active')
            ->orderByPivot('is_primary', 'desc');

        if ($businessId !== null) {
            $query->where('clients.id', $businessId);
        }

        $business = $query->first();
        if (! $business) {
            throw ValidationException::withMessages([
                'business' => 'An active business association is required to purchase add-ons.',
            ]);
        }

        return $business;
    }
}
