<?php

namespace App\Support;

use App\Models\Transaction;
use Carbon\CarbonImmutable;

/**
 * How one purchase counts in the food budget when it is spread over days:
 * the daily amount on every day from the start date, and whatever is left
 * on the last day. A negative amount is spread the same way, with a minus
 * on every day. The dates are calendar days in Europe/Oslo.
 */
final readonly class BudgetSpread
{
    private function __construct(
        public string $startsOn,
        public int $dailyCents,
        public int $totalCents,
    ) {}

    /**
     * Null when the row is not spread: one of the two fields is empty, or
     * there is no amount to spread.
     */
    public static function for(Transaction $transaction): ?self
    {
        if ($transaction->budget_spread_daily === null || $transaction->budget_spread_start === null) {
            return null;
        }

        $daily = self::cents($transaction->budget_spread_daily);
        $total = self::cents($transaction->amount);

        if ($daily <= 0 || $total === 0) {
            return null;
        }

        return new self($transaction->budget_spread_start->toDateString(), $daily, $total);
    }

    public function days(): int
    {
        return intdiv(abs($this->totalCents) + $this->dailyCents - 1, $this->dailyCents);
    }

    public function endsOn(): string
    {
        return $this->start()->addDays($this->days() - 1)->toDateString();
    }

    public function centsOn(string $date): int
    {
        $index = (int) $this->start()->diffInDays(CarbonImmutable::parse($date, 'UTC'));
        $total = abs($this->totalCents);
        $fullDays = intdiv($total, $this->dailyCents);

        $cents = match (true) {
            $index < 0, $index > $fullDays => 0,
            $index < $fullDays => $this->dailyCents,
            default => $total % $this->dailyCents,
        };

        return $this->totalCents < 0 ? -$cents : $cents;
    }

    /**
     * Days are counted between dates in UTC, where no day is 23 or 25 hours
     * long, so the clock change never skips or repeats a day.
     */
    private function start(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->startsOn, 'UTC');
    }

    private static function cents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
