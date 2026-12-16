<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Repositories\LegalAcceptanceRepository;
use App\Repositories\LookupRepository;

/**
 * The terms of service and privacy policy: the values their text is filled with, the versions in
 * force, and which version each school accepted. Values come from .env (LEGAL_* and the app's
 * own names, contacts and billing settings). A value not set yet shows on the page as its
 * placeholder, such as {{COMPANY_ADDRESS}}, so the gap is plain to see.
 * See docs/15-privacy-and-consent.md.
 */
final class LegalService
{
    /** The version recorded while LEGAL_TERMS_VERSION or LEGAL_PRIVACY_VERSION is empty. */
    public const DRAFT = 'draft';

    /** Placeholder => .env key. */
    private const VALUES = [
        'APP_NAME' => 'APP_NAME',
        'COMPANY_NAME' => 'APP_COMPANY_NAME',
        'APP_STATUS_URL' => 'APP_STATUS_URL',
        'SUPPORT_EMAIL' => 'SUPPORT_EMAIL',
        'SUPPORT_PHONE' => 'SUPPORT_PHONE',
        'SUPPORT_HOURS' => 'SUPPORT_HOURS',
        'BILLING_TRIAL_DAYS' => 'BILLING_TRIAL_DAYS',
        'BILLING_INVOICE_DAYS_AHEAD' => 'BILLING_INVOICE_DAYS_AHEAD',
        'BILLING_GRACE_DAYS' => 'BILLING_GRACE_DAYS',
        'BILLING_SMS_MARGIN_PERCENT' => 'BILLING_SMS_MARGIN_PERCENT',
        'PLATFORM_MPESA_SHORTCODE' => 'PLATFORM_MPESA_SHORTCODE',
        'BACKUP_KEEP_DAYS' => 'BACKUP_KEEP_DAYS',
        'RETENTION_DAYS_AFTER_CLOSURE' => 'RETENTION_DAYS_AFTER_CLOSURE',
        'TERMS_VERSION' => 'LEGAL_TERMS_VERSION',
        'TERMS_EFFECTIVE_DATE' => 'LEGAL_TERMS_EFFECTIVE_DATE',
        'PRIVACY_VERSION' => 'LEGAL_PRIVACY_VERSION',
        'PRIVACY_EFFECTIVE_DATE' => 'LEGAL_PRIVACY_EFFECTIVE_DATE',
        'COMPANY_REGISTRATION_NO' => 'LEGAL_COMPANY_REGISTRATION_NO',
        'COMPANY_ADDRESS' => 'LEGAL_COMPANY_ADDRESS',
        'ODPC_REGISTRATION_NO' => 'LEGAL_ODPC_REGISTRATION_NO',
        'PRIVACY_EMAIL' => 'LEGAL_PRIVACY_EMAIL',
        'DATA_PROTECTION_OFFICER' => 'LEGAL_DATA_PROTECTION_OFFICER',
        'VAT_STATEMENT' => 'LEGAL_VAT_STATEMENT',
        'SUSPENSION_CLOSE_DAYS' => 'LEGAL_SUSPENSION_CLOSE_DAYS',
        'BILLING_RECORD_YEARS' => 'LEGAL_BILLING_RECORD_YEARS',
        'DISPUTE_VENUE' => 'LEGAL_DISPUTE_VENUE',
        'HOSTING_PROVIDER' => 'LEGAL_HOSTING_PROVIDER',
        'HOSTING_COUNTRY' => 'LEGAL_HOSTING_COUNTRY',
        'BACKUP_PROVIDER' => 'LEGAL_BACKUP_PROVIDER',
        'BACKUP_COUNTRY' => 'LEGAL_BACKUP_COUNTRY',
        'SMS_PROVIDER_NAME' => 'LEGAL_SMS_PROVIDER_NAME',
        'SMS_PROVIDER_COUNTRY' => 'LEGAL_SMS_PROVIDER_COUNTRY',
        'EMAIL_PROVIDER' => 'LEGAL_EMAIL_PROVIDER',
        'EMAIL_PROVIDER_COUNTRY' => 'LEGAL_EMAIL_PROVIDER_COUNTRY',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly LegalAcceptanceRepository $acceptances,
        private readonly LookupRepository $lookups,
    ) {
    }

    /** @return array<string, string> placeholder => value, '' where it is not set yet */
    public function values(): array
    {
        $values = [];
        foreach (self::VALUES as $placeholder => $key) {
            $values[$placeholder] = trim($this->config->string($key));
        }
        return $values;
    }

    /** @return array<string, string> placeholders with no value yet => the .env key that fills them */
    public function missing(): array
    {
        $values = $this->values();
        return array_filter(self::VALUES, static fn (string $key, string $placeholder): bool => $values[$placeholder] === '', ARRAY_FILTER_USE_BOTH);
    }

    /** @return array{terms: string, privacy: string} the versions in force, or "draft" while unset */
    public function versions(): array
    {
        return [
            'terms' => $this->version('LEGAL_TERMS_VERSION'),
            'privacy' => $this->version('LEGAL_PRIVACY_VERSION'),
        ];
    }

    private function version(string $key): string
    {
        $version = mb_substr(trim($this->config->string($key)), 0, 40);
        return $version === '' ? self::DRAFT : $version;
    }

    /** Records that a person accepted both documents for a school, at these versions. */
    public function record(int $schoolId, int $userId, string $termsVersion, string $privacyVersion, string $acceptedAt, ?string $ip): void
    {
        foreach (['terms' => $termsVersion, 'privacy' => $privacyVersion] as $code => $version) {
            $this->acceptances->create([
                'school_id' => $schoolId,
                'user_id' => $userId,
                'legal_document_type_id' => $this->lookups->idFor('legal_document_types', $code),
                'version' => $version,
                'accepted_at' => $acceptedAt,
                'ip' => $ip === null ? null : mb_substr($ip, 0, 45),
            ]);
        }
    }

    /**
     * Whether the school still has to accept a newer version. Only versions set in .env count:
     * while a document is a draft, nobody is asked again.
     */
    public function needsAcceptance(int $schoolId): bool
    {
        $accepted = $this->acceptances->latestForSchool($schoolId);
        foreach ($this->versions() as $code => $version) {
            if ($version !== self::DRAFT && ($accepted[$code] ?? null) !== $version) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string, mixed>> */
    public function history(int $schoolId): array
    {
        return $this->acceptances->forSchool($schoolId);
    }
}
