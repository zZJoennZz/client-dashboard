<?php

namespace App\Http\Responses;

use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;

class RegisterResponse implements RegisterResponseContract
{
    public function toResponse($request)
    {
        $checkoutUrl = $request->session()->pull('stripe_checkout_redirect');
        $paymentError = $request->session()->get('payment_error');
        $retryUrl = $request->session()->pull('stripe_checkout_retry');

        if ($request->wantsJson()) {
            return response()->json([
                'checkout_url' => $checkoutUrl,
                'payment_error' => $paymentError,
                'retry_url' => $retryUrl,
            ], 201);
        }

        if (is_string($checkoutUrl) && $checkoutUrl !== '') {
            return redirect()->away($checkoutUrl);
        }

        if (is_string($retryUrl) && $retryUrl !== '') {
            return redirect()->intended($retryUrl);
        }

        return redirect()->intended(config('fortify.redirects.register', '/dashboard'));
    }
}
