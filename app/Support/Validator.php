<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\ValidationException;
use DateTimeImmutable;

/**
 * Collects field errors while cleaning input. Each method returns the cleaned
 * value (or null) and records the first error per field.
 */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $input */
    public function __construct(private readonly array $input)
    {
    }

    public function error(string $field, string $message): void
    {
        $this->errors[$field] ??= $message;
    }

    public function hasError(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function throwIfFailed(): void
    {
        if ($this->errors !== []) {
            throw new ValidationException($this->errors);
        }
    }

    public function raw(string $field): string
    {
        $value = $this->input[$field] ?? '';
        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function text(string $field, string $label, bool $required = true, int $max = 255): ?string
    {
        $value = preg_replace('/\s+/u', ' ', $this->raw($field)) ?? '';
        if ($value === '') {
            if ($required) {
                $this->error($field, "Enter {$label}.");
            }
            return null;
        }
        if (mb_strlen($value) > $max) {
            $this->error($field, ucfirst($label) . " can be at most {$max} characters.");
        }
        return $value;
    }

    public function name(string $field, string $label, bool $required = true): ?string
    {
        $value = $this->text($field, $label, $required, 60);
        if ($value !== null && !preg_match("/^[\\p{L}][\\p{L}\\p{M}' .-]*$/u", $value)) {
            $this->error($field, ucfirst($label) . ' can only have letters, spaces, hyphens and apostrophes.');
        }
        return $value;
    }

    public function phone(string $field, bool $required = true): ?string
    {
        $value = $this->raw($field);
        if ($value === '') {
            if ($required) {
                $this->error($field, 'Enter a phone number.');
            }
            return null;
        }
        $phone = Phone::normalise($value);
        if ($phone === null) {
            $this->error($field, 'Enter a Kenyan mobile number, like 0712 345 678.');
        }
        return $phone;
    }

    public function email(string $field, bool $required = false): ?string
    {
        $value = mb_strtolower($this->raw($field));
        if ($value === '') {
            if ($required) {
                $this->error($field, 'Enter an email address.');
            }
            return null;
        }
        if (mb_strlen($value) > 191 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->error($field, 'Enter a valid email address.');
        }
        return $value;
    }

    /** Money in shillings; returns cents. */
    public function money(string $field, string $label, bool $required = true, int $minCents = 0, int $maxCents = 1_000_000_000): ?int
    {
        $value = $this->raw($field);
        if ($value === '') {
            if ($required) {
                $this->error($field, "Enter {$label}.");
            }
            return null;
        }
        $cents = Money::toCents($value);
        if ($cents === null) {
            $this->error($field, ucfirst($label) . ' must be an amount like 12500 or 12,500.50.');
            return null;
        }
        if ($cents < $minCents) {
            $this->error($field, ucfirst($label) . ' must be at least ' . Money::format(Money::toDecimal($minCents)) . '.');
        } elseif ($cents > $maxCents) {
            $this->error($field, ucfirst($label) . ' is too large.');
        }
        return $cents;
    }

    public function integer(string $field, string $label, int $min, int $max, bool $required = true): ?int
    {
        $value = $this->raw($field);
        if ($value === '') {
            if ($required) {
                $this->error($field, "Enter {$label}.");
            }
            return null;
        }
        if (!preg_match('/^-?\d+$/', $value) || (int) $value < $min || (int) $value > $max) {
            $this->error($field, ucfirst($label) . " must be a whole number from {$min} to {$max}.");
            return null;
        }
        return (int) $value;
    }

    /** Date as Y-m-d. */
    public function date(string $field, string $label, bool $required = true, ?string $min = null, ?string $max = null): ?string
    {
        $value = $this->raw($field);
        if ($value === '') {
            if ($required) {
                $this->error($field, "Enter {$label}.");
            }
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $this->error($field, ucfirst($label) . ' must be a real date.');
            return null;
        }
        if ($min !== null && $value < $min) {
            $this->error($field, ucfirst($label) . ' is too early.');
        } elseif ($max !== null && $value > $max) {
            $this->error($field, ucfirst($label) . ' is too late.');
        }
        return $value;
    }

    /**
     * An id that must be in a list of allowed ids.
     *
     * @param list<int> $allowed
     */
    public function choice(string $field, string $label, array $allowed, bool $required = true): ?int
    {
        $value = $this->raw($field);
        if ($value === '') {
            if ($required) {
                $this->error($field, "Choose {$label}.");
            }
            return null;
        }
        if (!ctype_digit($value) || !in_array((int) $value, $allowed, true)) {
            $this->error($field, "Choose {$label} from the list.");
            return null;
        }
        return (int) $value;
    }

    public function boolean(string $field): bool
    {
        return in_array($this->raw($field), ['1', 'on', 'true', 'yes'], true);
    }
}
