<?php

declare(strict_types=1);

namespace App\Livewire\Analytics;

use App\Enums\SaleStatus;
use App\Models\Product;
use App\Models\SaleDetails;
use App\Services\ProductHistory;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * One product over a period: its units, everything that happened to each,
 * and its sales.
 */
#[Layout('layouts.app', ['plain' => true])]
#[Title('Product analytics')]
class ProductAnalytics extends Component
{
    use WithPagination;

    #[Url(as: 'product')]
    public string $productId = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public string $search = '';

    public function mount(): void
    {
        $this->from = $this->validDate($this->from) ?? today()->subDays(29)->toDateString();
        $this->to = $this->validDate($this->to) ?? today()->toDateString();

        if ($this->productId !== '' && ! Product::query()->whereKey($this->productId)->exists()) {
            $this->productId = '';
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['productId', 'from', 'to'], true)) {
            $this->resetPage('units');
        }
    }

    public function pick(string $productId): void
    {
        $this->productId = $productId;
        $this->search = '';
        $this->resetPage('units');
    }

    /** Quick ranges: this week, this month, last month, last 30 days, this year. */
    public function range(string $preset): void
    {
        [$from, $to] = match ($preset) {
            'week' => [today()->startOfWeek(), today()],
            'last_month' => [today()->subMonthNoOverflow()->startOfMonth(), today()->subMonthNoOverflow()->endOfMonth()],
            'month' => [today()->startOfMonth(), today()],
            'year' => [today()->startOfYear(), today()],
            default => [today()->subDays(29), today()],
        };

        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
        $this->resetPage('units');
    }

    private function validDate(string $value): ?string
    {
        try {
            return $value !== '' ? Carbon::parse($value)->toDateString() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(): array
    {
        $from = Carbon::parse($this->validDate($this->from) ?? today()->subDays(29));
        $to = Carbon::parse($this->validDate($this->to) ?? today());

        return [$from->min($to), $to->max($from)];
    }

    #[Computed]
    public function product(): ?Product
    {
        return $this->productId !== '' ? Product::query()->with('category:id,name')->find($this->productId) : null;
    }

    #[Computed]
    public function matches()
    {
        return Product::query()
            ->select('id', 'name', 'code')
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$this->search}%")
                ->orWhere('code', 'like', "%{$this->search}%")))
            ->orderBy('name')
            ->limit(30)
            ->get();
    }

    private function sales(Carbon $from, Carbon $to): array
    {
        $row = SaleDetails::query()
            ->where('product_id', $this->productId)
            ->whereHas('sale', fn ($q) => $q->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                ->where('status', '!=', SaleStatus::CANCELED->value))
            ->selectRaw('COALESCE(SUM(quantity), 0) as qty, COALESCE(SUM(CASE WHEN sub_total > 0 THEN sub_total ELSE price * quantity END), 0) as revenue')
            ->first();

        return ['qty' => (int) $row->qty, 'revenue' => (float) $row->revenue];
    }

    public function render()
    {
        [$from, $to] = $this->period();
        $product = $this->product;
        $history = $product ? new ProductHistory((string) $product->id, $from, $to) : null;
        $units = $history?->units();

        return view('livewire.analytics.product-analytics', [
            'units' => $units,
            'details' => $units ? $history->details($units->items()) : collect(),
            'product' => $product,
            'periodFrom' => $from,
            'periodTo' => $to,
            'summary' => $history?->summary(),
            'sales' => $product ? $this->sales($from, $to) : null,
        ]);
    }
}
