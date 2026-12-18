<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Encrypter;
use App\Core\Router;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Mpesa\DarajaClient;
use App\Mpesa\DarajaCredentials;
use App\Mpesa\DarajaException;
use App\Repositories\LookupRepository;
use App\Repositories\MpesaCredentialRepository;
use App\Support\Validator;

/**
 * A school's own Daraja credentials: saved encrypted, tested, and used to
 * register its Paybill/Till callback URLs. Money goes to the school's own
 * shortcode; the platform never holds it.
 */
final class MpesaSettingsService
{
    public function __construct(
        private readonly MpesaCredentialRepository $credentials,
        private readonly LookupRepository $lookups,
        private readonly Encrypter $encrypter,
        private readonly DarajaClient $daraja,
        private readonly Router $router,
        private readonly Config $config,
        private readonly TenantContext $tenant,
        private readonly AuditService $audit,
        private readonly \App\Core\Auth $auth,
    ) {
    }

    /** What the settings page shows: never the secrets themselves. @return array<string, mixed>|null */
    public function summary(): ?array
    {
        $row = $this->credentials->current();
        if ($row === null) {
            return null;
        }
        return [
            'environment_id' => (int) $row['mpesa_environment_id'],
            'environment_code' => $row['environment_code'],
            'environment_name' => $row['environment_name'],
            'shortcode_type_id' => (int) $row['mpesa_shortcode_type_id'],
            'shortcode_type_code' => $row['shortcode_type_code'],
            'shortcode_type_name' => $row['shortcode_type_name'],
            'shortcode' => $row['shortcode'],
            'till_number' => $row['till_number'],
            'consumer_key_hint' => self::hint($this->encrypter->decrypt((string) $row['consumer_key_enc'])),
            'has_passkey' => $row['passkey_enc'] !== null,
            'is_active' => (int) $row['is_active'] === 1,
            'urls_registered_at' => $row['urls_registered_at'],
            'last_checked_at' => $row['last_checked_at'],
            'last_check_ok' => $row['last_check_ok'] === null ? null : (int) $row['last_check_ok'] === 1,
            'urls' => $this->callbackUrls(),
        ];
    }

    /** @param array<string, mixed> $input */
    public function save(array $input): void
    {
        $existing = $this->credentials->current();
        $v = new Validator($input);
        if (!$v->boolean('is_active')) {
            // Switching off needs no credentials: keep the saved ones, just stop STK.
            if ($existing !== null && (int) $existing['is_active'] === 1) {
                $this->credentials->update(['is_active' => 0, 'updated_by_user_id' => $this->auth->id()]);
                $this->audit->record('update', 'mpesa_credentials', $this->tenant->schoolId(), ['is_active' => false]);
            }
            return;
        }
        $environmentId = $v->choice('mpesa_environment_id', 'sandbox or live', array_column($this->lookups->options('mpesa_environments'), 'value'));
        $typeId = $v->choice('mpesa_shortcode_type_id', 'Paybill or Till', array_column($this->lookups->options('mpesa_shortcode_types'), 'value'));
        $shortcode = (string) $v->text('shortcode', 'the shortcode', true, 20);
        if ($shortcode !== '' && !preg_match('/^\d{5,10}$/', $shortcode)) {
            $v->error('shortcode', 'Enter the Paybill or store number in digits, 5 to 10 of them.');
        }
        $till = trim($v->raw('till_number'));
        $isTill = $typeId !== null && $this->lookups->codeFor('mpesa_shortcode_types', $typeId) === 'till';
        if ($isTill && !preg_match('/^\d{5,10}$/', $till)) {
            $v->error('till_number', 'Enter the Till number customers pay to, in digits.');
        }
        $secrets = [];
        foreach (['consumer_key' => 'the consumer key', 'consumer_secret' => 'the consumer secret', 'passkey' => 'the passkey'] as $field => $label) {
            $value = trim($v->raw($field));
            if (mb_strlen($value) > 255) {
                $v->error($field, "That doesn't look like {$label}.");
            }
            if ($value === '' && $existing === null && $field !== 'passkey') {
                $v->error($field, "Enter {$label} from the Daraja portal.");
            }
            if ($value !== '') {
                $secrets[$field . '_enc'] = $this->encrypter->encrypt($value);
            }
        }
        $v->throwIfFailed();

        $values = [
            'mpesa_environment_id' => $environmentId,
            'mpesa_shortcode_type_id' => $typeId,
            'shortcode' => $shortcode,
            'till_number' => $isTill ? $till : null,
            'is_active' => 1,
            'updated_by_user_id' => $this->auth->id(),
        ] + $secrets;
        if ($existing === null) {
            $token = bin2hex(random_bytes(20));
            $values['callback_token_enc'] = $this->encrypter->encrypt($token);
            $values['callback_token_hash'] = $this->encrypter->hash($token);
        }
        $changedNumber = $existing !== null && ($existing['shortcode'] !== $shortcode || (int) $existing['mpesa_environment_id'] !== $environmentId);
        if ($changedNumber) {
            $values['urls_registered_at'] = null;
        }
        $this->credentials->save($values);
        $this->audit->record($existing === null ? 'create' : 'update', 'mpesa_credentials', $this->tenant->schoolId(), [
            'environment' => $this->lookups->codeFor('mpesa_environments', $environmentId),
            'type' => $this->lookups->codeFor('mpesa_shortcode_types', $typeId),
            'shortcode' => $shortcode,
            'secrets_changed' => array_map(static fn (string $k): string => substr($k, 0, -4), array_keys($secrets)),
        ]);
    }

    /** Asks Daraja for a token with the saved key and secret. */
    public function test(): string
    {
        $credentials = $this->requireCredentials();
        try {
            $this->daraja->token($credentials);
            $this->credentials->update(['last_checked_at' => gmdate('Y-m-d H:i:s'), 'last_check_ok' => 1]);
            return 'M-Pesa accepted the consumer key and secret.';
        } catch (DarajaException $e) {
            $this->credentials->update(['last_checked_at' => gmdate('Y-m-d H:i:s'), 'last_check_ok' => 0]);
            throw new ValidationException(['_form' => $e->getMessage()]);
        }
    }

    public function registerUrls(): string
    {
        $credentials = $this->requireCredentials();
        $urls = $this->callbackUrls() ?? throw new ValidationException(['_form' => 'Save the credentials first.']);
        if (!str_starts_with($urls['confirm'], 'https://')) {
            throw new ValidationException(['_form' => 'M-Pesa only sends payments to an https address. Set APP_URL or MPESA_CALLBACK_BASE_URL to the public https address first.']);
        }
        try {
            $message = $this->daraja->registerUrls($credentials, $urls['confirm'], $urls['validate']);
        } catch (DarajaException $e) {
            throw new ValidationException(['_form' => $e->getMessage()]);
        }
        $this->credentials->update(['urls_registered_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit->record('update', 'mpesa_credentials', $this->tenant->schoolId(), ['registered_urls' => true]);
        return $message;
    }

    /** Decrypted credentials of this school, or null when none are saved or they are switched off. */
    public function credentials(): ?DarajaCredentials
    {
        $row = $this->credentials->current();
        if ($row === null || (int) $row['is_active'] !== 1) {
            return null;
        }
        return self::fromRow($row, $this->encrypter);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row, Encrypter $encrypter): DarajaCredentials
    {
        return new DarajaCredentials(
            (string) $row['environment_code'],
            (string) $row['shortcode_type_code'],
            (string) $row['shortcode'],
            $row['till_number'] === null ? null : (string) $row['till_number'],
            $encrypter->decrypt((string) $row['consumer_key_enc']),
            $encrypter->decrypt((string) $row['consumer_secret_enc']),
            $row['passkey_enc'] === null ? null : $encrypter->decrypt((string) $row['passkey_enc']),
        );
    }

    /** @return array{confirm: string, validate: string, stk: string}|null */
    public function callbackUrls(): ?array
    {
        $row = $this->credentials->current();
        if ($row === null) {
            return null;
        }
        $token = $this->encrypter->decrypt((string) $row['callback_token_enc']);
        $base = rtrim($this->config->string('MPESA_CALLBACK_BASE_URL', $this->config->string('APP_URL')), '/');
        return [
            'confirm' => $base . $this->router->url('hooks.c2b.confirm', ['token' => $token]),
            'validate' => $base . $this->router->url('hooks.c2b.validate', ['token' => $token]),
            'stk' => $base . $this->router->url('hooks.stk', ['token' => $token]),
        ];
    }

    private function requireCredentials(): DarajaCredentials
    {
        return $this->credentials() ?? throw new ValidationException(['_form' => 'Save the Daraja credentials and switch them on first.']);
    }

    private static function hint(string $secret): string
    {
        return mb_strlen($secret) <= 4 ? '****' : '****' . mb_substr($secret, -4);
    }
}
