<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\AuditDetails;
use App\Support\Money;
use App\Support\PersonName;
use App\Support\Phone;
use DateTimeImmutable;
use DateTimeZone;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class TwigExtension extends AbstractExtension
{
    /** @var array<string, string> */
    private array $assetVersions = [];

    public function __construct(
        private readonly Router $router,
        private readonly string $publicPath,
        private readonly string $timezone,
        private readonly string $currency,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('path', [$this->router, 'url']),
            new TwigFunction('asset', [$this, 'asset']),
            new TwigFunction('can', static fn (array $context, string $permission): bool => isset($context['auth']) && $context['auth']->canAny(...explode('|', $permission)), ['needs_context' => true]),
            new TwigFunction('expiry_tone', [$this, 'expiryTone']),
            new TwigFunction('query_with', static function (array $query, array $changes): array {
                return array_filter(array_merge($query, $changes), static fn ($v): bool => $v !== null && $v !== '');
            }),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('person_name', [PersonName::class, 'fromRow']),
            new TwigFilter('person_short', [PersonName::class, 'shortFromRow']),
            new TwigFilter('money', fn ($amount): string => Money::format($amount, $this->currency)),
            new TwigFilter('phone', [Phone::class, 'format']),
            new TwigFilter('local_date', fn ($value, string $format = 'j M Y'): string => $this->local($value, $format)),
            new TwigFilter('local_datetime', fn ($value): string => $this->local($value, 'j M Y, H:i')),
            new TwigFilter('local_time', fn ($value): string => $this->local($value, 'H:i')),
            new TwigFilter('local_day', fn ($value): string => $this->local($value, 'D j M')),
            new TwigFilter('audit_details', fn ($json): string => AuditDetails::format($json === null ? null : (string) $json, $this->timezone)),
        ];
    }

    /** Asset URL with a content hash so files can be cached for a year. */
    public function asset(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if (!isset($this->assetVersions[$path])) {
            $file = $this->publicPath . $path;
            $this->assetVersions[$path] = is_file($file) ? substr((string) md5_file($file), 0, 10) : '';
        }
        return $path . ($this->assetVersions[$path] !== '' ? '?v=' . $this->assetVersions[$path] : '');
    }

    /** Badge tone for an expiry date: danger when past, warning within 30 days, neutral otherwise or when empty. */
    public function expiryTone(?string $date): string
    {
        if ($date === null || $date === '') {
            return 'neutral';
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->format('Y-m-d');
        if ($date < $today) {
            return 'danger';
        }
        $soon = (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
        return $date <= $soon ? 'warning' : 'neutral';
    }

    /** UTC DATETIME from the database to Africa/Nairobi; plain dates are shown as they are. */
    private function local(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $string = (string) $value;
        if (strlen($string) === 10) {
            return (new DateTimeImmutable($string))->format($format);
        }
        return (new DateTimeImmutable($string, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->timezone))
            ->format($format);
    }
}
