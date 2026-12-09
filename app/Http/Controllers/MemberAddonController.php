<?php

namespace App\Http\Controllers;

use App\Http\Requests\AcceptAddonQuoteRequest;
use App\Http\Requests\PurchaseAddonRequest;
use App\Http\Requests\RequestAddonQuoteRequest;
use App\Models\AddonProduct;
use App\Models\Business;
use App\Models\MemberAddon;
use App\Services\CancelAddonService;
use App\Services\PurchaseAddonService;
use App\Services\QuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberAddonController extends Controller
{
    public function purchase(
        PurchaseAddonRequest $request,
        AddonProduct $addonProduct,
        PurchaseAddonService $purchase,
    ): JsonResponse {
        $business = Business::query()->findOrFail($request->integer('business_id'));
        $result = $purchase->purchase(
            $business,
            $request->user(),
            $addonProduct,
            $this->checkoutUrl('success'),
            $this->checkoutUrl('cancelled'),
        );

        return response()->json([
            'url' => $result['url'],
            'session_id' => $result['session_id'],
            'member_addon_id' => $result['member_addon']->id,
        ]);
    }

    public function requestQuote(
        RequestAddonQuoteRequest $request,
        AddonProduct $addonProduct,
        QuoteService $quotes,
    ): JsonResponse {
        $business = Business::query()->findOrFail($request->integer('business_id'));
        $memberAddon = $quotes->requestQuote(
            $business,
            $request->user(),
            $addonProduct,
            $request->validated('details'),
        );

        return response()->json(['id' => $memberAddon->id, 'status' => $memberAddon->status->value], 201);
    }

    public function acceptQuote(
        AcceptAddonQuoteRequest $request,
        MemberAddon $memberAddon,
        QuoteService $quotes,
    ): JsonResponse {
        $result = $quotes->acceptQuote(
            $memberAddon,
            $request->user(),
            $this->checkoutUrl('success'),
            $this->checkoutUrl('cancelled'),
        );

        return response()->json([
            'url' => $result['url'],
            'session_id' => $result['session_id'],
            'member_addon_id' => $result['member_addon']->id,
        ]);
    }

    public function declineQuote(Request $request, MemberAddon $memberAddon, QuoteService $quotes): JsonResponse
    {
        $updated = $quotes->declineQuote($memberAddon, $request->user());

        return response()->json(['id' => $updated->id, 'status' => $updated->status->value]);
    }

    public function cancel(Request $request, MemberAddon $memberAddon, CancelAddonService $cancellations): JsonResponse
    {
        $updated = $cancellations->cancel($memberAddon, $request->user());

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status->value,
            'cancel_at_period_end' => (bool) $updated->cancel_at_period_end,
            'cancelled_at' => $updated->cancelled_at?->toDateTimeString(),
        ]);
    }

    private function checkoutUrl(string $status): string
    {
        return route('dashboard.spa', ['path' => 'addons']).'?checkout='.$status.'&session_id={CHECKOUT_SESSION_ID}';
    }
}
