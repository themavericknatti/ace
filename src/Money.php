<?php

namespace Ace;

/**
 * Money — Immutable integer minor-unit (cents/kobo) money helper to avoid float rounding bugs.
 */
class Money
{
    private int $minorUnits;
    private string $currency;
    private int $decimals;

    private const SYMBOLS = [
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'NGN' => '₦',
        'GHS' => '₵',
        'KES' => 'KSh ',
        'ZAR' => 'R',
        'JPY' => '¥',
        'CAD' => 'CA$',
        'AUD' => 'A$',
    ];

    public function __construct(int $minorUnits, string $currency = 'USD', int $decimals = 2)
    {
        $this->minorUnits = $minorUnits;
        $this->currency = strtoupper(trim($currency));
        $this->decimals = max(0, $decimals);
    }

    public static function fromMinor(int $minorUnits, string $currency = 'USD', int $decimals = 2): self
    {
        return new self($minorUnits, $currency, $decimals);
    }

    public static function fromMajor(int|float|string $amount, string $currency = 'USD', int $decimals = 2): self
    {
        $factor = 10 ** max(0, $decimals);
        return new self((int) round(((float) $amount) * $factor), $currency, $decimals);
    }

    public function minor(): int
    {
        return $this->minorUnits;
    }

    public function major(): float
    {
        return $this->minorUnits / (10 ** $this->decimals);
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->minorUnits + $other->minorUnits, $this->currency, $this->decimals);
    }

    public function sub(self $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->minorUnits - $other->minorUnits, $this->currency, $this->decimals);
    }

    public function multiply(int|float $factor): self
    {
        return new self((int) round($this->minorUnits * $factor), $this->currency, $this->decimals);
    }

    public function percentage(int|float $percent): self
    {
        return $this->multiply($percent / 100);
    }

    public function isPositive(): bool
    {
        return $this->minorUnits > 0;
    }

    public function isNegative(): bool
    {
        return $this->minorUnits < 0;
    }

    public function isZero(): bool
    {
        return $this->minorUnits === 0;
    }

    public function format(?string $symbol = null): string
    {
        $prefix = $symbol ?? (self::SYMBOLS[$this->currency] ?? ($this->currency . ' '));
        $negative = $this->minorUnits < 0;
        $absMajor = abs($this->major());
        $formatted = number_format($absMajor, $this->decimals, '.', ',');
        return ($negative ? '-' : '') . $prefix . $formatted;
    }

    public static function formatAmount(int|float|string $amount, string $currency = 'USD', int $decimals = 2): string
    {
        return self::fromMajor($amount, $currency, $decimals)->format();
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new \InvalidArgumentException("Currency mismatch: {$this->currency} vs {$other->currency}.");
        }
    }
}
