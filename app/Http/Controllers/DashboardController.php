<?php

namespace App\Http\Controllers;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use App\Enums\TransactionType;
use App\Models\AddonProduct;
use App\Models\Business;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\MarketingActivity;
use App\Models\MemberActivity;
use App\Models\MemberAddon;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Report;
use App\Models\Resource;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StripePaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        if ($request->user()?->isSystemAdministrator()) {
            return redirect()->route('super-admin.spa');
        }

        return view('dashboard.index');
    }

    public function data(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->isAdministrator(), 403);
        $isSuperAdmin = $user->isSuperAdmin();
        $user->loadMissing(['profile', 'dashboardModulePermissions']);
        $moduleAccess = $user->dashboardModuleAccess();
        $canRead = fn (string $module): bool => $moduleAccess[$module]['read'];

        $businesses = $isSuperAdmin
            ? Business::query()
                ->with(['memberships' => fn ($query) => $query->with('plan')->latest(), 'categories', 'images'])
                ->orderBy('company_name')
                ->get()
            : $user->businesses()
                ->wherePivot('status', 'active')
                ->with(['memberships' => fn ($query) => $query->with('plan')->latest(), 'categories', 'images'])
                ->orderBy('company_name')
                ->get();

        $business = $isSuperAdmin
            ? null
            : ($businesses->first(fn (Business $business) => $business->pivot->is_primary)
                ?? $businesses->first());
        $businessIds = $businesses->modelKeys();
        $businessNames = $businesses->pluck('company_name', 'id');
        $eventBusinessOptions = ! $isSuperAdmin && $moduleAccess['events']['read'] && $moduleAccess['events']['write']
            ? $businesses
                ->filter(fn (Business $item): bool => in_array($item->pivot->role, ['owner', 'admin'], true)
                    || in_array($item->pivot->access_level, ['owner', 'admin'], true))
                ->map(fn (Business $item): array => ['id' => $item->id, 'name' => $item->company_name])
                ->values()
            : collect();
        $managedEventBusinessIds = $eventBusinessOptions->pluck('id')->all();

        $reportsQuery = Report::query()
            ->whereIn('business_id', $businessIds)
            ->latest('published_at');
        if (! $isSuperAdmin) {
            $reportsQuery->where('status', 'published')
                ->whereIn('visibility', ['member', 'public']);
        }
        $reports = $reportsQuery
            ->get(['id', 'business_id', 'title', 'description', 'reporting_period', 'reporting_period_start', 'reporting_period_end', 'file_name', 'file_size', 'published_at', 'status', 'visibility', 'file_path'])
            ->map(function (Report $report) use ($businessNames, $isSuperAdmin): array {
                $record = $report->toArray();
                unset($record['file_path']);
                $record['download_url'] = $report->file_path
                    ? route($isSuperAdmin ? 'super-admin.reports.download' : 'dashboard.files.reports', $report)
                    : null;

                return $this->withBusinessName($record, $businessNames);
            });

        $reportSubmissions = Report::query()
            ->where('created_by', $user->id)
            ->with('aiAnalysis:id,report_id,status')
            ->latest('submitted_at')
            ->get(['id', 'business_id', 'title', 'description', 'reporting_period', 'reporting_period_start', 'reporting_period_end', 'status', 'review_feedback', 'submitted_at', 'reviewed_at', 'file_name'])
            ->map(function (Report $report) use ($businessNames): array {
                $record = $this->withBusinessName($report->only([
                    'id', 'business_id', 'title', 'description', 'reporting_period', 'reporting_period_start', 'reporting_period_end', 'status',
                    'review_feedback', 'submitted_at', 'reviewed_at', 'file_name',
                ]), $businessNames);

                if ($report->status === 'published' && $report->aiAnalysis?->status === 'ready') {
                    $record['ai_summary_url'] = route('dashboard.reports.submissions.summary', $report);
                }

                return $record;
            });

        $eventsQuery = Event::query()
            ->with('business:id,company_name')
            ->orderBy('starts_at');
        if (! $isSuperAdmin) {
            $eventsQuery->where(function (Builder $query) use ($managedEventBusinessIds): void {
                $query->where(function (Builder $published): void {
                    $published->where('is_published', true)
                        ->whereIn('status', ['published', 'scheduled'])
                        ->where('ends_at', '>=', now());
                })->orWhere(function (Builder $draft) use ($managedEventBusinessIds): void {
                    $draft->whereIn('business_id', $managedEventBusinessIds)
                        ->where('status', 'draft')
                        ->where('is_published', false);
                });
            });
            if ($businessIds === []) {
                $eventsQuery->whereRaw('1 = 0');
            }
        }
        $events = $eventsQuery
            ->withCount(['registrations as active_registrations' => fn (Builder $query) => $query->whereIn('status', ['registered', 'confirmed'])])
            ->get(['id', 'business_id', 'title', 'description', 'location', 'starts_at', 'ends_at', 'status', 'is_published', 'capacity', 'registration_enabled', 'registration_deadline']);
        $registrations = $events->isEmpty()
            ? collect()
            : EventRegistration::query()
                ->where('user_id', $user->id)
                ->whereIn('event_id', $events->modelKeys())
                ->get()
                ->keyBy('event_id');
        $events = $events->map(function (Event $event) use ($businessNames, $registrations, $isSuperAdmin, $managedEventBusinessIds): array {
            $registration = $registrations->get($event->id);
            $record = $event->toArray();
            unset($record['business']);
            $record = $this->withBusinessName($record, $businessNames);
            $record['business_name'] = $event->business?->company_name;
            $record['registration'] = $registration?->only(['id', 'status']);
            $record['registration_url'] = route('dashboard.events.register', $event);
            $record['cancellation_url'] = $registration ? route('dashboard.events.cancel', $registration) : null;
            $record['can_register'] = ! $isSuperAdmin
                && $event->is_published
                && in_array($event->status, ['published', 'scheduled'], true)
                && $event->registration_enabled
                && (! $event->registration_deadline || $event->registration_deadline->isFuture())
                && ($event->capacity === null || $event->active_registrations < $event->capacity)
                && ! in_array($registration?->status, ['registered', 'confirmed'], true);
            $record['can_edit'] = in_array($event->business_id, $managedEventBusinessIds, true);

            return $record;
        });

        $resources = Resource::query()
            ->where(function (Builder $query) use ($businessIds): void {
                $query->whereNull('business_id')
                    ->orWhereIn('business_id', $businessIds);
            })
            ->when(! $isSuperAdmin, function (Builder $query): void {
                $query->where('status', 'published')
                    ->whereIn('visibility', ['member', 'public']);
            })
            ->orderByDesc('is_featured')
            ->latest('published_at')
            ->get(['id', 'business_id', 'title', 'description', 'content', 'resource_type', 'category', 'resource_group', 'tags', 'estimated_minutes', 'video_embed_url', 'file_name', 'is_featured', 'requires_acknowledgment', 'version', 'published_at', 'status', 'visibility', 'file_path', 'file_url'])
            ->map(function (Resource $resource) use ($businessNames, $isSuperAdmin, $businessIds): array {
                $record = $resource->toArray();
                unset($record['file_path']);
                $record['download_url'] = $resource->file_path
                    ? route($isSuperAdmin ? 'super-admin.resources.download' : 'dashboard.files.resources', $resource)
                    : null;
                $acknowledgment = $resource->requires_acknowledgment && ! $isSuperAdmin
                    ? $resource->acknowledgments()->whereIn('business_id', $businessIds)
                        ->where('version', $resource->version)->latest('acknowledged_at')->first()
                    : null;
                $record['acknowledged_at'] = $acknowledgment?->acknowledged_at;
                $record['acknowledgment_required'] = (bool) $resource->requires_acknowledgment;

                return $this->withBusinessName($record, $businessNames);
            });

        $marketingQuery = MarketingActivity::query()
            ->orderByRaw('scheduled_at IS NULL')
            ->orderBy('scheduled_at');
        if (! $isSuperAdmin) {
            $marketingQuery->whereIn('status', ['planned', 'scheduled', 'completed']);
        }
        $marketing = $marketingQuery
            ->get(['id', 'title', 'description', 'member_description', 'promotion_type', 'platforms', 'scheduled_at', 'completed_at', 'status']);

        $businessData = $canRead('business') ? $businesses->map(
            fn (Business $item): array => $this->businessData($item, $isSuperAdmin, $canRead('membership'))
        ) : collect();
        $membership = $business?->memberships->first();
        $activity = MemberActivity::query()
            ->with('business')
            ->where('user_id', $user->id)
            ->where(function (Builder $query) use ($businessIds): void {
                $query->whereNull('business_id')
                    ->orWhereIn('business_id', $businessIds);
            })
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (MemberActivity $item): array => [
                'id' => $item->id,
                'type' => $item->activity_type,
                'subject' => $item->subject_label,
                'business_name' => $item->business?->company_name,
                'created_at' => $item->created_at,
            ])
            ->reject(function (array $item) use ($canRead): bool {
                $module = match (true) {
                    str_contains($item['type'], 'report') => 'reports',
                    str_contains($item['type'], 'resource') => 'resources',
                    str_contains($item['type'], 'event') => 'events',
                    str_contains($item['type'], 'business') => 'business',
                    default => 'overview',
                };

                return ! $canRead($module);
            })
            ->values();
        $participationQuery = EventRegistration::query()
            ->with(['event.business'])
            ->where('user_id', $user->id);
        $participation = $participationQuery
            ->latest('registered_at')
            ->limit(30)
            ->get()
            ->map(fn (EventRegistration $registration): array => [
                'id' => $registration->id,
                'event_id' => $registration->event_id,
                'event' => $registration->event?->title,
                'business' => $registration->event?->business?->company_name,
                'starts_at' => $registration->event?->starts_at,
                'status' => $registration->status,
                'registered_at' => $registration->registered_at,
                'attended_at' => $registration->attended_at,
            ]);
        $engagementRegistrations = EventRegistration::query()
            ->where('user_id', $user->id);

        $attendanceHistory = MemberActivity::query()
            ->where('user_id', $user->id)
            ->where('activity_type', 'event_attended')
            ->latest()
            ->limit(30)
            ->get(['id', 'event_id', 'business_id', 'subject_label', 'created_at'])
            ->map(fn (MemberActivity $item): array => [
                'id' => $item->id,
                'event_id' => $item->event_id,
                'event' => $item->subject_label,
                'recorded_at' => $item->created_at,
            ]);

        $membershipPlans = MembershipPlan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MembershipPlan $plan): array => $plan->toTierArray())
            ->values();

        $addonServices = $canRead('addons')
            ? Service::query()
                ->where('status', 'available')
                ->orderByDesc('is_featured')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'description', 'price', 'currency', 'is_featured'])
                ->map(fn (Service $service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'slug' => $service->slug,
                    'description' => $service->description,
                    'price' => $service->price,
                    'currency' => $service->currency ?: 'USD',
                    'is_featured' => (bool) $service->is_featured,
                ])
                ->values()
            : collect();

        $addonOrders = $canRead('addons') && $businessIds !== []
            ? Order::query()
                ->whereIn('business_id', $businessIds)
                ->with(['items', 'business:id,company_name'])
                ->latest()
                ->limit(30)
                ->get()
                ->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'business_id' => $order->business_id,
                    'business_name' => $order->business?->company_name,
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    'total' => $order->total,
                    'currency' => $order->currency ?: 'USD',
                    'notes' => $order->notes,
                    'submitted_at' => $order->submitted_at?->toDateTimeString() ?? $order->created_at?->toDateTimeString(),
                    'items' => $order->items->map(fn (OrderItem $item): array => [
                        'id' => $item->id,
                        'service_id' => $item->service_id,
                        'service_name' => $item->service_name,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'line_total' => $item->line_total,
                    ])->values(),
                ])
                ->values()
            : collect();

        $addonProducts = $canRead('addons')
            ? AddonProduct::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(fn (AddonProduct $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'description' => $product->description,
                    'pricing_type' => $product->pricing_type->value,
                    'base_price' => $product->base_price,
                    'lock_in_period_months' => $product->lock_in_period_months,
                    'setup_fee' => $product->setup_fee,
                    'currency' => $product->currency ?: 'USD',
                ])
                ->values()
            : collect();

        $memberAddons = $canRead('addons') && $businessIds !== []
            ? MemberAddon::query()
                ->whereIn('member_id', $businessIds)
                ->with('addonProduct:id,name,currency,pricing_type')
                ->latest()
                ->limit(50)
                ->get()
                ->map(fn (MemberAddon $memberAddon): array => [
                    'id' => $memberAddon->id,
                    'business_id' => $memberAddon->member_id,
                    'product_name' => $memberAddon->addonProduct?->name,
                    'pricing_type' => ($memberAddon->pricing_type ?? $memberAddon->addonProduct?->pricing_type)?->value,
                    'currency' => $memberAddon->currency ?: ($memberAddon->addonProduct?->currency ?: 'USD'),
                    'status' => $memberAddon->status->value,
                    'request_details' => $memberAddon->request_details,
                    'quoted_price' => $memberAddon->quoted_price,
                    'quote_expires_at' => $memberAddon->quote_expires_at?->toDateTimeString(),
                    'lock_in_until' => $memberAddon->lock_in_until?->toDateTimeString(),
                    'is_locked_in' => $memberAddon->isLockedIn(),
                    'can_cancel' => $memberAddon->status === MemberAddonStatus::Active
                        && filled($memberAddon->stripe_subscription_id)
                        && ! $memberAddon->isLockedIn()
                        && ! $memberAddon->cancel_at_period_end
                        && (($memberAddon->pricing_type ?? $memberAddon->addonProduct?->pricing_type) !== AddonPricingType::MonthlyLockin
                            || $memberAddon->lock_in_until !== null),
                    'cancel_at_period_end' => (bool) $memberAddon->cancel_at_period_end,
                    'has_stripe_subscription' => filled($memberAddon->stripe_subscription_id),
                    'created_at' => $memberAddon->created_at?->toDateTimeString(),
                ])
                ->values()
            : collect();

        $transactions = ($canRead('addons') || $canRead('membership')) && $businessIds !== []
            ? Transaction::query()
                ->whereIn('member_id', $businessIds)
                ->when(! $canRead('addons'), fn ($query) => $query->where('type', TransactionType::SubscriptionRenewal->value))
                ->with('member:id,company_name')
                ->latest()
                ->limit(50)
                ->get()
                ->map(fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'business_id' => $transaction->member_id,
                    'business_name' => $transaction->member?->company_name,
                    'type' => $transaction->type->value,
                    'amount' => $transaction->amount,
                    'gross_amount' => $transaction->gross_amount,
                    'net_amount' => $transaction->net_amount,
                    'fee_amount' => $transaction->fee_amount,
                    'currency' => $transaction->currency,
                    'status' => $transaction->status->value,
                    'payment_intent_id' => $transaction->payment_intent_id,
                    'charge_id' => $transaction->charge_id,
                    'invoice_id' => $transaction->invoice_id,
                    'subscription_id' => $transaction->subscription_id,
                    'balance_transaction_id' => $transaction->balance_transaction_id,
                    'receipt_url' => $transaction->receipt_url,
                    'failure_code' => $transaction->failure_code,
                    'failure_message' => $transaction->failure_message,
                    'paid_at' => $transaction->paid_at?->toDateTimeString(),
                    'created_at' => $transaction->created_at?->toDateTimeString(),
                ])
                ->values()
            : collect();

        $stripe = app(StripePaymentService::class);

        return response()->json([
            'user' => [
                'name' => $user->profile?->full_name ?? '',
                ...($canRead('settings') ? [
                    'first_name' => $user->profile?->first_name,
                    'last_name' => $user->profile?->last_name,
                    'phone' => $user->profile?->phone,
                    'job_title' => $user->profile?->job_title,
                    'address_line_1' => $user->profile?->address_line_1,
                    'address_line_2' => $user->profile?->address_line_2,
                    'city' => $user->profile?->city,
                    'state' => $user->profile?->state,
                    'postal_code' => $user->profile?->postal_code,
                    'country' => $user->profile?->country,
                    'email_announcements_opt_in' => (bool) $user->profile?->email_announcements_opt_in,
                ] : []),
                'email' => $user->email,
                'account_type' => $user->account_type,
                'is_super_admin' => $isSuperAdmin,
                'dashboard_role' => $isSuperAdmin ? 'super_administrator' : 'member',
            ],
            'module_permissions' => $moduleAccess,
            'stripe_configured' => $stripe->isConfigured(),
            'stripe_publishable_key' => $stripe->publishableKey(),
            'membership_plans' => $membershipPlans,
            'addon_services' => $addonServices,
            'addon_orders' => $addonOrders,
            'addon_products' => $addonProducts,
            'member_addons' => $memberAddons,
            'transactions' => $transactions,
            'payment_error' => $request->session()->pull('payment_error'),
            'business_category_options' => config('business_categories.standard'),
            'event_business_options' => $eventBusinessOptions,
            'business' => $canRead('business') && $business
                ? $this->businessData($business, false, $canRead('membership'))
                : null,
            'businesses' => $businessData,
            'membership' => $canRead('membership') && $membership ? $this->membershipData($membership) : null,
            'reports' => $canRead('reports') ? $reports : [],
            'report_submissions' => $canRead('reports') ? $reportSubmissions : [],
            'events' => $canRead('events') ? $events : [],
            'resources' => $canRead('resources') ? $resources : [],
            'marketing_activities' => $canRead('marketing') ? $marketing : [],
            'marketing_options' => config('marketing'),
            'activity' => $activity,
            'participation' => $canRead('events') ? $participation : [],
            'attendance_history' => $canRead('events') ? $attendanceHistory : [],
            'engagement' => $canRead('events') ? [
                'rsvps_30_days' => MemberActivity::query()
                    ->where('user_id', $user->id)
                    ->whereIn('activity_type', ['event_rsvp', 'event_registered'])
                    ->where('created_at', '>=', now()->subDays(30)->startOfDay())
                    ->count(),

                'upcoming_registered' => (clone $engagementRegistrations)
                    ->whereIn('status', ['registered', 'confirmed'])
                    ->whereHas('event', fn (Builder $query) => $query
                        ->where('starts_at', '>=', now()))
                    ->count(),

                'recorded_attendance' => (clone $engagementRegistrations)
                    ->currentlyAttended()
                    ->count(),
            ] : ['rsvps_30_days' => 0, 'upcoming_registered' => 0, 'recorded_attendance' => 0],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function businessData(Business $business, bool $isSuperAdmin, bool $canReadMembership = true): array
    {
        $membership = $business->memberships->first();
        $category = $business->categories->firstWhere('pivot.is_primary', true)?->name
            ?? data_get($business->settings, 'category');

        return [
            'id' => $business->id,
            'name' => $business->company_name,
            'slug' => $business->slug,
            'tagline' => $business->tagline,
            'short_description' => $business->short_description,
            'description' => $business->description,
            'year_established' => $business->year_established,
            'employee_count' => $business->employee_count,
            'contact_name' => $business->contact_name,
            'contact_email' => $business->contact_email,
            'contact_phone' => $business->contact_phone,
            'alternate_phone' => $business->alternate_phone,
            'website' => $business->website,
            'facebook_url' => $business->facebook_url,
            'instagram_url' => $business->instagram_url,
            'linkedin_url' => $business->linkedin_url,
            'tiktok_url' => $business->tiktok_url,
            'youtube_url' => $business->youtube_url,
            'other_social_url' => $business->other_social_url,
            'address_line_1' => $business->address_line_1,
            'address_line_2' => $business->address_line_2,
            'city' => $business->city,
            'state' => $business->state,
            'postal_code' => $business->postal_code,
            'country' => $business->country,
            'category' => $category,
            'categories' => $business->categories->pluck('name')->values(),
            'specialties' => $business->specialties ?? [],
            'accessibility_information' => $business->accessibility_information,
            'appointment_methods' => $business->appointment_methods ?? [],
            'service_areas' => $business->service_areas ?? [],
            'images' => $business->images->map(fn ($image): array => [
                'id' => $image->id,
                'url' => route('business-media.images', $image),
                'alt_text' => $image->alt_text,
                'is_primary' => $image->is_primary,
            ])->values(),
            'image_count' => $business->images->count(),
            'is_published' => $business->is_published,
            'directory_status' => $business->is_published ? 'Published' : 'Private preview',
            'status' => $business->status,
            'is_active' => $business->is_active,
            'role' => $isSuperAdmin ? 'super_admin' : $business->pivot->role,
            'can_manage_profile' => ! $isSuperAdmin && (
                in_array($business->pivot->role, ['owner', 'admin'], true)
                || in_array($business->pivot->access_level, ['owner', 'admin'], true)
            ),
            'public_url' => $business->is_published && $business->directory_visibility === 'public'
                ? route('businesses.show', $business->slug)
                : null,
            'membership' => $canReadMembership && $membership ? $this->membershipData($membership) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function membershipData(Membership $membership): array
    {
        $interval = MembershipPlan::normalizeInterval((string) ($membership->billing_interval ?: $membership->plan?->billing_interval ?: 'month'));
        $price = $membership->plan?->priceForInterval($interval);

        return [
            'id' => $membership->id,
            'plan_id' => $membership->plan_id,
            'plan' => $membership->plan?->name,
            'plan_slug' => $membership->plan?->slug,
            'billing_interval' => $interval,
            'price' => $price,
            'currency' => $membership->plan?->currency ?: 'USD',
            'features' => $membership->plan?->features ?? [],
            'status' => $membership->status,
            'payment_status' => $membership->payment_status,
            'payment_is_simulated' => data_get($membership->metadata, 'payment_mode') === 'simulated'
                || data_get($membership->metadata, 'payment_provider') === 'placeholder',
            'start_date' => $membership->start_date?->toDateString(),
            'end_date' => $membership->end_date?->toDateString(),
            'lock_in_months' => (int) ($membership->lock_in_months ?? 0),
            'lock_in_ends_at' => $membership->lock_in_ends_at?->toDateString(),
            'is_locked_in' => $membership->isLockedIn(),
            'can_self_cancel' => $membership->canSelfCancel(),
            'cancel_at_period_end' => (bool) $membership->cancel_at_period_end,
            'cancelled_at' => $membership->cancelled_at?->toDateString(),
            'has_stripe_customer' => filled($membership->stripe_customer_id) || filled($membership->business?->stripe_customer_id),
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  Collection<int|string, string>  $businessNames
     * @return array<string, mixed>
     */
    private function withBusinessName(array $record, Collection $businessNames): array
    {
        $record['business_name'] = $record['business_id'] === null
            ? null
            : $businessNames->get($record['business_id']);

        return $record;
    }
}
