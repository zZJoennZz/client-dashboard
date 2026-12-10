<?php

namespace App\Http\Controllers;

use App\Models\AccessRole;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\BusinessMetric;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\MarketingActivity;
use App\Models\MemberActivity;
use App\Models\Membership;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Report;
use App\Models\Resource;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SuperAdminController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('super-admin.index', [
            'moduleAccess' => $request->user()->systemAdminModuleAccess(),
            'roleLabel' => $request->user()->isSuperAdmin() ? 'System Administrator' : 'Administrator',
            'canManageSystemRoles' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function overview(): JsonResponse
    {
        $businesses = Business::query()->whereNull('deleted_at');
        $membershipsByStatus = Membership::query()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $activeOrders = Order::query()->whereIn('status', ['submitted', 'under_review', 'approved', 'in_progress']);
        $confirmedPayments = OrderPayment::query()
            ->select('currency', DB::raw('SUM(amount) as total'))
            ->where('status', 'confirmed')
            ->groupBy('currency')
            ->get()
            ->map(fn ($record): array => ['currency' => $record->currency, 'amount' => (float) $record->total]);
        $confirmedPaymentsByOrder = DB::table('order_payments')
            ->select('order_id', 'currency')
            ->selectRaw('SUM(amount) as confirmed_total')
            ->where('status', 'confirmed')
            ->groupBy('order_id', 'currency');
        $outstandingBalance = DB::table('orders')
            ->leftJoinSub($confirmedPaymentsByOrder, 'confirmed_payments', function ($join): void {
                $join->on('confirmed_payments.order_id', '=', 'orders.id')
                    ->on('confirmed_payments.currency', '=', 'orders.currency');
            })
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereNotIn('payment_status', ['paid', 'waived'])
            ->select('orders.currency')
            ->selectRaw('COALESCE(SUM(CASE WHEN orders.total > 0 THEN orders.total ELSE 0 END - COALESCE(confirmed_payments.confirmed_total, 0)), 0) as outstanding_balance')
            ->groupBy('orders.currency')
            ->get()
            ->map(fn ($record): array => ['currency' => $record->currency, 'amount' => (float) $record->outstanding_balance]);

        $recentMemberships = Membership::query()
            ->where('created_at', '>=', now()->subMonths(6)->startOfMonth())
            ->orderBy('created_at')
            ->get(['created_at']);
        $membershipGrowth = collect(range(5, 0))->map(function (int $monthsAgo) use ($recentMemberships): array {
            $month = now()->startOfMonth()->subMonths($monthsAgo);

            return [
                'month' => $month->format('M Y'),
                'new_memberships' => $recentMemberships->filter(
                    fn (Membership $membership): bool => $membership->created_at?->isSameMonth($month) ?? false
                )->count(),
            ];
        })->values();

        $incompleteBusinesses = Business::query()
            ->whereNull('deleted_at')
            ->where(function ($query): void {
                $query->whereNull('description')->orWhere('description', '')
                    ->orWhereNull('contact_email')->orWhere('contact_email', '')
                    ->orWhereNull('website')->orWhere('website', '');
            })->count();

        return response()->json([
            'metrics' => [
                'businesses_total' => (clone $businesses)->count(),
                'businesses_published' => (clone $businesses)->where('is_published', true)->count(),
                'businesses_unpublished' => (clone $businesses)->where('is_published', false)->count(),
                'accounts_total' => User::query()->count(),
                'regular_accounts' => User::query()->where('account_type', User::ACCOUNT_TYPE_REGULAR)->count(),
                'administrator_accounts' => User::query()->where('account_type', User::ACCOUNT_TYPE_ADMINISTRATOR)->count(),
                'super_admins' => User::query()->where('account_type', User::ACCOUNT_TYPE_SUPER_ADMIN)->count(),
                'new_accounts_30_days' => User::query()->where('created_at', '>=', now()->subDays(30))->count(),
                'incomplete_businesses' => $incompleteBusinesses,
                'upcoming_events_30_days' => Event::query()->where('starts_at', '>=', now())
                    ->where('starts_at', '<', now()->addDays(30))->where('is_published', true)->count(),
                'event_registrations' => EventRegistration::query()->whereIn('status', ['registered', 'confirmed'])->count(),
                'scheduled_promotions' => MarketingActivity::query()->where('status', 'scheduled')->count(),
                'completed_promotions_30_days' => MarketingActivity::query()->where('status', 'completed')
                    ->where('completed_at', '>=', now()->subDays(30))->count(),
                'pending_orders' => (clone $activeOrders)->count(),
                'confirmed_order_payments' => $confirmedPayments,
                'outstanding_order_balance' => $outstandingBalance,
                'reports_published' => Report::query()->where('status', 'published')->count(),
                'resources_published' => Resource::query()->where('status', 'published')->count(),
            ],
            'membership_statuses' => $membershipsByStatus,
            'membership_growth' => $membershipGrowth,
            'recent_audit_logs' => AuditLog::query()
                ->with(['actor.profile'])
                ->latest()
                ->limit(10)
                ->get(['id', 'user_id', 'action', 'model_type', 'model_id', 'created_at'])
                ->map(fn (AuditLog $log): array => [
                    'id' => $log->id,
                    'actor' => $log->actor?->profile?->full_name ?? $log->actor?->email ?? 'System',
                    'action' => $log->action,
                    'target_type' => class_basename($log->model_type),
                    'target_id' => $log->model_id,
                    'created_at' => $log->created_at,
                ]),
            'metric_definitions' => [
                'confirmed_order_payments' => 'Sum of recorded order_payments with status confirmed, grouped by currency. Does not include membership fees.',
                'outstanding_order_balance' => 'Non-draft, non-cancelled order totals less confirmed recorded payments, grouped by currency, for orders not marked paid or waived.',
                'incomplete_businesses' => 'Businesses missing a description, contact email, or website.',
                'membership_growth' => 'New membership records by creation month, not net member growth.',
            ],
        ]);
    }

    public function businesses(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:100'],
            'publication' => ['nullable', 'in:published,unpublished'],
            'active' => ['nullable', 'in:active,inactive'],
            'membership_status' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'sort' => ['nullable', 'in:name,newest,oldest'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Business::query()
            ->whereNull('deleted_at')
            ->withCount(['users', 'images'])
            ->with(['memberships' => fn ($memberships) => $memberships->with('plan')->latest(), 'categories', 'images']);

        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn ($businesses) => $businesses
                ->where('company_name', 'like', $search)
                ->orWhere('contact_name', 'like', $search)
                ->orWhere('contact_email', 'like', $search));
        }

        if (! empty($filters['publication'])) {
            $query->where('is_published', $filters['publication'] === 'published');
        }

        if (! empty($filters['active'])) {
            $query->where('is_active', $filters['active'] === 'active');
        }

        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        if (! empty($filters['category'])) {
            $query->where('settings->category', $filters['category']);
        }

        if (! empty($filters['membership_status'])) {
            $query->whereHas('memberships', fn ($memberships) => $memberships->where('status', $filters['membership_status']));
        }

        $query->when(($filters['sort'] ?? 'name') === 'newest', fn ($businesses) => $businesses->orderByDesc('created_at'))
            ->when(($filters['sort'] ?? 'name') === 'oldest', fn ($businesses) => $businesses->orderBy('created_at'))
            ->when(($filters['sort'] ?? 'name') === 'name', fn ($businesses) => $businesses->orderBy('company_name'));
        $businesses = $query->paginate(20)->withQueryString();

        return response()->json([
            'data' => $businesses->getCollection()->map(fn (Business $business): array => [
                'id' => $business->id,
                'name' => $business->company_name,
                'slug' => $business->slug,
                'category' => $business->categories->firstWhere('pivot.is_primary', true)?->name
                    ?? data_get($business->settings, 'category'),
                'categories' => $business->categories->pluck('name'),
                'tagline' => $business->tagline,
                'short_description' => $business->short_description,
                'primary_image_url' => $business->images->firstWhere('is_primary', true)
                    ? route('business-media.images', $business->images->firstWhere('is_primary', true))
                    : null,
                'image_count' => $business->images_count,
                'contact_name' => $business->contact_name,
                'contact_email' => $business->contact_email,
                'city' => $business->city,
                'state' => $business->state,
                'status' => $business->status,
                'is_active' => $business->is_active,
                'is_featured' => $business->is_featured,
                'is_published' => $business->is_published,
                'directory_visibility' => $business->directory_visibility,
                'members_count' => $business->users_count,
                'membership' => $business->memberships->first() ? [
                    'plan' => $business->memberships->first()->plan?->name,
                    'status' => $business->memberships->first()->status,
                    'payment_status' => $business->memberships->first()->payment_status,
                    'start_date' => $business->memberships->first()->start_date?->toDateString(),
                ] : null,
            ]),
            'meta' => [
                'current_page' => $businesses->currentPage(),
                'last_page' => $businesses->lastPage(),
                'total' => $businesses->total(),
            ],
            'categories' => Business::query()
                ->whereNull('deleted_at')
                ->get(['settings'])
                ->map(fn (Business $business) => data_get($business->settings, 'category'))
                ->filter()
                ->unique()
                ->sort()
                ->values(),
        ]);
    }

    public function businessDetails(Business $business): JsonResponse
    {
        abort_if($business->deleted_at !== null, 404);

        $business->load(['memberships.plan', 'categories', 'images', 'video', 'hours', 'highlights']);
        $members = $business->businessUsers()
            ->where('status', 'active')
            ->with('user.profile')
            ->orderBy('id')
            ->get()
            ->map(fn ($association): array => [
                'id' => $association->user->id,
                'name' => $association->user->profile?->full_name ?? 'Profile incomplete',
                'email' => $association->user->email,
                'account_type' => $association->user->account_type,
                'role' => $association->role,
            ]);

        return response()->json([
            'business' => [
                'id' => $business->id,
                'name' => $business->company_name,
                'slug' => $business->slug,
                'description' => $business->description,
                'category' => $business->categories->firstWhere('pivot.is_primary', true)?->name
                    ?? data_get($business->settings, 'category'),
                'categories' => $business->categories->map(fn ($category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'is_primary' => (bool) $category->pivot->is_primary,
                ]),
                'tagline' => $business->tagline,
                'short_description' => $business->short_description,
                'year_established' => $business->year_established,
                'employee_count' => $business->employee_count,
                'ownership_information' => $business->ownership_information,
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
                'latitude' => $business->latitude,
                'longitude' => $business->longitude,
                'specialties' => $business->specialties ?? [],
                'accessibility_information' => $business->accessibility_information,
                'appointment_methods' => $business->appointment_methods ?? [],
                'service_areas' => $business->service_areas ?? [],
                'meta_title' => $business->meta_title,
                'meta_description' => $business->meta_description,
                'hours' => $business->hours->map(fn ($hour): array => [
                    'day_of_week' => $hour->day_of_week,
                    'opens_at' => $hour->opens_at ? substr($hour->opens_at, 0, 5) : null,
                    'closes_at' => $hour->closes_at ? substr($hour->closes_at, 0, 5) : null,
                    'is_closed' => $hour->is_closed,
                    'by_appointment' => $hour->by_appointment,
                ]),
                'highlights' => $business->highlights->map(fn ($highlight): array => [
                    'id' => $highlight->id,
                    'name' => $highlight->name,
                    'description' => $highlight->description,
                    'price_information' => $highlight->price_information,
                    'is_active' => $highlight->is_active,
                ]),
                'images' => $business->images->map(fn ($image): array => [
                    'id' => $image->id,
                    'url' => route('business-media.images', $image),
                    'alt_text' => $image->alt_text,
                    'sort_order' => $image->sort_order,
                    'is_primary' => $image->is_primary,
                ]),
                'video' => $business->video ? [
                    'source_type' => $business->video->source_type,
                    'source_url' => $business->video->source_url,
                    'video_url' => $business->video->source_type === 'upload'
                        ? route('business-media.videos', $business->video)
                        : null,
                ] : null,
                'status' => $business->status,
                'is_active' => $business->is_active,
                'is_featured' => $business->is_featured,
                'is_published' => $business->is_published,
                'directory_visibility' => $business->directory_visibility,
                'created_at' => $business->created_at,
                'members' => $members,
                'memberships' => $business->memberships->map(fn ($membership): array => [
                    'id' => $membership->id,
                    'plan' => $membership->plan?->name,
                    'status' => $membership->status,
                    'payment_status' => $membership->payment_status,
                    'payment_is_simulated' => data_get($membership->metadata, 'payment_mode') === 'simulated'
                        || data_get($membership->metadata, 'payment_provider') === 'placeholder',
                    'start_date' => $membership->start_date?->toDateString(),
                    'end_date' => $membership->end_date?->toDateString(),
                ]),
                'activity' => [
                    'reports' => Report::query()->where('business_id', $business->id)->count(),
                    'events' => Event::query()->where('business_id', $business->id)->count(),
                    'orders' => Order::query()->where('business_id', $business->id)->count(),
                ],
            ],
        ]);
    }

    public function membershipDetails(Membership $membership): JsonResponse
    {
        $membership->load(['business.businessUsers.user.profile', 'plan']);
        $history = AuditLog::query()
            ->where('model_type', $membership->getMorphClass())
            ->where('model_id', $membership->id)
            ->with('actor.profile')
            ->latest()
            ->get(['id', 'user_id', 'action', 'old_values', 'new_values', 'created_at'])
            ->map(fn (AuditLog $log): array => [
                'action' => $log->action,
                'actor' => $log->actor?->profile?->full_name ?? $log->actor?->email ?? 'System',
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'created_at' => $log->created_at,
            ]);

        return response()->json([
            'id' => $membership->id,
            'business' => $membership->business?->company_name,
            'plan' => $membership->plan?->name,
            'billing_interval' => $membership->billing_interval ?: 'month',
            'status' => $membership->status,
            'payment_status' => $membership->payment_status,
            'payment_is_simulated' => data_get($membership->metadata, 'payment_mode') === 'simulated'
                || data_get($membership->metadata, 'payment_provider') === 'placeholder',
            'start_date' => $membership->start_date?->toDateString(),
            'renewal_date' => $membership->end_date?->toDateString(),
            'lock_in_months' => (int) ($membership->lock_in_months ?? 0),
            'lock_in_ends_at' => $membership->lock_in_ends_at?->toDateString(),
            'is_locked_in' => $membership->isLockedIn(),
            'cancel_at_period_end' => (bool) $membership->cancel_at_period_end,
            'stripe_subscription_id' => $membership->stripe_subscription_id,
            'members' => $membership->business?->businessUsers
                ->where('status', 'active')
                ->map(fn ($association): array => [
                    'name' => $association->user?->profile?->full_name,
                    'email' => $association->user?->email,
                    'role' => $association->role,
                ])->values() ?? [],
            'history' => $history,
        ]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'account_type' => ['nullable', 'in:regular,administrator,super_admin'],
            'business_id' => ['nullable', 'integer', 'exists:clients,id'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = User::query()->with(['profile', 'dashboardModulePermissions', 'accessRole', 'businesses' => fn ($businesses) => $businesses
            ->wherePivot('status', 'active')
            ->select('clients.id', 'company_name')]);

        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function ($users) use ($search): void {
                $users->where('email', 'like', $search)
                    ->orWhereHas('profile', fn ($profiles) => $profiles
                        ->where('first_name', 'like', $search)
                        ->orWhere('last_name', 'like', $search));
            });
        }

        if (! empty($filters['account_type'])) {
            $query->where('account_type', $filters['account_type']);
        }

        if (! empty($filters['business_id'])) {
            $query->whereHas('businesses', fn ($businesses) => $businesses
                ->whereKey($filters['business_id'])
                ->where('business_user.status', 'active'));
        }

        $accounts = $query->orderByDesc('created_at')->paginate(20)->withQueryString();

        return response()->json([
            'data' => $accounts->getCollection()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->profile?->full_name ?? 'Profile incomplete',
                'email' => $user->email,
                'first_name' => $user->profile?->first_name,
                'last_name' => $user->profile?->last_name,
                'phone' => $user->profile?->phone,
                'job_title' => $user->profile?->job_title,
                'account_type' => $user->account_type,
                'role_key' => $this->accountRole($user),
                'role' => $this->accountRoleLabel($user),
                'access_role_id' => $user->access_role_id,
                'access_role_name' => $user->accessRole?->name,
                'is_active' => $user->is_active,
                'created_at' => $user->created_at,
                'businesses' => $user->businesses->map(fn (Business $business): array => [
                    'id' => $business->id,
                    'name' => $business->company_name,
                    'role' => $this->businessRole($business),
                    'is_administrator' => in_array($business->pivot->role, ['owner', 'admin'], true)
                        || in_array($business->pivot->access_level, ['owner', 'admin'], true),
                ]),
                'permissions' => $this->accountPermissions($user),
            ]),
            'meta' => [
                'current_page' => $accounts->currentPage(),
                'last_page' => $accounts->lastPage(),
                'total' => $accounts->total(),
            ],
            'modules' => User::SYSTEM_ADMIN_MODULES,
            'member_modules' => User::DASHBOARD_MODULES,
            'access_roles' => $request->user()->isSuperAdmin()
                ? AccessRole::query()->withCount('users')->orderBy('name')->get()
                : [],
            'business_options' => Business::query()
                ->whereNull('deleted_at')
                ->orderBy('company_name')
                ->get(['id', 'company_name'])
                ->map(fn (Business $business): array => ['id' => $business->id, 'name' => $business->company_name]),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $this->validatedAccountData($request);

        $user = DB::transaction(function () use ($request, $data): User {
            $user = (new User)->forceFill([
                'email' => $data['email'],
                'password' => $data['password'],
                'account_type' => $this->accountTypeForRole($data['role']),
                'access_role_id' => $data['access_role_id'] ?? null,
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
            $user->save();
            $user->profile()->create($this->profileData($data));
            $this->syncAccountBusinesses($user, $data);
            if (isset($data['permissions'])) {
                $this->syncModulePermissions($user, $data['permissions'], $data['role']);
            }

            AuditLog::record($request->user(), 'user.account_created', $user, [], [
                'email' => $user->email,
                'role' => $data['role'],
                'business_ids' => $data['business_ids'],
            ]);

            return $user;
        });

        return response()->json([
            'message' => 'Account created.',
            'account' => $this->accountRecord($user),
        ], 201);
    }

    public function updateAccount(Request $request, User $user): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            abort_unless($user->account_type === User::ACCOUNT_TYPE_REGULAR, 403);
        }

        $data = $this->validatedAccountData($request, $user);

        $user->loadMissing(['profile', 'businesses', 'dashboardModulePermissions']);
        $oldRole = $this->accountRole($user);
        $oldValues = [
            'email' => $user->email,
            'role' => $this->accountRole($user),
            ...$this->profileDataFromUser($user),
        ];

        DB::transaction(function () use ($request, $user, $data, $oldValues, $oldRole): void {
            $attributes = [
                'email' => $data['email'],
                'account_type' => $this->accountTypeForRole($data['role']),
            ];
            if (array_key_exists('access_role_id', $data)) {
                $attributes['access_role_id'] = $data['access_role_id'];
            }
            if (! empty($data['password'])) {
                $attributes['password'] = $data['password'];
            }
            $user->forceFill($attributes)->save();
            $user->profile()->updateOrCreate([], $this->profileData($data));
            $this->syncAccountBusinesses($user, $data);
            if ($oldRole !== $data['role']) {
                $this->clearModulePermissions($user, $oldRole);
            }
            if (isset($data['permissions'])) {
                $this->syncModulePermissions($user, $data['permissions'], $data['role']);
            }

            AuditLog::record($request->user(), 'user.account_updated', $user, $oldValues, [
                'email' => $user->email,
                'role' => $data['role'],
                'business_ids' => $data['business_ids'],
                'profile' => $this->profileData($data),
                ...(! empty($data['permissions']) ? ['permissions' => $data['permissions']] : []),
            ]);
        });

        return response()->json([
            'message' => 'Account updated.',
            'account' => $this->accountRecord($user->fresh()),
        ]);
    }

    public function accessRoles(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        return response()->json([
            'data' => AccessRole::query()->withCount('users')->orderBy('name')->get(),
            'modules' => User::SYSTEM_ADMIN_MODULES,
            'member_modules' => User::DASHBOARD_MODULES,
        ]);
    }

    public function storeAccessRole(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $role = AccessRole::query()->create($this->validatedAccessRoleData($request));

        return response()->json(['role' => $role], 201);
    }

    public function updateAccessRole(Request $request, AccessRole $accessRole): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $accessRole->update($this->validatedAccessRoleData($request, $accessRole));

        return response()->json(['role' => $accessRole->refresh()]);
    }

    public function deleteAccessRole(Request $request, AccessRole $accessRole): Response
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        if ($accessRole->users()->exists()) {
            throw ValidationException::withMessages([
                'role' => 'A role assigned to accounts cannot be deleted.',
            ]);
        }

        $accessRole->delete();

        return response()->noContent();
    }

    public function workspaceData(Request $request, string $section): JsonResponse
    {
        $query = null;
        $mapper = null;

        switch ($section) {
            case 'memberships':
                $query = Membership::query()->with(['business', 'plan'])->latest();
                $mapper = fn (Membership $membership): array => [
                    'id' => $membership->id,
                    'business_id' => $membership->business_id,
                    'business_name' => $membership->business?->company_name ?? 'Deleted business',
                    'plan' => $membership->plan?->name,
                    'billing_interval' => $membership->billing_interval ?: 'month',
                    'status' => $membership->status,
                    'payment_status' => $membership->payment_status,
                    'start_date' => $membership->start_date?->toDateString(),
                    'end_date' => $membership->end_date?->toDateString(),
                    'lock_in_months' => (int) ($membership->lock_in_months ?? 0),
                    'lock_in_ends_at' => $membership->lock_in_ends_at?->toDateString(),
                    'is_locked_in' => $membership->isLockedIn(),
                    'cancel_at_period_end' => (bool) $membership->cancel_at_period_end,
                    'payment_is_simulated' => data_get($membership->metadata, 'payment_mode') === 'simulated'
                        || data_get($membership->metadata, 'payment_provider') === 'placeholder',
                ];
                break;

            case 'content':
                $query = Resource::query()->with('business')->latest();
                $mapper = fn (Resource $resource): array => [
                    'id' => $resource->id,
                    'business_id' => $resource->business_id,
                    'title' => $resource->title,
                    'description' => $resource->description,
                    'content' => $resource->content,
                    'business_name' => $resource->business?->company_name ?? 'Shared resource',
                    'resource_type' => $resource->resource_type,
                    'category' => $resource->category,
                    'resource_group' => $resource->resource_group,
                    'tags' => $resource->tags ?? [],
                    'file_url' => $resource->file_url,
                    'video_embed_url' => $resource->video_embed_url,
                    'estimated_minutes' => $resource->estimated_minutes,
                    'status' => $resource->status,
                    'visibility' => $resource->visibility,
                    'is_featured' => $resource->is_featured,
                    'requires_acknowledgment' => $resource->requires_acknowledgment,
                    'version' => $resource->version,
                    'file_name' => $resource->file_name,
                    'published_at' => $resource->published_at?->toDateString(),
                    'view_count' => MemberActivity::query()
                        ->where('activity_type', 'resource_viewed')
                        ->where('subject_type', 'resource')
                        ->where('subject_id', $resource->id)
                        ->count(),
                    'versions' => $resource->versions->map(fn ($version): array => [
                        'id' => $version->id,
                        'version' => $version->version,
                        'created_at' => $version->created_at?->toDateTimeString(),
                        'file_name' => data_get($version->snapshot, 'file_name'),
                        'download_url' => data_get($version->snapshot, 'file_path')
                            ? route('super-admin.resources.versions.download', [$resource, $version])
                            : null,
                    ])->values(),
                    'acknowledgments' => $resource->acknowledgments()->with('business')->get()->map(fn ($acknowledgment): array => [
                        'business_id' => $acknowledgment->business_id,
                        'business_name' => $acknowledgment->business?->company_name ?? 'Deleted business',
                        'version' => $acknowledgment->version,
                        'acknowledged_at' => $acknowledgment->acknowledged_at?->toDateTimeString(),
                    ])->values(),
                ];
                break;

            case 'reports':
                $query = Report::query()
                    ->with(['business', 'creator', 'aiAnalysis:id,report_id,status,summary_json,updated_at'])
                    ->latest('created_at');
                $mapper = function (Report $report): array {
                    $aiStatus = $report->aiAnalysis?->status ?? 'missing';
                    if ($aiStatus === 'ready' && ! filled(data_get($report->aiAnalysis?->summary_json, 'summary'))) {
                        $aiStatus = 'failed';
                    }
                    if ($aiStatus === 'processing' && $report->aiAnalysis?->updated_at?->lt(now()->subMinutes(5))) {
                        $aiStatus = 'failed';
                    }

                    return [
                        'id' => $report->id,
                        'business_id' => $report->business_id,
                        'title' => $report->title,
                        'description' => $report->description,
                        'business_name' => $report->business?->company_name ?? 'Deleted business',
                        'reporting_period' => $report->reporting_period,
                        'reporting_period_start' => $report->reporting_period_start?->toDateString(),
                        'reporting_period_end' => $report->reporting_period_end?->toDateString(),
                        'status' => $report->status,
                        'visibility' => $report->visibility,
                        'file_name' => $report->file_name,
                        'creator_name' => $report->creator?->email ?? 'Unknown member',
                        'submitted_at' => $report->submitted_at?->toDateTimeString(),
                        'review_feedback' => $report->review_feedback,
                        'published_at' => $report->published_at?->toDateString(),
                        'ai_status' => $aiStatus,
                    ];
                };
                break;

            case 'events':
                $query = Event::query()
                    ->with('business')
                    ->withCount([
                        'registrations as active_registrations_count' => fn (Builder $registrations) => $registrations
                            ->whereIn('status', ['registered', 'confirmed']),
                    ])
                    ->orderByDesc('starts_at');
                $mapper = fn (Event $event): array => [
                    'id' => $event->id,
                    'business_id' => $event->business_id,
                    'title' => $event->title,
                    'description' => $event->description,
                    'location' => $event->location,
                    'meeting_url' => $event->meeting_url,
                    'business_name' => $event->business?->company_name ?? 'Deleted business',
                    'status' => $event->status,
                    'is_published' => $event->is_published,
                    'starts_at' => $event->starts_at?->toDateTimeString(),
                    'ends_at' => $event->ends_at?->toDateTimeString(),
                    'capacity' => $event->capacity,
                    'registration_enabled' => $event->registration_enabled,
                    'registration_deadline' => $event->registration_deadline?->toDateTimeString(),
                    'active_registrations' => $event->active_registrations_count,
                ];
                break;

            case 'marketing':
                $query = MarketingActivity::query()->latest('scheduled_at');
                $mapper = fn (MarketingActivity $activity): array => [
                    'id' => $activity->id,
                    'title' => $activity->title,
                    'status' => $activity->status,
                    'promotion_type' => $activity->promotion_type,
                    'platforms' => $activity->platforms ?? [],
                    'scheduled_at' => $activity->scheduled_at?->toDateTimeString(),
                    'completed_at' => $activity->completed_at?->toDateTimeString(),
                    'description' => $activity->description,
                    'member_description' => $activity->member_description,
                    'caption' => $activity->caption,
                    'notes' => $activity->notes,
                ];
                break;

            case 'orders':
                $query = Order::query()->with(['business', 'user.profile', 'assignedStaff.profile', 'items', 'payments'])->latest();
                $mapper = fn (Order $order): array => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'business_name' => $order->business?->company_name ?? 'Deleted business',
                    'member_name' => $order->user?->profile?->full_name,
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    'total' => $order->total,
                    'currency' => $order->currency,
                    'submitted_at' => $order->submitted_at?->toDateTimeString(),
                    'assigned_staff_id' => $order->assigned_staff_id,
                    'assigned_staff' => $order->assignedStaff?->profile?->full_name,
                    'fulfillment_notes' => $order->fulfillment_notes,
                    'items' => $order->items->map(fn (OrderItem $item): array => [
                        'service_name' => $item->service_name,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'line_total' => $item->line_total,
                    ]),
                ];
                break;

            case 'services':
                $query = Service::withTrashed()->orderBy('name');
                $mapper = fn (Service $service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'slug' => $service->slug,
                    'description' => $service->description,
                    'price' => $service->price,
                    'currency' => $service->currency,
                    'status' => $service->status,
                    'is_featured' => $service->is_featured,
                    'featured' => $service->is_featured,
                    'deleted' => $service->trashed(),
                ];
                break;

            case 'billing':
                $query = Transaction::query()->with(['member'])->latest('paid_at')->latest();
                $mapper = fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'business_id' => $transaction->member_id,
                    'business_name' => $transaction->member?->company_name ?? 'Deleted business',
                    'type' => $transaction->type->value,
                    'amount' => $transaction->amount,
                    'gross_amount' => $transaction->gross_amount ?? $transaction->amount,
                    'net_amount' => $transaction->net_amount,
                    'fee_amount' => $transaction->fee_amount,
                    'currency' => $transaction->currency,
                    'payment_date' => $transaction->paid_at?->toDateTimeString()
                        ?? $transaction->created_at?->toDateTimeString(),
                    'payment_intent_id' => $transaction->payment_intent_id,
                    'charge_id' => $transaction->charge_id,
                    'invoice_id' => $transaction->invoice_id,
                    'subscription_id' => $transaction->subscription_id,
                    'balance_transaction_id' => $transaction->balance_transaction_id,
                    'receipt_url' => $transaction->receipt_url,
                    'stripe_id' => $transaction->stripe_id,
                    'failure_code' => $transaction->failure_code,
                    'failure_message' => $transaction->failure_message,
                    'status' => $transaction->status->value,
                    'refunded_amount' => $transaction->refunded_amount,
                ];
                break;

            case 'analytics':
                $query = BusinessMetric::query()->with('business')->latest('period_start');
                $mapper = fn (BusinessMetric $metric): array => [
                    'id' => $metric->id,
                    'business_name' => $metric->business?->company_name ?? 'Deleted business',
                    'metric_type' => $metric->metric_type,
                    'value' => $metric->value,
                    'unit' => $metric->unit,
                    'period_start' => $metric->period_start?->toDateString(),
                    'period_end' => $metric->period_end?->toDateString(),
                    'source' => $metric->source,
                    'recorded_at' => $metric->recorded_at?->toDateTimeString(),
                ];
                break;

            case 'audit':
                $query = AuditLog::query()->with('actor.profile')->latest();
                $mapper = fn (AuditLog $log): array => [
                    'id' => $log->id,
                    'actor' => $log->actor?->profile?->full_name ?? $log->actor?->email ?? 'System',
                    'action' => $log->action,
                    'record_type' => class_basename($log->model_type),
                    'record_id' => $log->model_id,
                    'created_at' => $log->created_at?->toDateTimeString(),
                ];
                break;
        }

        abort_if($query === null || $mapper === null, 404);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'max:60'],
            'payment_status' => ['nullable', 'string', 'max:60'],
            'business_id' => $section === 'marketing'
                ? ['prohibited']
                : ['nullable', 'integer', 'exists:clients,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        if (! empty($filters['status'])) {
            match ($section) {
                'billing' => $query->where('status', $filters['status']),
                'services' => $query->where('status', $filters['status']),
                default => $query->where('status', $filters['status']),
            };
        }
        if (! empty($filters['payment_status']) && $section === 'orders') {
            $query->where('payment_status', $filters['payment_status']);
        }
        if (! empty($filters['business_id']) && $section !== 'marketing') {
            match ($section) {
                'billing' => $query->where('member_id', $filters['business_id']),
                'audit', 'services' => null,
                default => $query->where('business_id', $filters['business_id']),
            };
        }
        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            match ($section) {
                'memberships' => $query->whereHas('business', fn (Builder $businesses) => $businesses->where('company_name', 'like', $search)),
                'events', 'marketing', 'reports', 'content' => $query->where('title', 'like', $search),
                'orders' => $query->where('order_number', 'like', $search),
                'services' => $query->where('name', 'like', $search),
                'billing' => $query->where(function (Builder $transactions) use ($search): void {
                    $transactions->where('stripe_id', 'like', $search)
                        ->orWhere('payment_intent_id', 'like', $search)
                        ->orWhere('invoice_id', 'like', $search)
                        ->orWhere('subscription_id', 'like', $search)
                        ->orWhere('charge_id', 'like', $search)
                        ->orWhereHas('member', fn (Builder $members) => $members->where('company_name', 'like', $search));
                }),
                'analytics' => $query->where('metric_type', 'like', $search),
                'audit' => $query->where('action', 'like', $search),
                default => null,
            };
        }
        if (! empty($filters['from'])) {
            $dateColumn = match ($section) {
                'events' => 'starts_at',
                'marketing' => 'scheduled_at',
                'billing' => 'paid_at',
                'analytics' => 'period_start',
                default => 'created_at',
            };
            $query->whereDate($dateColumn, '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $dateColumn = match ($section) {
                'events' => 'starts_at',
                'marketing' => 'scheduled_at',
                'billing' => 'paid_at',
                'analytics' => 'period_start',
                default => 'created_at',
            };
            $query->whereDate($dateColumn, '<=', $filters['to']);
        }

        if ($section === 'billing') {
            $legacy = OrderPayment::query()->with(['order.business', 'recorder.profile'])->latest('payment_date')->get()
                ->map(fn (OrderPayment $payment): array => [
                    'id' => 'legacy-'.$payment->id,
                    'business_id' => $payment->order?->business_id,
                    'business_name' => $payment->order?->business?->company_name ?? 'Deleted business',
                    'type' => 'addon_one_time',
                    'amount' => $payment->amount,
                    'gross_amount' => $payment->amount,
                    'net_amount' => null,
                    'fee_amount' => 0,
                    'currency' => $payment->currency,
                    'payment_date' => $payment->payment_date?->toDateTimeString(),
                    'payment_intent_id' => $payment->method === 'stripe' ? $payment->reference : null,
                    'charge_id' => null,
                    'invoice_id' => null,
                    'subscription_id' => null,
                    'balance_transaction_id' => null,
                    'receipt_url' => null,
                    'stripe_id' => $payment->reference,
                    'failure_code' => null,
                    'failure_message' => null,
                    'status' => $payment->status,
                    'refunded_amount' => 0,
                ]);

            $central = Transaction::query()->with('member')->latest('paid_at')->latest()->get()
                ->map(fn (Transaction $transaction): array => [
                    'id' => 'ledger-'.$transaction->id,
                    'business_id' => $transaction->member_id,
                    'business_name' => $transaction->member?->company_name ?? 'Deleted business',
                    'type' => $transaction->type->value,
                    'amount' => $transaction->amount,
                    'gross_amount' => $transaction->gross_amount ?? $transaction->amount,
                    'net_amount' => $transaction->net_amount,
                    'fee_amount' => $transaction->fee_amount,
                    'currency' => $transaction->currency,
                    'payment_date' => $transaction->paid_at?->toDateTimeString()
                        ?? $transaction->created_at?->toDateTimeString(),
                    'payment_intent_id' => $transaction->payment_intent_id,
                    'charge_id' => $transaction->charge_id,
                    'invoice_id' => $transaction->invoice_id,
                    'subscription_id' => $transaction->subscription_id,
                    'balance_transaction_id' => $transaction->balance_transaction_id,
                    'receipt_url' => $transaction->receipt_url,
                    'stripe_id' => $transaction->stripe_id,
                    'failure_code' => $transaction->failure_code,
                    'failure_message' => $transaction->failure_message,
                    'status' => $transaction->status->value,
                    'refunded_amount' => $transaction->refunded_amount,
                ]);

            $records = $central->concat($legacy)->filter(function (array $record) use ($filters): bool {
                if (! empty($filters['status']) && $record['status'] !== $filters['status']) {
                    return false;
                }
                if (! empty($filters['business_id']) && (int) $record['business_id'] !== (int) $filters['business_id']) {
                    return false;
                }
                if (! empty($filters['search'])) {
                    $search = mb_strtolower($filters['search']);
                    $haystack = mb_strtolower(implode(' ', array_filter([
                        $record['business_name'],
                        $record['stripe_id'],
                        $record['payment_intent_id'],
                        $record['invoice_id'],
                        $record['subscription_id'],
                        $record['charge_id'],
                    ])));
                    if (! str_contains($haystack, $search)) {
                        return false;
                    }
                }
                if (! empty($filters['from']) && $record['payment_date'] && substr($record['payment_date'], 0, 10) < $filters['from']) {
                    return false;
                }
                if (! empty($filters['to']) && $record['payment_date'] && substr($record['payment_date'], 0, 10) > $filters['to']) {
                    return false;
                }

                return true;
            })->sortByDesc(fn (array $record): string => (string) ($record['payment_date'] ?? ''))->values();

            $page = max(1, (int) ($filters['page'] ?? 1));
            $total = $records->count();
            $lastPage = max(1, (int) ceil($total / 25));
            $data = $records->slice(($page - 1) * 25, 25)->values();

            return response()->json([
                'data' => $data,
                'meta' => [
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'total' => $total,
                    'per_page' => 25,
                ],
                'business_options' => Business::query()
                    ->whereNull('deleted_at')
                    ->orderBy('company_name')
                    ->get(['id', 'company_name'])
                    ->map(fn (Business $business): array => [
                        'id' => $business->id,
                        'name' => $business->company_name,
                    ])
                    ->values(),
            ]);
        }

        $paginator = $query->paginate(25)->withQueryString();

        return response()->json([
            'data' => $paginator->getCollection()->map($mapper)->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
            'status_options' => $section === 'memberships'
                ? Membership::query()->distinct()->orderBy('status')->pluck('status')->values()
                : [],
            'business_options' => $section === 'marketing'
                ? []
                : Business::query()
                    ->whereNull('deleted_at')
                    ->orderBy('company_name')
                    ->get(['id', 'company_name'])
                    ->map(fn (Business $business): array => [
                        'id' => $business->id,
                        'name' => $business->company_name,
                    ])
                    ->values(),
            'marketing_options' => $section === 'marketing' ? config('marketing') : null,
        ]);
    }

    public function updateBusinessPublication(Request $request, Business $business): JsonResponse
    {
        $validated = $request->validate([
            'is_published' => ['required', 'boolean'],
        ]);

        if ($business->deleted_at !== null) {
            throw ValidationException::withMessages(['business' => 'Deleted businesses cannot be published.']);
        }
        if ((bool) $validated['is_published']) {
            $business->loadMissing('categories');
            if (blank($business->company_name) || $business->categories->isEmpty()) {
                throw ValidationException::withMessages(['business' => 'A business name and at least one category are required before publishing.']);
            }
            if ($business->images()->count() < 2) {
                throw ValidationException::withMessages(['images' => 'Add at least two valid listing images before publishing.']);
            }
        }

        $old = ['is_published' => $business->is_published, 'directory_visibility' => $business->directory_visibility];
        $published = (bool) $validated['is_published'];

        DB::transaction(function () use ($business, $published, $old, $request): void {
            $business->forceFill([
                'is_published' => $published,
                'directory_visibility' => $published ? 'public' : 'private',
                'published_at' => $published ? ($business->published_at ?? now()) : null,
            ])->save();

            AuditLog::record(
                $request->user(),
                $published ? 'business.published' : 'business.unpublished',
                $business,
                $old,
                ['is_published' => $published, 'directory_visibility' => $business->directory_visibility],
            );
        });

        return response()->json([
            'id' => $business->id,
            'is_published' => $business->is_published,
            'directory_visibility' => $business->directory_visibility,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedAccountData(Request $request, ?User $user = null): array
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'role' => ['required', Rule::in(['member', 'administrator', 'system_administrator'])],
            'access_role_id' => ['sometimes', 'nullable', 'integer', Rule::exists('access_roles', 'id')],
            'business_ids' => ['present', 'array', 'max:50'],
            'business_ids.*' => ['integer', 'distinct', Rule::exists('clients', 'id')],
            'business_roles' => ['sometimes', 'array', 'max:50'],
            'business_roles.*.business_id' => ['required', 'integer', 'distinct', Rule::exists('clients', 'id')],
            'business_roles.*.role' => ['required', Rule::in(['owner', 'admin', 'member'])],
            'password' => $user
                ? ['nullable', 'string', 'min:8', 'confirmed']
                : ['required', 'string', 'min:8', 'confirmed'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['required', 'array'],
            'permissions.*.read' => ['required', 'boolean'],
            'permissions.*.write' => ['required', 'boolean'],
        ]);

        if (! $request->user()->isSuperAdmin() && $data['role'] !== 'member') {
            abort(403);
        }

        if (isset($data['permissions']) && ! $request->user()->isSuperAdmin()) {
            abort(403);
        }

        if (array_key_exists('access_role_id', $data) && ! $request->user()->isSuperAdmin()) {
            abort(403);
        }

        if ($data['role'] === 'system_administrator'
            && (! $user?->isSuperAdmin() || $user->isNot($request->user()))) {
            throw ValidationException::withMessages([
                'role' => 'The System Administrator account already exists and cannot be reassigned.',
            ]);
        }
        if ($user?->isSuperAdmin() && $data['role'] !== 'system_administrator') {
            throw ValidationException::withMessages([
                'role' => 'The System Administrator account cannot be changed to another account type.',
            ]);
        }

        if (isset($data['permissions']) && ! in_array($data['role'], ['administrator', 'member'], true)) {
            throw ValidationException::withMessages([
                'permissions' => 'Module permissions cannot be set for this account type.',
            ]);
        }

        $businessRoles = $data['business_roles'] ?? array_map(
            fn (int $businessId): array => ['business_id' => $businessId, 'role' => 'member'],
            $data['business_ids']
        );
        $businessRoleIds = array_map('intval', array_column($businessRoles, 'business_id'));
        $businessIds = array_map('intval', $data['business_ids']);
        sort($businessRoleIds);
        sort($businessIds);
        if ($businessRoleIds !== $businessIds) {
            throw ValidationException::withMessages([
                'business_roles' => 'Choose a business role for every selected business.',
            ]);
        }

        if ($data['role'] !== 'member' && $businessIds !== []) {
            throw ValidationException::withMessages([
                'business_ids' => 'Administrator accounts cannot be assigned to Member businesses.',
            ]);
        }

        $data['business_roles'] = $businessRoles;

        if (! empty($data['access_role_id'])) {
            $accessRole = AccessRole::query()->findOrFail($data['access_role_id']);
            if ($accessRole->applies_to !== $data['role']) {
                throw ValidationException::withMessages([
                    'access_role_id' => 'Choose a role preset for this account type.',
                ]);
            }
            if ($data['role'] === 'member' && ! collect($businessRoles)->contains(
                fn (array $businessRole): bool => in_array($businessRole['role'], ['owner', 'admin'], true)
            )) {
                throw ValidationException::withMessages([
                    'access_role_id' => 'Member access presets require an Administrator or Owner business role.',
                ]);
            }
            $data['permissions'] ??= $accessRole->permissions;
            if ($data['role'] === 'administrator'
                && is_array($data['permissions'])
                && ! array_key_exists('backups', $data['permissions'])) {
                $data['permissions']['backups'] = ['read' => false, 'write' => false];
            }
        }

        if (isset($data['permissions'])) {
            $modules = $data['role'] === 'administrator'
                ? User::SYSTEM_ADMIN_MODULES
                : User::DASHBOARD_MODULES;
            $this->validateModulePermissions($data['permissions'], $modules);
        }

        return $data;
    }

    /**
     * @return array{name: string, applies_to: string, permissions: array<string, array{read: bool, write: bool}>}
     */
    private function validatedAccessRoleData(Request $request, ?AccessRole $accessRole = null): array
    {
        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:80',
                Rule::unique('access_roles', 'name')
                    ->where('applies_to', $request->input('applies_to'))
                    ->ignore($accessRole?->id),
            ],
            'applies_to' => ['required', Rule::in(['administrator', 'member'])],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['required', 'array'],
            'permissions.*.read' => ['required', 'boolean'],
            'permissions.*.write' => ['required', 'boolean'],
        ]);

        $this->validateModulePermissions(
            $data['permissions'],
            $data['applies_to'] === 'administrator' ? User::SYSTEM_ADMIN_MODULES : User::DASHBOARD_MODULES
        );
        if ($accessRole !== null
            && $accessRole->applies_to !== $data['applies_to']
            && $accessRole->users()->exists()) {
            throw ValidationException::withMessages([
                'applies_to' => 'A role assigned to accounts cannot change account type.',
            ]);
        }

        return $data;
    }

    /**
     * @param  array<string, array{read: bool, write: bool}>  $permissions
     * @param  list<string>  $modules
     */
    private function validateModulePermissions(array $permissions, array $modules): void
    {
        if (array_diff(array_keys($permissions), $modules) !== []
            || array_diff($modules, array_keys($permissions)) !== []) {
            throw ValidationException::withMessages([
                'permissions' => 'Choose read and write access for every module.',
            ]);
        }

        foreach ($permissions as $permission) {
            if ($permission['write'] && ! $permission['read']) {
                throw ValidationException::withMessages([
                    'permissions' => 'Write access requires read access for the same module.',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncAccountBusinesses(User $user, array $data): void
    {
        if ($data['role'] !== 'member') {
            $user->businessAssociations()
                ->where('status', 'active')
                ->update(['status' => 'inactive']);

            return;
        }

        $businessRoles = $data['business_roles'];
        $selectedBusinessIds = array_map('intval', array_column($businessRoles, 'business_id'));
        $primaryBusinessId = $selectedBusinessIds === [] ? null : $user->businessAssociations()
            ->where('status', 'active')
            ->where('is_primary', true)
            ->whereIn('business_id', $selectedBusinessIds)
            ->value('business_id');
        if ($primaryBusinessId === null && $selectedBusinessIds !== []) {
            $primaryBusinessId = $selectedBusinessIds[0];
        }

        $unselectedAssociations = $user->businessAssociations()->where('status', 'active');
        if ($selectedBusinessIds !== []) {
            $unselectedAssociations->whereNotIn('business_id', $selectedBusinessIds);
        }
        $unselectedAssociations->update(['status' => 'inactive']);

        foreach ($businessRoles as $businessRole) {
            $businessId = (int) $businessRole['business_id'];
            $role = $businessRole['role'];
            $association = $user->businessAssociations()->firstOrNew(['business_id' => $businessId]);
            $association->fill([
                'role' => $role,
                'access_level' => $role,
                'status' => 'active',
                'is_primary' => (int) $businessId === (int) $primaryBusinessId,
                'accepted_at' => $association->accepted_at ?? now(),
            ])->save();
        }
    }

    /**
     * @param  array<string, array{read: bool, write: bool}>  $permissions
     */
    private function syncModulePermissions(User $user, array $permissions, string $role): void
    {
        foreach ($permissions as $module => $permission) {
            $user->dashboardModulePermissions()->updateOrCreate(
                ['module' => $role === 'administrator' ? 'system_'.$module : $module],
                ['can_read' => $permission['read'], 'can_write' => $permission['write']],
            );
        }
    }

    private function clearModulePermissions(User $user, string $role): void
    {
        $modules = match ($role) {
            'administrator', 'system_administrator' => array_map(
                fn (string $module): string => 'system_'.$module,
                User::SYSTEM_ADMIN_MODULES
            ),
            'member' => User::DASHBOARD_MODULES,
            default => [],
        };
        $user->dashboardModulePermissions()->whereIn('module', $modules)->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function profileData(array $data): array
    {
        return [
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'job_title' => $data['job_title'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profileDataFromUser(User $user): array
    {
        return [
            'first_name' => $user->profile?->first_name,
            'last_name' => $user->profile?->last_name,
            'phone' => $user->profile?->phone,
            'job_title' => $user->profile?->job_title,
        ];
    }

    private function accountRole(User $user): string
    {
        if ($user->isSuperAdmin()) {
            return 'system_administrator';
        }
        if ($user->isAdministrator()) {
            return 'administrator';
        }

        return 'member';
    }

    private function accountRoleLabel(User $user): string
    {
        return match ($this->accountRole($user)) {
            'system_administrator' => 'System Administrator',
            'administrator' => 'Administrator',
            default => 'Member',
        };
    }

    private function accountTypeForRole(string $role): string
    {
        return match ($role) {
            'administrator' => User::ACCOUNT_TYPE_ADMINISTRATOR,
            'system_administrator' => User::ACCOUNT_TYPE_SUPER_ADMIN,
            default => User::ACCOUNT_TYPE_REGULAR,
        };
    }

    /**
     * @return array<string, array{read: bool, write: bool}>
     */
    private function accountPermissions(User $user): array
    {
        return match ($this->accountRole($user)) {
            'administrator' => $user->systemAdminModuleAccess(),
            'member' => $user->dashboardModuleAccess(),
            default => [],
        };
    }

    private function businessRole(Business $business): string
    {
        if ($business->pivot->role === 'owner' || $business->pivot->access_level === 'owner') {
            return 'owner';
        }
        if ($business->pivot->role === 'admin' || $business->pivot->access_level === 'admin') {
            return 'admin';
        }

        return 'member';
    }

    /**
     * @return array<string, mixed>
     */
    private function accountRecord(User $user): array
    {
        $user->loadMissing([
            'profile',
            'businesses' => fn ($businesses) => $businesses->wherePivot('status', 'active'),
            'dashboardModulePermissions',
            'accessRole',
        ]);
        $role = $this->accountRole($user);

        return [
            'id' => $user->id,
            'name' => $user->profile?->full_name ?? 'Profile incomplete',
            'first_name' => $user->profile?->first_name,
            'last_name' => $user->profile?->last_name,
            'email' => $user->email,
            'phone' => $user->profile?->phone,
            'job_title' => $user->profile?->job_title,
            'account_type' => $user->account_type,
            'role_key' => $role,
            'role' => $this->accountRoleLabel($user),
            'access_role_id' => $user->access_role_id,
            'access_role_name' => $user->accessRole?->name,
            'is_active' => $user->is_active,
            'businesses' => $user->businesses->map(fn (Business $business): array => [
                'id' => $business->id,
                'name' => $business->company_name,
                'role' => $this->businessRole($business),
                'is_administrator' => in_array($business->pivot->role, ['owner', 'admin'], true)
                    || in_array($business->pivot->access_level, ['owner', 'admin'], true),
            ]),
            'permissions' => $this->accountPermissions($user),
        ];
    }
}
