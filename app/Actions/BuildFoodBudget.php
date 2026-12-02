<?php

namespace App\Actions;

use App\Enums\Category;
use App\Enums\Subcategory;
use App\Models\FoodBudgetAddition;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BudgetSpread;
use App\Support\NonFoodMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class BuildFoodBudget
{
    public function __construct(private NonFoodMovement $movements) {}

    /**
     * The limit for a day is the base amount plus every addition day that is
     * inside that day's window. An addition day leaves the window on the same
     * day as the spending from that date.
     *
     * Spending is transactions only: rows the bank has booked and rows added
     * by hand or from a CSV. What the bank has reserved is reported apart, as
     * pending_total and remaining_today_including_pending, and moves no
     * other number.
     *
     * A row counts in full on its booked_on date. A row that is spread (see
     * BudgetSpread) counts day by day from its start date instead, wherever
     * booked_on is. Its days after today count nothing yet, and they are
     * known in advance, so the roll-off subtracts them as they come.
     *
     * @return array{
     *     timezone: string,
     *     today: string,
     *     amount: string,
     *     additions_total: string,
     *     effective_amount: string,
     *     window_days: int,
     *     spent: string,
     *     remaining_today: string,
     *     over_limit: bool,
     *     pending_review: string,
     *     pending_total: string,
     *     remaining_today_including_pending: string,
     *     additions: list<array{id: int, label: string, starts_on: string, ends_on: string, amount_per_day: string, days_in_window: int, amount_in_window: string}>,
     *     spread_purchases: list<array{transaction_id: int, payee: string, booked_on: string, amount: string, amount_per_day: string, starts_on: string, ends_on: string, days_in_window: int, amount_in_window: string}>,
     *     days: list<array{date: string, spent: string, spread: string, pending_review: string, addition: string}>,
     *     rolloff: list<array{date: string, drops: string, frees: string, spread: string, additions_total: string, effective_amount: string, remaining_if_no_new_spending: string}>
     * }
     */
    public function __invoke(User $user, ?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now('Europe/Oslo'))->timezone('Europe/Oslo')->startOfDay();
        $window = max(1, (int) ($user->food_budget_window_days ?: 7));
        $baseCents = $this->cents((string) ($user->food_budget_amount ?: '1400.00'));
        $start = $today->subDays($window - 1);
        $lastRolloff = $today->addDays($window);

        $windowDates = [];
        $rolloffDates = [];

        for ($offset = 0; $offset < $window; $offset++) {
            $windowDates[] = $start->addDays($offset)->toDateString();
            $rolloffDates[] = $today->addDays($offset + 1)->toDateString();
        }

        $transactions = $user->transactions()
            ->excludingSplitParents()
            ->excludingReserved()
            ->where(function (Builder $rows) use ($start, $today, $lastRolloff): void {
                $rows->where(function (Builder $booked) use ($start, $today): void {
                    $booked->whereDate('booked_on', '>=', $start->toDateString())
                        ->whereDate('booked_on', '<=', $today->toDateString());
                })->orWhere(function (Builder $spread) use ($lastRolloff): void {
                    $spread->whereNotNull('budget_spread_daily')
                        ->whereDate('budget_spread_start', '<=', $lastRolloff->toDateString());
                });
            })
            ->orderBy('id')
            ->get();

        $reservedCents = 0;

        $reserved = $user->pendingBankTransactions()
            ->foodBetween($start->toDateString(), $today->toDateString())
            ->get();

        foreach ($reserved as $row) {
            $reservedCents += abs($this->cents((string) $row->amount));
        }

        $bookedByDate = array_fill_keys($windowDates, 0);
        $pendingByDate = array_fill_keys($windowDates, 0);
        $spreadByDate = array_fill_keys([...$windowDates, ...$rolloffDates], 0);
        $spreadPurchases = [];

        foreach ($transactions as $transaction) {
            $counts = $this->counts($user, $transaction);

            if (! $counts && ! $this->isPending($user, $transaction)) {
                continue;
            }

            $spread = $transaction->budgetSpread();

            if (! $spread instanceof BudgetSpread) {
                $date = $transaction->booked_on->toDateString();

                if (! array_key_exists($date, $bookedByDate)) {
                    continue;
                }

                if ($counts) {
                    $bookedByDate[$date] += $this->cents((string) $transaction->amount);
                } else {
                    $pendingByDate[$date] += $this->cents((string) $transaction->amount);
                }

                continue;
            }

            if (! $counts) {
                foreach ($windowDates as $date) {
                    $pendingByDate[$date] += $spread->centsOn($date);
                }

                continue;
            }

            foreach (array_keys($spreadByDate) as $date) {
                $spreadByDate[$date] += $spread->centsOn($date);
            }

            $spreadPurchases[] = ['transaction' => $transaction, 'spread' => $spread];
        }

        $additions = $this->additions($user, $start, $lastRolloff);

        $days = [];
        $spentCents = 0;
        $pendingCents = 0;
        $additionsCents = 0;
        $spentByDate = [];
        $additionByDate = [];

        foreach ($windowDates as $date) {
            $daySpent = $bookedByDate[$date] + $spreadByDate[$date];
            $dayAddition = $this->additionOn($additions, $date);

            $spentByDate[$date] = $daySpent;
            $additionByDate[$date] = $dayAddition;
            $spentCents += $daySpent;
            $pendingCents += $pendingByDate[$date];
            $additionsCents += $dayAddition;
            $days[] = [
                'date' => $date,
                'spent' => $this->fromCents($daySpent),
                'spread' => $this->fromCents($spreadByDate[$date]),
                'pending_review' => $this->fromCents($pendingByDate[$date]),
                'addition' => $this->fromCents($dayAddition),
            ];
        }

        $effectiveCents = $baseCents + $additionsCents;
        $remainingCents = $effectiveCents - $spentCents;
        $rolloff = [];
        $freed = 0;
        $entered = 0;
        $windowAdditions = $additionsCents;

        foreach ($rolloffDates as $index => $date) {
            $drops = $windowDates[$index];
            $frees = $spentByDate[$drops];
            $freed += $frees;
            $entered += $spreadByDate[$date];
            $windowAdditions += $this->additionOn($additions, $date) - $additionByDate[$drops];
            $rolloff[] = [
                'date' => $date,
                'drops' => $drops,
                'frees' => $this->fromCents($frees),
                'spread' => $this->fromCents($spreadByDate[$date]),
                'additions_total' => $this->fromCents($windowAdditions),
                'effective_amount' => $this->fromCents($baseCents + $windowAdditions),
                'remaining_if_no_new_spending' => $this->fromCents($baseCents + $windowAdditions - $spentCents + $freed - $entered),
            ];
        }

        return [
            'timezone' => 'Europe/Oslo',
            'today' => $today->toDateString(),
            'amount' => $this->fromCents($baseCents),
            'additions_total' => $this->fromCents($additionsCents),
            'effective_amount' => $this->fromCents($effectiveCents),
            'window_days' => $window,
            'spent' => $this->fromCents($spentCents),
            'remaining_today' => $this->fromCents($remainingCents),
            'over_limit' => $remainingCents < 0,
            'pending_review' => $this->fromCents($pendingCents),
            'pending_total' => $this->fromCents($reservedCents),
            'remaining_today_including_pending' => $this->fromCents($remainingCents - $reservedCents),
            'additions' => $this->additionBreakdown($additions, $windowDates),
            'spread_purchases' => $this->spreadBreakdown($spreadPurchases, $windowDates),
            'days' => $days,
            'rolloff' => $rolloff,
        ];
    }

    /**
     * Additions that touch any day from the start of today's window to the
     * last roll-off date. Dates are compared as Y-m-d strings, so a day is
     * never counted twice or skipped when the clock changes.
     *
     * @return list<array{id: int, label: string, starts_on: string, ends_on: string, cents: int}>
     */
    private function additions(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values($user->foodBudgetAdditions()
            ->whereDate('ends_on', '>=', $from->toDateString())
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (FoodBudgetAddition $addition): array => [
                'id' => $addition->id,
                'label' => $addition->label,
                'starts_on' => $addition->starts_on->toDateString(),
                'ends_on' => $addition->ends_on->toDateString(),
                'cents' => $this->cents((string) $addition->amount_per_day),
            ])
            ->all());
    }

    /**
     * @param  list<array{id: int, label: string, starts_on: string, ends_on: string, cents: int}>  $additions
     */
    private function additionOn(array $additions, string $date): int
    {
        $cents = 0;

        foreach ($additions as $addition) {
            if ($addition['starts_on'] <= $date && $date <= $addition['ends_on']) {
                $cents += $addition['cents'];
            }
        }

        return $cents;
    }

    /**
     * @param  list<array{id: int, label: string, starts_on: string, ends_on: string, cents: int}>  $additions
     * @param  list<string>  $windowDates
     * @return list<array{id: int, label: string, starts_on: string, ends_on: string, amount_per_day: string, days_in_window: int, amount_in_window: string}>
     */
    private function additionBreakdown(array $additions, array $windowDates): array
    {
        $breakdown = [];

        foreach ($additions as $addition) {
            $daysInWindow = count(array_filter(
                $windowDates,
                fn (string $date): bool => $addition['starts_on'] <= $date && $date <= $addition['ends_on'],
            ));

            if ($daysInWindow === 0) {
                continue;
            }

            $breakdown[] = [
                'id' => $addition['id'],
                'label' => $addition['label'],
                'starts_on' => $addition['starts_on'],
                'ends_on' => $addition['ends_on'],
                'amount_per_day' => $this->fromCents($addition['cents']),
                'days_in_window' => $daysInWindow,
                'amount_in_window' => $this->fromCents($daysInWindow * $addition['cents']),
            ];
        }

        return $breakdown;
    }

    /**
     * The spread purchases that have at least one day in today's window,
     * earliest start first.
     *
     * @param  list<array{transaction: Transaction, spread: BudgetSpread}>  $purchases
     * @param  list<string>  $windowDates
     * @return list<array{transaction_id: int, payee: string, booked_on: string, amount: string, amount_per_day: string, starts_on: string, ends_on: string, days_in_window: int, amount_in_window: string}>
     */
    private function spreadBreakdown(array $purchases, array $windowDates): array
    {
        $breakdown = [];

        foreach ($purchases as ['transaction' => $transaction, 'spread' => $spread]) {
            $inWindow = array_filter(array_map($spread->centsOn(...), $windowDates));

            if ($inWindow === []) {
                continue;
            }

            $breakdown[] = [
                'transaction_id' => $transaction->id,
                'payee' => $transaction->payee,
                'booked_on' => $transaction->booked_on->toDateString(),
                'amount' => $this->fromCents($spread->totalCents),
                'amount_per_day' => $this->fromCents($spread->dailyCents),
                'starts_on' => $spread->startsOn,
                'ends_on' => $spread->endsOn(),
                'days_in_window' => count($inWindow),
                'amount_in_window' => $this->fromCents(array_sum($inWindow)),
            ];
        }

        usort($breakdown, fn (array $a, array $b): int => [$a['starts_on'], $a['transaction_id']] <=> [$b['starts_on'], $b['transaction_id']]);

        return $breakdown;
    }

    private function counts(User $user, Transaction $transaction): bool
    {
        if ($transaction->exclude_from_budget || $transaction->needs_review || ! $this->isFood($transaction)) {
            return false;
        }

        return ! $this->movements->isIgnored($user, $transaction->payee, $transaction->note);
    }

    private function isPending(User $user, Transaction $transaction): bool
    {
        if ($transaction->exclude_from_budget || ! $transaction->needs_review) {
            return false;
        }

        if ($transaction->subcategory instanceof Subcategory && ! $transaction->subcategory->countsAsFood()) {
            return false;
        }

        return ! $this->movements->isIgnored($user, $transaction->payee, $transaction->note);
    }

    private function isFood(Transaction $transaction): bool
    {
        if ($transaction->subcategory instanceof Subcategory && ! $transaction->subcategory->countsAsFood()) {
            return false;
        }

        $category = $transaction->category;

        return $category instanceof Category && $category->countsAsFood();
    }

    private function cents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';

        return $sign.number_format(abs($cents) / 100, 2, '.', '');
    }
}
