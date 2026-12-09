<?php

namespace App\Http\Controllers;

use App\Services\StripePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Throwable;
use UnexpectedValueException;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripePaymentService $stripe): JsonResponse
    {
        try {
            $stripe->handleWebhook(
                $request->getContent(),
                $request->header('Stripe-Signature')
            );
        } catch (SignatureVerificationException|UnexpectedValueException $exception) {
            return response()->json([
                'error' => 'Invalid Stripe webhook payload or signature.',
            ], 400);
        } catch (Throwable $exception) {
            return response()->json([
                'error' => $exception->getMessage(),
            ], 400);
        }

        return response()->json(['received' => true]);
    }
}
