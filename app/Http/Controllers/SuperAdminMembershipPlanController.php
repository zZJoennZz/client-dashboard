<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MembershipPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SuperAdminMembershipPlanController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => MembershipPlan::query()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (MembershipPlan $plan): array => $plan->toTierArray())
                ->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatedData($request);

        $plan = DB::transaction(function () use ($request, $data): MembershipPlan {
            if ($data['is_default']) {
                MembershipPlan::query()->where('is_default', true)->update(['is_default' => false]);
            }

            $plan = MembershipPlan::query()->create($data + [
                'slug' => $this->uniqueSlug($data['name']),
            ]);

            AuditLog::record(
                $request->user(),
                'membership_plan.created',
                $plan,
                [],
                $plan->toTierArray()
            );

            return $plan;
        });

        return response()->json([
            'plan' => $plan->toTierArray(),
            'message' => 'Membership tier created.',
        ], 201);
    }

    public function update(Request $request, MembershipPlan $plan): JsonResponse
    {
        $data = $this->validatedData($request, $plan);

        DB::transaction(function () use ($request, $plan, $data): void {
            $old = $plan->toTierArray();

            if ($data['is_default']) {
                MembershipPlan::query()
                    ->where('is_default', true)
                    ->whereKeyNot($plan->id)
                    ->update(['is_default' => false]);
            }

            if ($plan->name !== $data['name']) {
                $data['slug'] = $this->uniqueSlug($data['name'], $plan->id);
            }

            $plan->fill($data)->save();

            AuditLog::record(
                $request->user(),
                'membership_plan.updated',
                $plan,
                $old,
                $plan->toTierArray()
            );
        });

        return response()->json([
            'plan' => $plan->fresh()->toTierArray(),
            'message' => 'Membership tier updated.',
        ]);
    }

    public function destroy(Request $request, MembershipPlan $plan): Response
    {
        if ($plan->memberships()->exists()) {
            throw ValidationException::withMessages([
                'plan' => 'Cannot delete a tier that already has business memberships. Deactivate it instead.',
            ]);
        }

        DB::transaction(function () use ($request, $plan): void {
            $snapshot = $plan->toTierArray();
            $plan->delete();
            AuditLog::record($request->user(), 'membership_plan.deleted', null, $snapshot, []);
        });

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, ?MembershipPlan $plan = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'features' => ['sometimes', 'array', 'max:30'],
            'features.*' => ['required', 'string', 'max:255'],
            'monthly_price' => ['nullable', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
            'yearly_price' => ['nullable', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'lock_in_months' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'is_active' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'stripe_monthly_price_id' => ['nullable', 'string', 'max:255'],
            'stripe_yearly_price_id' => ['nullable', 'string', 'max:255'],
        ]);

        $monthly = isset($data['monthly_price']) && $data['monthly_price'] !== ''
            ? number_format((float) $data['monthly_price'], 2, '.', '')
            : null;
        $yearly = isset($data['yearly_price']) && $data['yearly_price'] !== ''
            ? number_format((float) $data['yearly_price'], 2, '.', '')
            : null;

        if ($monthly === null && $yearly === null) {
            throw ValidationException::withMessages([
                'monthly_price' => 'Provide at least a monthly price or a yearly price for this tier.',
            ]);
        }

        $features = collect($data['features'] ?? [])
            ->map(fn ($item): string => trim((string) $item))
            ->filter(fn (string $item): bool => $item !== '')
            ->values()
            ->all();

        $isDefault = (bool) ($data['is_default'] ?? ($plan?->is_default ?? false));
        $isActive = (bool) ($data['is_active'] ?? ($plan?->is_active ?? true));
        if ($isDefault && ! $isActive) {
            throw ValidationException::withMessages([
                'is_active' => 'The default membership tier must remain active.',
            ]);
        }

        return [
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            'features' => $features,
            'monthly_price' => $monthly,
            'yearly_price' => $yearly,
            'price' => $monthly ?? $yearly,
            'billing_interval' => $monthly !== null ? 'month' : 'year',
            'currency' => strtoupper((string) ($data['currency'] ?? 'USD')),
            'lock_in_months' => (int) ($data['lock_in_months'] ?? 0),
            'trial_days' => (int) ($data['trial_days'] ?? 0),
            'is_active' => $isActive,
            'is_default' => $isDefault,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'stripe_monthly_price_id' => $data['stripe_monthly_price_id'] ?? null,
            'stripe_yearly_price_id' => $data['stripe_yearly_price_id'] ?? null,
        ];
    }

    private function uniqueSlug(string $name, ?int $exceptId = null): string
    {
        $base = Str::slug($name) ?: 'membership-tier';
        $slug = $base;
        $suffix = 2;

        while (MembershipPlan::query()
            ->where('slug', $slug)
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
