<?php

declare(strict_types=1);

namespace App\Core;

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
            new TwigFilter('local_date', fn ($value): string => $this->local($value, 'j M Y')),
            new TwigFilter('local_datetime', fn ($value): string => $this->local($value, 'j M Y, H:i')),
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
