<?php

use App\Actions\BuildFoodBudget;
use App\Actions\BuildOverview;
use App\Actions\SplitTransaction;
use App\Enums\BookingStatus;
use App\Enums\Category;
use App\Enums\Subcategory;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

/**
 * A made-up grocery purchase that counts in the food budget. With a daily
 * amount and a start date it is spread over days.
 *
 * @param  array<string, mixed>  $attributes
 */
function spreadPurchase(User $user, string $amount, string $bookedOn, ?string $daily = null, ?string $start = null, array $attributes = []): Transaction
{
    return Transaction::factory()->for($user)->create([
        'payee' => 'Testbutikk',
        'note' => null,
        'amount' => $amount,
        'booked_on' => $bookedOn,
        'category' => Category::Dagligvarer,
        'needs_review' => false,
        'exclude_from_budget' => false,
        'payment_method' => null,
        'budget_spread_daily' => $daily,
        'budget_spread_start' => $start,
        ...$attributes,
    ]);
}

function foodBudgetAt(User $user, string $time, string $timezone = 'Europe/Oslo'): array
{
    test()->travelTo(CarbonImmutable::parse($time, $timezone));

    return app(BuildFoodBudget::class)($user);
}

test('a spread purchase counts the daily amount on every day and the rest on the last day', function () {
    $spread = spreadPurchase(User::factory()->create(), '455.90', '2026-02-27', '6.00', '2026-03-01')->budgetSpread();

    $amounts = [];

    for ($date = CarbonImmutable::parse('2026-02-28'); $date->toDateString() <= '2026-05-17'; $date = $date->addDay()) {
        $amounts[$date->toDateString()] = $spread->centsOn($date->toDateString());
    }

    expect($spread->days())->toBe(76)
        ->and($spread->startsOn)->toBe('2026-03-01')
        ->and($spread->endsOn())->toBe('2026-05-15')
        ->and($amounts['2026-02-28'])->toBe(0)
        ->and($amounts['2026-03-01'])->toBe(600)
        ->and($amounts['2026-05-14'])->toBe(600)
        ->and($amounts['2026-05-15'])->toBe(590)
        ->and($amounts['2026-05-16'])->toBe(0)
        ->and(array_count_values($amounts))->toBe([0 => 3, 600 => 75, 590 => 1])
        ->and(array_sum($amounts))->toBe(45590);
});

test('the schedule has no rest day when the amount divides evenly, and one day when the daily amount covers it all', function () {
    $user = User::factory()->create();
    $firstDays = fn (Transaction $purchase): array => array_map(
        $purchase->budgetSpread()->centsOn(...),
        ['2026-02-28', '2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04'],
    );

    $even = spreadPurchase($user, '60.00', '2026-03-01', '20.00', '2026-03-01');
    $covered = spreadPurchase($user, '50.00', '2026-03-01', '80.00', '2026-03-01');
    $refund = spreadPurchase($user, '-25.00', '2026-03-01', '10.00', '2026-03-01');
    $smallest = spreadPurchase($user, '0.03', '2026-03-01', '0.01', '2026-03-01');

    expect($firstDays($even))->toBe([0, 2000, 2000, 2000, 0])
        ->and($even->budgetSpread()->days())->toBe(3)
        ->and($even->budgetSpread()->endsOn())->toBe('2026-03-03')
        ->and($firstDays($covered))->toBe([0, 5000, 0, 0, 0])
        ->and($covered->budgetSpread()->days())->toBe(1)
        ->and($covered->budgetSpread()->endsOn())->toBe('2026-03-01')
        ->and($firstDays($refund))->toBe([0, -1000, -1000, -500, 0])
        ->and($refund->budgetSpread()->endsOn())->toBe('2026-03-03')
        ->and($firstDays($smallest))->toBe([0, 1, 1, 1, 0]);
});

test('a purchase is not spread unless it has both a daily amount and a start date', function () {
    $user = User::factory()->create();

    expect(spreadPurchase($user, '455.90', '2026-03-08')->budgetSpread())->toBeNull()
        ->and(spreadPurchase($user, '455.90', '2026-03-08', '6.00')->budgetSpread())->toBeNull()
        ->and(spreadPurchase($user, '455.90', '2026-03-08', null, '2026-03-09')->budgetSpread())->toBeNull()
        ->and(spreadPurchase($user, '0.00', '2026-03-08', '6.00', '2026-03-09')->budgetSpread())->toBeNull()
        ->and(spreadPurchase($user, '455.90', '2026-03-08', '6.00', '2026-03-09')->budgetSpread())->not->toBeNull();
});

test('a spread purchase counts day by day in the food budget and keeps its date, amount and category', function () {
    $user = User::factory()->create();
    $capsules = spreadPurchase($user, '455.90', '2026-03-08', '6.00', '2026-03-09', ['payee' => 'Kapselbutikken']);
    spreadPurchase($user, '200.00', '2026-03-08');

    $status = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($status['spent'])->toBe('212.00')
        ->and($status['remaining_today'])->toBe('1188.00')
        ->and($status['over_limit'])->toBeFalse()
        ->and($status['days'][4])->toBe([
            'date' => '2026-03-08',
            'spent' => '200.00',
            'spread' => '0.00',
            'pending_review' => '0.00',
            'addition' => '0.00',
        ])
        ->and($status['days'][5])->toBe([
            'date' => '2026-03-09',
            'spent' => '6.00',
            'spread' => '6.00',
            'pending_review' => '0.00',
            'addition' => '0.00',
        ])
        ->and($status['days'][6]['spent'])->toBe('6.00')
        ->and($status['spread_purchases'])->toBe([[
            'transaction_id' => $capsules->id,
            'payee' => 'Kapselbutikken',
            'booked_on' => '2026-03-08',
            'amount' => '455.90',
            'amount_per_day' => '6.00',
            'starts_on' => '2026-03-09',
            'ends_on' => '2026-05-23',
            'days_in_window' => 2,
            'amount_in_window' => '12.00',
        ]]);

    $capsules->refresh();
    $overview = app(BuildOverview::class)($user, '2026-03');

    expect($capsules->booked_on->toDateString())->toBe('2026-03-08')
        ->and($capsules->amount)->toBe('455.90')
        ->and($capsules->category)->toBe(Category::Dagligvarer)
        ->and(round($overview['spent'], 2))->toBe(655.9)
        ->and(round(collect($overview['rows'])->firstWhere('name', 'Dagligvarer')['spent'], 2))->toBe(655.9);
});

test('the rest counts on the last day, and after that the purchase adds nothing more', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '100.00', '2026-03-06', '30.00', '2026-03-07');

    $lastDay = foodBudgetAt($user, '2026-03-10 12:00:00');
    $dayAfter = foodBudgetAt($user, '2026-03-11 12:00:00');

    expect(array_column($lastDay['days'], 'spent', 'date'))->toBe([
        '2026-03-04' => '0.00',
        '2026-03-05' => '0.00',
        '2026-03-06' => '0.00',
        '2026-03-07' => '30.00',
        '2026-03-08' => '30.00',
        '2026-03-09' => '30.00',
        '2026-03-10' => '10.00',
    ])
        ->and($lastDay['spent'])->toBe('100.00')
        ->and($lastDay['spread_purchases'][0]['ends_on'])->toBe('2026-03-10')
        ->and($lastDay['spread_purchases'][0]['days_in_window'])->toBe(4)
        ->and($lastDay['spread_purchases'][0]['amount_in_window'])->toBe('100.00')
        ->and($lastDay['rolloff'][0]['spread'])->toBe('0.00')
        ->and($dayAfter['days'][6])->toBe([
            'date' => '2026-03-11',
            'spent' => '0.00',
            'spread' => '0.00',
            'pending_review' => '0.00',
            'addition' => '0.00',
        ])
        ->and($dayAfter['spent'])->toBe('100.00')
        ->and($dayAfter['remaining_today'])->toBe('1300.00');
});

test('days in the future do not count until they come', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '100.00', '2026-03-10', '30.00', '2026-03-11');

    $before = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($before['spent'])->toBe('0.00')
        ->and($before['remaining_today'])->toBe('1400.00')
        ->and($before['spread_purchases'])->toBe([])
        ->and(array_column($before['days'], 'spent'))->toBe(array_fill(0, 7, '0.00'))
        ->and($before['rolloff'][0])->toBe([
            'date' => '2026-03-11',
            'drops' => '2026-03-04',
            'frees' => '0.00',
            'spread' => '30.00',
            'additions_total' => '0.00',
            'effective_amount' => '1400.00',
            'remaining_if_no_new_spending' => '1370.00',
        ])
        ->and(array_column($before['rolloff'], 'spread'))->toBe(['30.00', '30.00', '30.00', '10.00', '0.00', '0.00', '0.00'])
        ->and($before['rolloff'][3]['remaining_if_no_new_spending'])->toBe('1300.00')
        ->and($before['rolloff'][6]['remaining_if_no_new_spending'])->toBe('1300.00');

    $firstDay = foodBudgetAt($user, '2026-03-11 00:01:00');
    $lastDay = foodBudgetAt($user, '2026-03-14 12:00:00');

    expect($firstDay['spent'])->toBe('30.00')
        ->and($firstDay['days'][6]['spread'])->toBe('30.00')
        ->and($firstDay['spread_purchases'][0]['days_in_window'])->toBe(1)
        ->and($lastDay['spent'])->toBe('100.00');
});

test('days that have left the window no longer count', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '100.00', '2026-02-27', '30.00', '2026-03-01');

    $allInside = foodBudgetAt($user, '2026-03-07 12:00:00');
    $lastDayInside = foodBudgetAt($user, '2026-03-10 23:59:00');
    $allOutside = foodBudgetAt($user, '2026-03-11 00:01:00');

    expect($allInside['days'][0]['date'])->toBe('2026-03-01')
        ->and($allInside['spent'])->toBe('100.00')
        ->and($lastDayInside['days'][0])->toBe([
            'date' => '2026-03-04',
            'spent' => '10.00',
            'spread' => '10.00',
            'pending_review' => '0.00',
            'addition' => '0.00',
        ])
        ->and($lastDayInside['spent'])->toBe('10.00')
        ->and($lastDayInside['remaining_today'])->toBe('1390.00')
        ->and($lastDayInside['spread_purchases'][0]['days_in_window'])->toBe(1)
        ->and($lastDayInside['spread_purchases'][0]['amount_in_window'])->toBe('10.00')
        ->and($lastDayInside['rolloff'][0]['frees'])->toBe('10.00')
        ->and($lastDayInside['rolloff'][0]['remaining_if_no_new_spending'])->toBe('1400.00')
        ->and($allOutside['days'][0]['date'])->toBe('2026-03-05')
        ->and($allOutside['spent'])->toBe('0.00')
        ->and($allOutside['remaining_today'])->toBe('1400.00')
        ->and($allOutside['spread_purchases'])->toBe([]);
});

test('a spread longer than the window counts the daily amount on every window day', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '455.90', '2026-01-30', '6.00', '2026-02-01');

    $status = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($status['spent'])->toBe('42.00')
        ->and($status['remaining_today'])->toBe('1358.00')
        ->and(array_column($status['days'], 'spread'))->toBe(array_fill(0, 7, '6.00'))
        ->and($status['spread_purchases'][0]['days_in_window'])->toBe(7)
        ->and(array_column($status['rolloff'], 'frees'))->toBe(array_fill(0, 7, '6.00'))
        ->and(array_column($status['rolloff'], 'spread'))->toBe(array_fill(0, 7, '6.00'))
        ->and(array_column($status['rolloff'], 'remaining_if_no_new_spending'))->toBe(array_fill(0, 7, '1358.00'));
});

test('the roll-off subtracts the spread days to come and matches what each later day reports', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '200.00', '2026-03-04');
    spreadPurchase($user, '100.00', '2026-03-09', '30.00', '2026-03-09');

    $status = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($status['spent'])->toBe('260.00')
        ->and($status['remaining_today'])->toBe('1140.00')
        ->and(array_column($status['rolloff'], 'frees'))->toBe(['200.00', '0.00', '0.00', '0.00', '0.00', '30.00', '30.00'])
        ->and(array_column($status['rolloff'], 'spread'))->toBe(['30.00', '10.00', '0.00', '0.00', '0.00', '0.00', '0.00'])
        ->and(array_column($status['rolloff'], 'remaining_if_no_new_spending'))->toBe([
            '1310.00', '1300.00', '1300.00', '1300.00', '1300.00', '1330.00', '1360.00',
        ]);

    foreach ($status['rolloff'] as $step) {
        expect(foodBudgetAt($user, $step['date'].' 12:00:00')['remaining_today'])
            ->toBe($step['remaining_if_no_new_spending']);
    }
});

test('purchases without spreading count as before', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '80.00', '2026-03-03');
    $counted = spreadPurchase($user, '200.00', '2026-03-04');
    spreadPurchase($user, '50.00', '2026-03-10');

    $plain = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($plain['spent'])->toBe('250.00')
        ->and($plain['remaining_today'])->toBe('1150.00')
        ->and(array_column($plain['days'], 'spent'))->toBe(['200.00', '0.00', '0.00', '0.00', '0.00', '0.00', '50.00'])
        ->and(array_column($plain['days'], 'spread'))->toBe(array_fill(0, 7, '0.00'))
        ->and($plain['spread_purchases'])->toBe([])
        ->and($plain['rolloff'][0]['frees'])->toBe('200.00')
        ->and($plain['rolloff'][0]['remaining_if_no_new_spending'])->toBe('1350.00')
        ->and($plain['rolloff'][6]['remaining_if_no_new_spending'])->toBe('1400.00')
        ->and(array_column($plain['rolloff'], 'spread'))->toBe(array_fill(0, 7, '0.00'));

    $counted->update(['budget_spread_daily' => '25.00', 'budget_spread_start' => '2026-03-04']);

    expect(app(BuildFoodBudget::class)($user)['spent'])->toBe('225.00');

    $counted->update(['budget_spread_daily' => null, 'budget_spread_start' => null]);

    expect(app(BuildFoodBudget::class)($user))->toBe($plain);

    $counted->update(['budget_spread_daily' => '25.00']);

    expect(app(BuildFoodBudget::class)($user))->toBe($plain);

    $counted->update(['budget_spread_daily' => null, 'budget_spread_start' => '2026-03-09']);

    expect(app(BuildFoodBudget::class)($user))->toBe($plain);
});

test('spreading does not make a row count that would not count without it', function () {
    $user = User::factory()->create();
    $spread = ['2026-03-01', '10.00', '2026-03-04'];

    spreadPurchase($user, '70.00', ...$spread);
    spreadPurchase($user, '70.00', ...[...$spread, ['category' => Category::Klaer]]);
    spreadPurchase($user, '70.00', ...[...$spread, ['exclude_from_budget' => true]]);
    spreadPurchase($user, '70.00', ...[...$spread, ['subcategory' => Subcategory::Husholdning]]);
    spreadPurchase($user, '70.00', ...[...$spread, ['booking_status' => BookingStatus::Pending]]);
    spreadPurchase($user, '70.00', ...[...$spread, ['category' => null, 'needs_review' => true]]);
    spreadPurchase(User::factory()->create(), '70.00', ...$spread);

    $parent = spreadPurchase($user, '70.00', ...$spread);
    $parent->children()->create([
        'user_id' => $user->id,
        'booked_on' => '2026-03-01',
        'amount' => '70.00',
        'category' => Category::Klaer,
        'payee' => 'Testbutikk',
    ]);

    $status = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($status['spent'])->toBe('70.00')
        ->and($status['pending_review'])->toBe('70.00')
        ->and(array_column($status['days'], 'spent'))->toBe(array_fill(0, 7, '10.00'))
        ->and(array_column($status['days'], 'pending_review'))->toBe(array_fill(0, 7, '10.00'))
        ->and($status['spread_purchases'])->toHaveCount(1);
});

test('a spread day follows Europe/Oslo around midnight utc', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '100.00', '2026-01-15', '30.00', '2026-01-16');

    $eveningBefore = foodBudgetAt($user, '2026-01-15 22:30:00', 'UTC');
    $firstDay = foodBudgetAt($user, '2026-01-15 23:30:00', 'UTC');
    $lastDayInWindow = foodBudgetAt($user, '2026-01-25 22:30:00', 'UTC');
    $lastDayGone = foodBudgetAt($user, '2026-01-25 23:30:00', 'UTC');

    expect($eveningBefore['today'])->toBe('2026-01-15')
        ->and($eveningBefore['spent'])->toBe('0.00')
        ->and($eveningBefore['rolloff'][0]['spread'])->toBe('30.00')
        ->and($firstDay['today'])->toBe('2026-01-16')
        ->and($firstDay['timezone'])->toBe('Europe/Oslo')
        ->and($firstDay['spent'])->toBe('30.00')
        ->and($firstDay['days'][6]['spread'])->toBe('30.00')
        ->and($lastDayInWindow['today'])->toBe('2026-01-25')
        ->and($lastDayInWindow['days'][0]['date'])->toBe('2026-01-19')
        ->and($lastDayInWindow['spent'])->toBe('10.00')
        ->and($lastDayGone['today'])->toBe('2026-01-26')
        ->and($lastDayGone['spent'])->toBe('0.00');
});

test('the clock change does not skip or repeat a spread day', function () {
    $user = User::factory()->create();
    spreadPurchase($user, '70.00', '2026-03-27', '10.00', '2026-03-27');
    spreadPurchase($user, '70.00', '2026-10-23', '10.00', '2026-10-23');

    $spring = foodBudgetAt($user, '2026-04-02 12:00:00');
    $autumn = foodBudgetAt($user, '2026-10-29 12:00:00');

    expect($spring['spent'])->toBe('70.00')
        ->and(array_column($spring['days'], 'spread', 'date'))->toBe([
            '2026-03-27' => '10.00',
            '2026-03-28' => '10.00',
            '2026-03-29' => '10.00',
            '2026-03-30' => '10.00',
            '2026-03-31' => '10.00',
            '2026-04-01' => '10.00',
            '2026-04-02' => '10.00',
        ])
        ->and($spring['spread_purchases'])->toHaveCount(1)
        ->and($spring['spread_purchases'][0]['ends_on'])->toBe('2026-04-02')
        ->and($spring['rolloff'][0]['spread'])->toBe('0.00')
        ->and($autumn['spent'])->toBe('70.00')
        ->and(array_column($autumn['days'], 'spread', 'date'))->toBe([
            '2026-10-23' => '10.00',
            '2026-10-24' => '10.00',
            '2026-10-25' => '10.00',
            '2026-10-26' => '10.00',
            '2026-10-27' => '10.00',
            '2026-10-28' => '10.00',
            '2026-10-29' => '10.00',
        ])
        ->and($autumn['spread_purchases'])->toHaveCount(1)
        ->and($autumn['spread_purchases'][0]['ends_on'])->toBe('2026-10-29')
        ->and($autumn['rolloff'][0]['spread'])->toBe('0.00');
});

test('the window length decides how many spread days count', function () {
    $user = User::factory()->create(['food_budget_amount' => '600.00', 'food_budget_window_days' => 3]);
    spreadPurchase($user, '100.00', '2026-03-06', '30.00', '2026-03-07');

    $status = foodBudgetAt($user, '2026-03-10 12:00:00');

    expect($status['window_days'])->toBe(3)
        ->and(array_column($status['days'], 'spent', 'date'))->toBe([
            '2026-03-08' => '30.00',
            '2026-03-09' => '30.00',
            '2026-03-10' => '10.00',
        ])
        ->and($status['spent'])->toBe('70.00')
        ->and($status['remaining_today'])->toBe('530.00')
        ->and($status['spread_purchases'][0]['days_in_window'])->toBe(3)
        ->and($status['rolloff'][2]['remaining_if_no_new_spending'])->toBe('600.00');
});

test('the api sets, changes and removes the spreading with patch, and the food budget follows', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Oslo'));

    $user = User::factory()->create();
    $token = $user->createToken('Personlig regnskapsfører')->plainTextToken;
    $purchase = spreadPurchase($user, '455.90', '2026-03-08', null, null, ['payee' => 'Kapselbutikken']);

    $this->withToken($token)
        ->getJson('/api/food-budget')
        ->assertOk()
        ->assertJsonPath('spent', '455.90')
        ->assertJsonPath('days.4.spent', '455.90')
        ->assertJsonPath('spread_purchases', []);

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$purchase->id, [
            'budget_spread_daily' => 6,
            'budget_spread_start' => '2026-03-09',
        ])
        ->assertOk()
        ->assertJsonPath('id', $purchase->id)
        ->assertJsonPath('budget_spread_daily', '6.00')
        ->assertJsonPath('budget_spread_start', '2026-03-09')
        ->assertJsonPath('budget_spread_end', '2026-05-23')
        ->assertJsonPath('amount', '455.90')
        ->assertJsonPath('category', 'Dagligvarer');

    expect($purchase->fresh()->booked_on->toDateString())->toBe('2026-03-08');

    $this->withToken($token)
        ->getJson('/api/food-budget')
        ->assertOk()
        ->assertJsonPath('spent', '12.00')
        ->assertJsonPath('remaining_today', '1388.00')
        ->assertJsonPath('days.4.spent', '0.00')
        ->assertJsonPath('days.5.spent', '6.00')
        ->assertJsonPath('days.5.spread', '6.00')
        ->assertJsonPath('days.6.spent', '6.00')
        ->assertJsonCount(1, 'spread_purchases')
        ->assertJsonPath('spread_purchases.0.transaction_id', $purchase->id)
        ->assertJsonPath('spread_purchases.0.payee', 'Kapselbutikken')
        ->assertJsonPath('spread_purchases.0.booked_on', '2026-03-08')
        ->assertJsonPath('spread_purchases.0.amount', '455.90')
        ->assertJsonPath('spread_purchases.0.amount_per_day', '6.00')
        ->assertJsonPath('spread_purchases.0.starts_on', '2026-03-09')
        ->assertJsonPath('spread_purchases.0.ends_on', '2026-05-23')
        ->assertJsonPath('spread_purchases.0.days_in_window', 2)
        ->assertJsonPath('spread_purchases.0.amount_in_window', '12.00')
        ->assertJsonPath('rolloff.0.spread', '6.00')
        ->assertJsonPath('rolloff.0.remaining_if_no_new_spending', '1382.00');

    $this->withToken($token)
        ->getJson('/api/transactions?month=2026-03')
        ->assertOk()
        ->assertJsonPath('0.budget_spread_daily', '6.00')
        ->assertJsonPath('0.budget_spread_start', '2026-03-09')
        ->assertJsonPath('0.budget_spread_end', '2026-05-23');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$purchase->id, ['note' => 'kapsler'])
        ->assertOk()
        ->assertJsonPath('note', 'kapsler')
        ->assertJsonPath('budget_spread_daily', '6.00')
        ->assertJsonPath('budget_spread_start', '2026-03-09');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$purchase->id, ['budget_spread_start' => '2026-03-10'])
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', '6.00')
        ->assertJsonPath('budget_spread_start', '2026-03-10')
        ->assertJsonPath('budget_spread_end', '2026-05-24');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$purchase->id, ['budget_spread_daily' => '8.5'])
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', '8.50')
        ->assertJsonPath('budget_spread_start', '2026-03-10')
        ->assertJsonPath('budget_spread_end', '2026-05-02');

    $this->withToken($token)
        ->getJson('/api/food-budget')
        ->assertOk()
        ->assertJsonPath('spent', '8.50');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$purchase->id, ['budget_spread_daily' => null])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['budget_spread_daily']);

    expect($purchase->fresh()->budget_spread_daily)->toBe('8.50');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$purchase->id, [
            'budget_spread_daily' => null,
            'budget_spread_start' => null,
        ])
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', null)
        ->assertJsonPath('budget_spread_start', null)
        ->assertJsonPath('budget_spread_end', null);

    $this->withToken($token)
        ->getJson('/api/food-budget')
        ->assertOk()
        ->assertJsonPath('spent', '455.90')
        ->assertJsonPath('days.4.spent', '455.90')
        ->assertJsonPath('spread_purchases', []);
});

test('the api rejects a spreading that is incomplete or out of range', function (array $payload, string $field) {
    $user = User::factory()->create();
    $purchase = spreadPurchase($user, '455.90', '2026-03-08');

    $this->withToken($user->createToken('test')->plainTextToken)
        ->patchJson('/api/transactions/'.$purchase->id, $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect($purchase->fresh()->budget_spread_daily)->toBeNull()
        ->and($purchase->fresh()->budget_spread_start)->toBeNull();
})->with([
    'a daily amount without a start date' => [['budget_spread_daily' => '6.00'], 'budget_spread_start'],
    'a start date without a daily amount' => [['budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a start date with an empty daily amount' => [['budget_spread_daily' => null, 'budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a daily amount of zero' => [['budget_spread_daily' => 0, 'budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a negative daily amount' => [['budget_spread_daily' => -6, 'budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a daily amount below one øre' => [['budget_spread_daily' => '0.004', 'budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a daily amount that is not a number' => [['budget_spread_daily' => 'seks', 'budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a daily amount above the limit' => [['budget_spread_daily' => 1000001, 'budget_spread_start' => '2026-03-09'], 'budget_spread_daily'],
    'a start date in another format' => [['budget_spread_daily' => '6.00', 'budget_spread_start' => '09.03.2026'], 'budget_spread_start'],
    'a start date with a time' => [['budget_spread_daily' => '6.00', 'budget_spread_start' => '2026-03-09 12:00:00'], 'budget_spread_start'],
    'a start date that does not exist' => [['budget_spread_daily' => '6.00', 'budget_spread_start' => '2026-02-30'], 'budget_spread_start'],
]);

test('only the owner can set the spreading', function () {
    $user = User::factory()->create();
    $theirs = spreadPurchase(User::factory()->create(), '455.90', '2026-03-08');
    $payload = ['budget_spread_daily' => '6.00', 'budget_spread_start' => '2026-03-09'];

    $this->patchJson('/api/transactions/'.$theirs->id, $payload)->assertUnauthorized();

    $this->withToken($user->createToken('test')->plainTextToken)
        ->patchJson('/api/transactions/'.$theirs->id, $payload)
        ->assertForbidden();

    expect($theirs->fresh()->budgetSpread())->toBeNull();
});

test('a transaction can be created with spreading through the api', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Oslo'));

    $user = User::factory()->create();
    $token = $user->createToken('test')->plainTextToken;
    $purchase = [
        'booked_on' => '2026-03-10',
        'amount' => '100.00',
        'payee' => 'Kapselbutikken',
        'category' => 'Dagligvarer',
    ];

    $this->withToken($token)
        ->postJson('/api/transactions', [...$purchase, 'budget_spread_daily' => '30', 'budget_spread_start' => '2026-03-10'])
        ->assertCreated()
        ->assertJsonPath('amount', '100.00')
        ->assertJsonPath('budget_spread_daily', '30.00')
        ->assertJsonPath('budget_spread_start', '2026-03-10')
        ->assertJsonPath('budget_spread_end', '2026-03-13');

    $this->withToken($token)
        ->postJson('/api/transactions', $purchase)
        ->assertCreated()
        ->assertJsonPath('budget_spread_daily', null)
        ->assertJsonPath('budget_spread_start', null)
        ->assertJsonPath('budget_spread_end', null);

    $this->withToken($token)
        ->postJson('/api/transactions', [...$purchase, 'budget_spread_daily' => '30'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['budget_spread_start']);

    expect($user->transactions()->count())->toBe(2)
        ->and(app(BuildFoodBudget::class)($user)['spent'])->toBe('130.00');
});

test('a split line can be spread while the other lines count on the purchase date', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Oslo'));

    $user = User::factory()->create();
    $token = $user->createToken('test')->plainTextToken;
    $parent = spreadPurchase($user, '300.00', '2026-03-10');

    $response = $this->withToken($token)
        ->postJson('/api/transactions/'.$parent->id.'/split', [
            'lines' => [
                ['category' => 'Dagligvarer', 'subcategory' => 'Matvarer', 'amount' => '200.00'],
                [
                    'category' => 'Dagligvarer',
                    'subcategory' => 'Kaffe og melk',
                    'amount' => '100.00',
                    'budget_spread_daily' => 30,
                    'budget_spread_start' => '2026-03-10',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', null)
        ->assertJsonPath('children.0.budget_spread_daily', null)
        ->assertJsonPath('children.0.budget_spread_start', null)
        ->assertJsonPath('children.0.budget_spread_end', null)
        ->assertJsonPath('children.1.amount', '100.00')
        ->assertJsonPath('children.1.budget_spread_daily', '30.00')
        ->assertJsonPath('children.1.budget_spread_start', '2026-03-10')
        ->assertJsonPath('children.1.budget_spread_end', '2026-03-13');

    $lineId = $response->json('children.1.id');

    $this->withToken($token)
        ->getJson('/api/food-budget')
        ->assertOk()
        ->assertJsonPath('spent', '230.00')
        ->assertJsonPath('days.6.spread', '30.00')
        ->assertJsonCount(1, 'spread_purchases')
        ->assertJsonPath('spread_purchases.0.transaction_id', $lineId)
        ->assertJsonPath('spread_purchases.0.amount', '100.00');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$lineId, ['budget_spread_daily' => '50'])
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', '50.00')
        ->assertJsonPath('budget_spread_start', '2026-03-10')
        ->assertJsonPath('budget_spread_end', '2026-03-11');

    expect(app(BuildFoodBudget::class)($user)['spent'])->toBe('250.00');

    $this->withToken($token)
        ->patchJson('/api/transactions/'.$parent->id, [
            'budget_spread_daily' => '10.00',
            'budget_spread_start' => '2026-03-10',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['budget_spread_daily']);

    $this->withToken($token)
        ->postJson('/api/transactions/'.$parent->id.'/split', [
            'lines' => [
                ['category' => 'Dagligvarer', 'subcategory' => 'Matvarer', 'amount' => '200.00'],
                ['category' => 'Dagligvarer', 'subcategory' => 'Kaffe og melk', 'amount' => '100.00', 'budget_spread_daily' => 30],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.1.budget_spread_start']);

    expect($parent->fresh()->budgetSpread())->toBeNull()
        ->and($parent->children()->pluck('id')->all())->toContain($lineId)
        ->and(app(BuildFoodBudget::class)($user)['spent'])->toBe('250.00');

    $this->withToken($token)
        ->postJson('/api/transactions/'.$parent->id.'/split', [
            'lines' => [
                ['category' => 'Dagligvarer', 'subcategory' => 'Matvarer', 'amount' => '200.00'],
                ['category' => 'Dagligvarer', 'subcategory' => 'Kaffe og melk', 'amount' => '100.00'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('children.1.budget_spread_daily', null)
        ->assertJsonPath('children.1.budget_spread_start', null);

    expect(app(BuildFoodBudget::class)($user)['spent'])->toBe('300.00');
});

test('splitting a spread purchase removes its own spreading, so the lines decide', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Oslo'));

    $user = User::factory()->create();
    $token = $user->createToken('test')->plainTextToken;
    $parent = spreadPurchase($user, '300.00', '2026-03-10', '30.00', '2026-03-10');
    $inInbox = spreadPurchase($user, '90.00', '2026-03-10', '30.00', '2026-03-10');

    expect(app(BuildFoodBudget::class)($user)['spent'])->toBe('60.00');

    $this->withToken($token)
        ->postJson('/api/transactions/'.$parent->id.'/split', [
            'lines' => [
                ['category' => 'Dagligvarer', 'subcategory' => 'Matvarer', 'amount' => '200.00'],
                ['category' => 'Dagligvarer', 'subcategory' => 'Kaffe og melk', 'amount' => '100.00'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', null)
        ->assertJsonPath('budget_spread_start', null)
        ->assertJsonPath('budget_spread_end', null);

    expect($parent->fresh()->budgetSpread())->toBeNull()
        ->and(app(BuildFoodBudget::class)($user)['spent'])->toBe('330.00');

    $this->withToken($token)
        ->deleteJson('/api/transactions/'.$parent->id.'/split')
        ->assertOk()
        ->assertJsonPath('budget_spread_daily', null);

    expect(app(BuildFoodBudget::class)($user)['spent'])->toBe('330.00');

    app(SplitTransaction::class)($inInbox, '40.00', Category::Dagligvarer, Category::Servering);

    expect($inInbox->fresh()->budgetSpread())->toBeNull()
        ->and(app(BuildFoodBudget::class)($user)['spent'])->toBe('390.00');
});

test('the transaction list shows the spreading and lets the user set, change and remove it', function () {
    $user = User::factory()->create();
    $purchase = spreadPurchase($user, '455.90', '2026-03-08', null, null, ['payee' => 'Kapselbutikken']);

    $this->actingAs($user);

    $page = Livewire::test('pages::transactions.index')
        ->set('month', '2026-03')
        ->assertSee('Utjevn i matbudsjettet')
        ->assertDontSee('Utjevnet i matbudsjettet')
        ->assertDontSee('Lagre utjevning')
        ->call('editSpread', $purchase->id)
        ->assertSet('spreadId', $purchase->id)
        ->assertSet('spreadDaily', '')
        ->assertSet('spreadStart', '2026-03-08')
        ->assertSee('Lagre utjevning')
        ->assertDontSee('Fjern utjevning')
        ->set('spreadDaily', '6')
        ->set('spreadStart', '2026-03-09')
        ->call('saveSpread')
        ->assertHasNoErrors()
        ->assertSet('spreadId', null)
        ->assertSee('Utjevnet i matbudsjettet: 6,00 kr per dag fra 09.03.2026 til og med 23.05.2026 (76 dager).')
        ->assertSee('Endre utjevning')
        ->assertSee('455,90');

    expect($purchase->fresh()->budget_spread_daily)->toBe('6.00')
        ->and($purchase->fresh()->budget_spread_start->toDateString())->toBe('2026-03-09')
        ->and($purchase->fresh()->amount)->toBe('455.90')
        ->and($purchase->fresh()->booked_on->toDateString())->toBe('2026-03-08');

    $page->call('editSpread', $purchase->id)
        ->assertSet('spreadDaily', '6.00')
        ->assertSet('spreadStart', '2026-03-09')
        ->assertSee('Fjern utjevning')
        ->set('spreadDaily', '0')
        ->call('saveSpread')
        ->assertHasErrors(['spreadDaily'])
        ->set('spreadDaily', '6')
        ->set('spreadStart', '')
        ->call('saveSpread')
        ->assertHasErrors(['spreadStart'])
        ->call('cancelSpread')
        ->assertSet('spreadId', null)
        ->assertDontSee('Lagre utjevning');

    expect($purchase->fresh()->budget_spread_daily)->toBe('6.00');

    $page->call('removeSpread', $purchase->id)
        ->assertDontSee('Utjevnet i matbudsjettet')
        ->assertSee('Utjevn i matbudsjettet');

    expect($purchase->fresh()->budgetSpread())->toBeNull();
});

test('a user cannot spread another users transaction in the transaction list', function () {
    $user = User::factory()->create();
    $theirs = spreadPurchase(User::factory()->create(), '455.90', '2026-03-08', '6.00', '2026-03-09');

    $this->actingAs($user);

    $page = fn () => Livewire::test('pages::transactions.index');

    expect(fn () => $page()->call('editSpread', $theirs->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $page()->call('removeSpread', $theirs->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $page()
            ->set('spreadId', $theirs->id)
            ->set('spreadDaily', '1')
            ->set('spreadStart', '2026-03-09')
            ->call('saveSpread'))->toThrow(ModelNotFoundException::class)
        ->and($theirs->fresh()->budget_spread_daily)->toBe('6.00')
        ->and($theirs->fresh()->budget_spread_start->toDateString())->toBe('2026-03-09');
});

test('the food budget page shows what the spread purchases add', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Oslo'));

    $user = User::factory()->create();
    spreadPurchase($user, '455.90', '2026-03-08', '6.00', '2026-03-09', ['payee' => 'Kapselbutikken']);
    spreadPurchase($user, '100.00', '2026-03-10', '30.00', '2026-03-11', ['payee' => 'Fremtidsbutikken']);

    $this->actingAs($user);

    Livewire::test('pages::mat.index')
        ->assertSee('1 388')
        ->assertSee('Herav 6 kr fra utjevnede kjøp')
        ->assertSee('Utjevnede kjøp')
        ->assertSee('Kapselbutikken')
        ->assertSee('6 kr per dag')
        ->assertSee('455,90 kr fordelt 9. mar – 23. mai')
        ->assertSee('12 kr i vinduet')
        ->assertSee('2 dager i vinduet')
        ->assertDontSee('Fremtidsbutikken')
        ->assertSee('Utjevnede kjøp teller 36 kr den dagen og er trukket fra.');

    Livewire::test('pages::inbox')
        ->assertSee('1 388');
});

test('the food budget page says nothing about spreading when no purchase is spread', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Oslo'));

    $user = User::factory()->create();
    spreadPurchase($user, '200.00', '2026-03-09');

    $this->actingAs($user);

    Livewire::test('pages::mat.index')
        ->assertSee('1 200')
        ->assertDontSee('Utjevnede kjøp')
        ->assertDontSee('utjevnede kjøp');
});
