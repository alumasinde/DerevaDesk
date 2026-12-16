<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\MpesaCallbackService;

/**
 * Daraja callbacks. No session, no CSRF: the school comes from the secret token
 * in the URL, and MPESA_ALLOWED_IPS can limit senders. This only checks the
 * shape, saves the raw payload and answers; MpesaMatcherJob does the matching,
 * so a slow database or SMS provider never makes Daraja retry.
 */
final class MpesaHookController
{
    public function __construct(
        private readonly MpesaCallbackService $callbacks,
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

    /** Validation asks whether to accept a payment; the school always accepts and sorts it out after. */
    public function validate(Request $request): Response
    {
        return $this->receive($request, 'c2b_validation');
    }

    private function receive(Request $request, string $type): Response
    {
        try {
            $this->callbacks->receive($type, $request->route('token'), $request->rawBody, $request->ip());
        } catch (HttpException $e) {
            return Response::json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], $e->status);
        }
        return Response::json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
