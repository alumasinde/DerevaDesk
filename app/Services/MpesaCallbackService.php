<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Encrypter;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Mpesa\CallbackParser;
use App\Repositories\LookupRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\MpesaCredentialRepository;
use App\Repositories\SchoolRepository;
use Monolog\Logger;

/**
 * Receives Daraja callbacks: finds the school from the token in the URL,
 * checks the sender and the shape, and saves the raw payload before anything
 * else. Matching happens later in the matcher job, so M-Pesa gets its answer fast.
 */
final class MpesaCallbackService
{
    public const TYPES = ['stk', 'c2b_validation', 'c2b_confirmation'];

    public function __construct(
        private readonly MpesaCredentialRepository $credentials,
        private readonly MpesaCallbackRepository $callbacks,
        private readonly SchoolRepository $schools,
        private readonly LookupRepository $lookups,
        private readonly TenantContext $tenant,
        private readonly Encrypter $encrypter,
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    /** Saves the callback and returns its id. Throws 404 for an unknown token, 403 for a sender not allowed, 400 for a bad payload. */
    public function receive(string $type, string $token, string $raw, string $ip): int
    {
        if (!in_array($type, self::TYPES, true)) {
            throw HttpException::notFound();
        }
        if (!$this->ipAllowed($ip)) {
            $this->logger->warning('M-Pesa callback from an address not on MPESA_ALLOWED_IPS', ['ip' => $ip, 'type' => $type]);
            throw new HttpException(403);
        }
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            throw HttpException::notFound();
        }
        $credentials = $this->credentials->findByTokenHashAcrossSchools($this->encrypter->hash($token));
        $school = $credentials === null ? null : $this->schools->findByIdAcrossSchoolsForPlatform((int) $credentials['school_id']);
        if ($school === null) {
            $this->logger->warning('M-Pesa callback with an unknown token', ['ip' => $ip, 'type' => $type]);
            throw HttpException::notFound();
        }
        $this->tenant->set($school);

        if ($raw === '' || strlen($raw) > 65535) {
            throw new HttpException(400);
        }
        $payload = json_decode($raw, true);
        $fields = is_array($payload) ? ($type === 'stk' ? CallbackParser::stk($payload) : CallbackParser::c2b($payload)) : null;
        if ($fields === null) {
            $this->logger->warning('M-Pesa callback with an unexpected shape', ['school_id' => $school['id'], 'type' => $type]);
            throw new HttpException(400);
        }
        unset($fields['result_code'], $fields['result_desc']);

        $values = [
            'mpesa_callback_type_id' => $this->lookups->idFor('mpesa_callback_types', $type),
            'payload' => $raw,
            'ip_address' => mb_substr($ip, 0, 45),
        ] + $fields;
        if ($type === 'c2b_validation') {
            // Validation only asks whether to accept; the money arrives in the confirmation.
            $values['processed_at'] = gmdate('Y-m-d H:i:s');
        }
        return $this->callbacks->create($values);
    }

    private function ipAllowed(string $ip): bool
    {
        $allowed = array_filter(array_map('trim', explode(',', $this->config->string('MPESA_ALLOWED_IPS'))));
        return $allowed === [] || in_array($ip, $allowed, true);
    }
}
