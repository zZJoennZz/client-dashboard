<?php

namespace App\Http\Controllers;

use App\Enums\MemberAddonStatus;
use App\Http\Requests\StoreAddonProductRequest;
use App\Http\Requests\SubmitAddonQuoteRequest;
use App\Http\Requests\UpdateAddonProductRequest;
use App\Models\AddonProduct;
use App\Models\AuditLog;
use App\Models\MemberAddon;
use App\Services\QuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SuperAdminAddonController extends Controller
{
    public function index(): JsonResponse
    {
        $products = AddonProduct::withTrashed()->withCount('memberAddons')->orderBy('name')->get()
            ->map(fn (AddonProduct $product): array => $this->productData($product));

        return response()->json(['data' => $products]);
    }

    public function store(StoreAddonProductRequest $request): JsonResponse
    {
        $product = DB::transaction(function () use ($request): AddonProduct {
            $product = AddonProduct::query()->create($request->validated() + [
                'created_by' => $request->user()->id,
            ]);
            AuditLog::record($request->user(), 'addon_product.created', $product, [], $product->only([
                'name', 'pricing_type', 'base_price', 'setup_fee', 'is_active',
            ]));

            return $product;
        });

        return response()->json(['product' => $this->productData($product)], 201);
    }

    public function update(UpdateAddonProductRequest $request, AddonProduct $addonProduct): JsonResponse
    {
        DB::transaction(function () use ($request, $addonProduct): void {
            $old = $addonProduct->only(['name', 'pricing_type', 'base_price', 'setup_fee', 'is_active']);
            $addonProduct->fill($request->validated())->save();
            AuditLog::record($request->user(), 'addon_product.updated', $addonProduct, $old, $addonProduct->only(array_keys($old)));
        });

        return response()->json(['product' => $this->productData($addonProduct->fresh())]);
    }

    public function deactivate(Request $request, AddonProduct $addonProduct): JsonResponse
    {
        DB::transaction(function () use ($request, $addonProduct): void {
            $addonProduct->forceFill(['is_active' => false])->save();
            AuditLog::record($request->user(), 'addon_product.deactivated', $addonProduct, ['is_active' => true], ['is_active' => false]);
        });

        return response()->json(['id' => $addonProduct->id, 'is_active' => false]);
    }

    public function quoteRequests(): JsonResponse
    {
        $requests = MemberAddon::query()
            ->with(['member:id,company_name', 'addonProduct:id,name,currency'])
            ->whereIn('status', [
                MemberAddonStatus::PendingQuote->value,
                MemberAddonStatus::Quoted->value,
            ])
            ->latest()
            ->get()
            ->map(fn (MemberAddon $memberAddon): array => [
                'id' => $memberAddon->id,
                'member_id' => $memberAddon->member_id,
                'business_name' => $memberAddon->member?->company_name,
                'product_name' => $memberAddon->addonProduct?->name,
                'currency' => $memberAddon->addonProduct?->currency,
                'status' => $memberAddon->status->value,
                'request_details' => $memberAddon->request_details,
                'quoted_price' => $memberAddon->quoted_price,
                'quote_expires_at' => $memberAddon->quote_expires_at?->toDateTimeString(),
            ]);

        return response()->json(['data' => $requests]);
    }

    public function submitQuote(
        SubmitAddonQuoteRequest $request,
        MemberAddon $memberAddon,
        QuoteService $quotes,
    ): JsonResponse {
        $validated = $request->validated();
        $updated = $quotes->submitQuote(
            $memberAddon,
            $request->user(),
            $validated['quoted_price'],
            $validated['expires_at'] ?? null,
        );

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status->value,
            'quoted_price' => $updated->quoted_price,
            'quote_expires_at' => $updated->quote_expires_at?->toDateTimeString(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function productData(AddonProduct $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'pricing_type' => $product->pricing_type->value,
            'base_price' => $product->base_price,
            'lock_in_period_months' => $product->lock_in_period_months,
            'setup_fee' => $product->setup_fee,
            'currency' => $product->currency,
            'is_active' => (bool) $product->is_active && ! $product->trashed(),
            'deleted' => $product->trashed(),
            'member_addons_count' => $product->member_addons_count ?? 0,
        ];
    }
}
