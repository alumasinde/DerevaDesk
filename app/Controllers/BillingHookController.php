<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\BillingPaymentService;

/**
 * Daraja callbacks for the platform's own shortcode, which schools pay their subscription to.
 * Like MpesaHookController: the secret token in the URL is the check (PLATFORM_MPESA_CALLBACK_TOKEN),
 * the raw payload is saved, and BillingMatcherJob places the money later.
 */
final class BillingHookController
{
    public function __construct(
        private readonly BillingPaymentService $payments,
    ) {
    }

    public function stk(Request $request): Response
    {
        return $this->receive($request, 'stk');
    }

    public function confirm(Request $request): Response
    {
        return $this->receive($request, 'c2b_confirmation');
    }

    public function validate(Request $request): Response
    {
        return $this->receive($request, 'c2b_validation');
    }

    private function receive(Request $request, string $type): Response
    {
        try {
            $this->payments->receive($type, $request->route('token'), $request->rawBody, $request->ip());
        } catch (HttpException $e) {
            return Response::json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], $e->status);
        }
        return Response::json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
