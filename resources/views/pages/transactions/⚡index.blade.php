<?php

use App\Enums\Category;
use App\Enums\PaymentMethod;
use App\Models\Transaction;
use App\Support\AccountNumbers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Transaksjoner')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $month = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $payment_method = '';

    #[Url]
    public string $search = '';

    public ?int $spreadId = null;

    public string $spreadDaily = '';

    public string $spreadStart = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Transaction::class);

        if ($this->month === '') {
            $this->month = now()->format('Y-m');
        }
    }

    public function updatedMonth(): void
    {
        $this->resetPage();
    }

    public function updatedCategory(): void
    {
        $this->resetPage();
    }

    public function updatedPaymentMethod(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Transaction>
     */
    #[Computed]
    public function transactions(): LengthAwarePaginator
    {
        $query = Auth::user()->transactions()->with('parent')->excludingSplitParents()->orderByDesc('booked_on')->orderByDesc('id');

        if ($this->month !== '' && preg_match('/^\d{4}-\d{2}$/', $this->month) === 1) {
            $start = $this->month.'-01';
            $end = \Illuminate\Support\Carbon::parse($start)->endOfMonth()->toDateString();
            $query->whereDate('booked_on', '>=', $start)->whereDate('booked_on', '<=', $end);
        }

        if ($this->category !== '') {
            $query->where('category', $this->category);
        }

        if ($this->payment_method !== '') {
            $query->where('payment_method', $this->payment_method);
        }

        if (trim($this->search) !== '') {
            $term = '%'.trim($this->search).'%';
            $query->where(function ($inner) use ($term): void {
                $inner->where('payee', 'like', $term)->orWhere('note', 'like', $term);
            });
        }

        return $query->paginate(20);
    }

    #[Computed]
    public function accountNumbers(): AccountNumbers
    {
        return new AccountNumbers(Auth::user());
    }

    public function toggleExcluded(int $id): void
    {
        $transaction = Auth::user()->transactions()->findOrFail($id);
        $this->authorize('update', $transaction);
        $transaction->update(['exclude_from_budget' => ! $transaction->exclude_from_budget]);
    }

    public function toggleReview(int $id): void
    {
        $transaction = Auth::user()->transactions()->findOrFail($id);
        $this->authorize('update', $transaction);
        $transaction->update(['needs_review' => ! $transaction->needs_review]);
    }

    public function editSpread(int $id): void
    {
        $transaction = Auth::user()->transactions()->findOrFail($id);
        $this->authorize('update', $transaction);

        $this->spreadId = $transaction->id;
        $this->spreadDaily = (string) $transaction->budget_spread_daily;
        $this->spreadStart = ($transaction->budget_spread_start ?? $transaction->booked_on)->toDateString();
        $this->resetValidation(['spreadDaily', 'spreadStart']);
    }

    public function saveSpread(): void
    {
        $transaction = Auth::user()->transactions()->findOrFail($this->spreadId);
        $this->authorize('update', $transaction);

        $validated = $this->validate([
            'spreadDaily' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'spreadStart' => ['required', 'date_format:Y-m-d'],
        ]);

        $transaction->update([
            'budget_spread_daily' => number_format((float) $validated['spreadDaily'], 2, '.', ''),
            'budget_spread_start' => $validated['spreadStart'],
        ]);

        $this->cancelSpread();
    }

    public function removeSpread(int $id): void
    {
        $transaction = Auth::user()->transactions()->findOrFail($id);
        $this->authorize('update', $transaction);
        $transaction->update(['budget_spread_daily' => null, 'budget_spread_start' => null]);

        $this->cancelSpread();
    }

    public function cancelSpread(): void
    {
        $this->spreadId = null;
        $this->reset('spreadDaily', 'spreadStart');
        $this->resetValidation(['spreadDaily', 'spreadStart']);
    }
}; ?>

<div class="mx-auto flex w-full max-w-2xl flex-col gap-6 py-4">
    <flux:heading size="xl">{{ __('Transaksjoner') }}</flux:heading>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <flux:input wire:model.live="month" type="month" :label="__('Måned')" />
        <flux:input wire:model.live.debounce.300ms="search" type="search" :label="__('Søk')" :placeholder="__('Brukersted eller notat')" />
        <flux:select wire:model.live="category" :label="__('Kategori')">
            <option value="">{{ __('Alle') }}</option>
            @foreach (\App\Enums\Category::cases() as $category)
                <option value="{{ $category->value }}">{{ $category->value }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="payment_method" :label="__('Betalingsmåte')">
            <option value="">{{ __('Alle') }}</option>
            @foreach (\App\Enums\PaymentMethod::cases() as $method)
                <option value="{{ $method->value }}">{{ $this->accountNumbers->label($method) }}</option>
            @endforeach
        </flux:select>
    </div>

    <div class="space-y-3">
        @forelse ($this->transactions as $transaction)
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="flex items-baseline justify-between gap-3">
                    <flux:heading size="sm">{{ $transaction->payee }}</flux:heading>
                    <p class="text-base font-semibold tabular-nums">{{ number_format((float) $transaction->amount, 2, ',', ' ') }}</p>
                </div>
                <flux:text class="mt-1 text-sm">
                    {{ $transaction->booked_on->format('d.m.Y') }}
                    · {{ $transaction->category?->value ?? __('Ukategorisert') }}
                    @if ($transaction->subcategory)
                        · {{ $transaction->subcategory->value }}
                    @endif
                    @if ($transaction->payment_method)
                        · {{ $this->accountNumbers->transactionLabel($transaction) }}
                    @endif
                </flux:text>
                @if ($transaction->note)
                    <flux:text class="mt-1 text-sm">{{ $transaction->note }}</flux:text>
                @endif
                @php($spread = $transaction->budgetSpread())
                @if ($spread)
                    <flux:text class="mt-1 text-xs" data-test="transaction-spread">
                        {{ __('Utjevnet i matbudsjettet: :daily kr per dag fra :from til og med :to (:days).', [
                            'daily' => number_format($spread->dailyCents / 100, 2, ',', ' '),
                            'from' => \Carbon\CarbonImmutable::parse($spread->startsOn)->format('d.m.Y'),
                            'to' => \Carbon\CarbonImmutable::parse($spread->endsOn())->format('d.m.Y'),
                            'days' => trans_choice(':count dag|:count dager', $spread->days()),
                        ]) }}
                    </flux:text>
                @endif
                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($transaction->needs_review)
                        <span class="text-xs font-medium text-amber-700 dark:text-amber-300">{{ __('Må vurderes') }}</span>
                    @endif
                    @if ($transaction->exclude_from_budget)
                        <span class="text-xs font-medium">{{ __('Utenfor matbudsjettet') }}</span>
                    @endif
                    <flux:button size="sm" variant="subtle" wire:click="toggleExcluded({{ $transaction->id }})">
                        {{ $transaction->exclude_from_budget ? __('Ta med i matbudsjettet') : __('Utenfor matbudsjettet') }}
                    </flux:button>
                    <flux:button size="sm" variant="subtle" wire:click="toggleReview({{ $transaction->id }})">
                        {{ $transaction->needs_review ? __('Vurdert') : __('Må vurderes') }}
                    </flux:button>
                    @if ($spreadId !== $transaction->id)
                        <flux:button size="sm" variant="subtle" wire:click="editSpread({{ $transaction->id }})">
                            {{ $spread ? __('Endre utjevning') : __('Utjevn i matbudsjettet') }}
                        </flux:button>
                    @endif
                </div>
                @if ($spreadId === $transaction->id)
                    <form wire:submit="saveSpread" class="mt-3 space-y-3 border-t border-zinc-200 pt-3 dark:border-zinc-700" wire:key="spread-form-{{ $transaction->id }}">
                        <flux:text class="text-xs">
                            {{ __('Kjøpet står på kjøpsdatoen med hele beløpet. I matbudsjettet teller det med dette beløpet hver dag fra startdatoen, og resten den siste dagen.') }}
                        </flux:text>
                        <div class="grid grid-cols-2 gap-3">
                            <flux:input wire:model="spreadDaily" type="number" step="0.01" min="0.01" size="sm" :label="__('Beløp per dag (kr)')" required />
                            <flux:input wire:model="spreadStart" type="date" size="sm" :label="__('Fra og med')" required />
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <flux:button type="submit" size="sm" variant="primary">{{ __('Lagre utjevning') }}</flux:button>
                            @if ($spread)
                                <flux:button type="button" size="sm" variant="subtle" wire:click="removeSpread({{ $transaction->id }})">{{ __('Fjern utjevning') }}</flux:button>
                            @endif
                            <flux:button type="button" size="sm" variant="subtle" wire:click="cancelSpread">{{ __('Avbryt') }}</flux:button>
                        </div>
                    </form>
                @endif
            </div>
        @empty
            <flux:text>{{ __('Ingen transaksjoner matcher filtrene.') }}</flux:text>
        @endforelse
    </div>

    <div>{{ $this->transactions->links() }}</div>
</div>
