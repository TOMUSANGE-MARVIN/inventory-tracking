<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\LowStockAlert;
use App\Mail\LowStockSummary;
use App\Models\ExternalStockLevel;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockAlert;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Low stock at each location. The minimum is the existing system's level for
 * that location (branch-specific when they have one, else their re-order
 * level); where they report no level, the product's re-order level.
 *
 * The level is their official level, followed between reads with what the
 * module itself moved since (official + module now − module when read), so
 * a branch hears as soon as a scan takes it to its minimum. Where they report
 * no level, the module's own level.
 *
 * An alert is raised, and its location emailed, once when the level reaches
 * the minimum; it clears when the level is back above. A daily summary lists
 * everything still low.
 */
class StockAlerts
{
    /** @var array<string, array{0: int, 1: string}> locations and products to check once the change is saved */
    private static array $pending = [];

    /** After a stock change: check that product at that location once the change is saved. */
    public static function touch(string $productId, int $warehouseId): void
    {
        self::$pending["{$warehouseId}|{$productId}"] = [$warehouseId, $productId];

        // The first callback to run checks everything pending; later ones find nothing left.
        // (A rolled-back change leaves its entry for the next check, which is harmless.)
        DB::afterCommit(function (): void {
            if (self::$pending === []) {
                return;
            }
            $pending = self::$pending;
            self::$pending = [];

            try {
                app(self::class)->check(array_values(array_unique(array_column($pending, 0))), array_values(array_unique(array_column($pending, 1))));
            } catch (Throwable $e) {
                report($e); // never undo or block the stock change itself
            }
        });
    }

    /**
     * Raise and clear alerts, then email each location its new ones.
     *
     * @return array{raised: int, cleared: int}
     */
    public function check(?array $warehouseIds = null, ?array $productIds = null): array
    {
        $levels = $this->levels($warehouseIds, $productIds)->keyBy(fn ($r) => "{$r['warehouse_id']}|{$r['product_id']}");
        $open = StockAlert::query()->open()
            ->when($warehouseIds !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->get()->keyBy(fn ($a) => "{$a->warehouse_id}|{$a->product_id}");

        $raised = collect();
        $cleared = 0;

        DB::transaction(function () use ($levels, $open, &$raised, &$cleared): void {
            foreach ($levels as $key => $r) {
                $alert = $open->get($key);
                $low = $r['minimum'] !== null && $r['level'] <= $r['minimum'];

                if ($low && ! $alert) {
                    $raised->push(StockAlert::query()->create([
                        'warehouse_id' => $r['warehouse_id'],
                        'product_id' => $r['product_id'],
                        'minimum_base' => $r['minimum'],
                        'level_base' => $r['level'],
                        'minimum_source' => $r['source'],
                        'raised_at' => now(),
                    ]));
                } elseif ($low && $alert) {
                    $alert->update(['minimum_base' => $r['minimum'], 'level_base' => min((float) $alert->level_base, $r['level'])]);
                } elseif (! $low && $alert) {
                    $alert->update(['cleared_at' => now(), 'cleared_level_base' => $r['level']]);
                    $cleared++;
                }
            }

            // Open alerts for products no longer stocked or no longer given a minimum.
            foreach ($open->diffKeys($levels->filter(fn ($r) => $r['minimum'] !== null)) as $alert) {
                $alert->update(['cleared_at' => now(), 'cleared_level_base' => $levels->get("{$alert->warehouse_id}|{$alert->product_id}")['level'] ?? null]);
                $cleared++;
            }
        });

        foreach ($raised->groupBy('warehouse_id') as $warehouseId => $alerts) {
            $this->email((int) $warehouseId, $alerts);
        }

        return ['raised' => $raised->count(), 'cleared' => $cleared];
    }

    /**
     * Every product with a level or a minimum at each location.
     *
     * @return Collection<int, array{warehouse_id: int, product_id: string, level: float, minimum: ?float, source: string}>
     */
    public function levels(?array $warehouseIds = null, ?array $productIds = null): Collection
    {
        $limit = fn ($q) => $q
            ->when($warehouseIds !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds));

        $official = $limit(ExternalStockLevel::query())->get(['warehouse_id', 'product_id', 'quantity', 'minimum_level', 'module_base_at_report'])
            ->keyBy(fn ($r) => "{$r->warehouse_id}|{$r->product_id}");
        $module = $limit(ProductWarehouse::query())->get(['warehouse_id', 'product_id', 'quantity_base'])
            ->keyBy(fn ($r) => "{$r->warehouse_id}|{$r->product_id}");
        $products = Product::query()
            ->whereIn('id', $official->pluck('product_id')->merge($module->pluck('product_id'))->unique()->values())
            ->pluck('reorder_level', 'id');

        return $official->keys()->merge($module->keys())->unique()->map(function (string $key) use ($official, $module, $products) {
            [$warehouseId, $productId] = explode('|', $key, 2);
            if (! $products->has($productId)) {
                return null; // deleted product
            }

            $here = $module->get($key);
            $moduleNow = (float) ($here->quantity_base ?? 0);

            if ($theirs = $official->get($key)) {
                $minimum = $theirs->minimum_level !== null ? (float) $theirs->minimum_level : null;
                $level = (float) $theirs->quantity + ($moduleNow - (float) ($theirs->module_base_at_report ?? $moduleNow));
                $source = StockAlert::FROM_EXISTING_SYSTEM;
            } else {
                $minimum = $products[$productId] !== null ? (float) $products[$productId] : null;
                $level = $moduleNow;
                $source = StockAlert::FROM_PRODUCT;
            }

            return [
                'warehouse_id' => (int) $warehouseId,
                'product_id' => $productId,
                'level' => round($level, 3),
                'minimum' => $minimum !== null && $minimum > 0 ? $minimum : null,
                'source' => $source,
            ];
        })->filter()->values();
    }

    /** One email per address listing everything still low at the locations it covers. */
    public function sendSummary(): int
    {
        $open = StockAlert::query()->open()->with('product:id,name,base_uom', 'warehouse:id,name')->orderBy('warehouse_id')->orderBy('raised_at')->get();
        if ($open->isEmpty()) {
            return 0;
        }

        $sent = 0;
        foreach ($this->summaryRecipients($open->pluck('warehouse_id')->unique()->all()) as $email => $warehouseIds) {
            $alerts = $warehouseIds === null ? $open : $open->whereIn('warehouse_id', $warehouseIds)->values();
            if ($alerts->isNotEmpty()) {
                Mail::to($email)->queue(new LowStockSummary($alerts));
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Who hears about a location: its own email address, the addresses set in
     * config/tracking.php, active super admins and that branch's active admins.
     * Synced users have no real address until one is entered on the Team screen.
     *
     * @return array<string>
     */
    public function recipients(int $warehouseId): array
    {
        $users = User::query()->where('status', 1)
            ->where(fn ($q) => $q->role('admin')->orWhere(fn ($q) => $q->role('branch-admin')
                ->whereHas('warehouses', fn ($w) => $w->where('warehouses.id', $warehouseId))))
            ->pluck('email');

        return $this->clean(collect(config('tracking.low_stock.recipients', []))
            ->push(Warehouse::query()->whereKey($warehouseId)->value('email'))
            ->merge($users));
    }

    /** @return array<string, array<int>|null> email => the locations it covers (null: all) */
    private function summaryRecipients(array $warehouseIds): array
    {
        $out = [];
        foreach ($this->clean(collect(config('tracking.low_stock.recipients', []))->merge(User::role('admin')->where('status', 1)->pluck('email'))) as $email) {
            $out[$email] = null;
        }
        foreach ($warehouseIds as $warehouseId) {
            foreach ($this->recipients((int) $warehouseId) as $email) {
                if (! array_key_exists($email, $out) || $out[$email] !== null) {
                    $out[$email] = [...($out[$email] ?? []), (int) $warehouseId];
                }
            }
        }

        return $out;
    }

    private function email(int $warehouseId, Collection $alerts): void
    {
        $to = $this->recipients($warehouseId);
        if ($to === []) {
            return;
        }

        $alerts->each->load('product:id,name,base_uom', 'warehouse:id,name');
        Mail::to($to)->queue(new LowStockAlert(Warehouse::query()->findOrFail($warehouseId), $alerts));
        StockAlert::query()->whereKey($alerts->pluck('id'))->update(['emailed_at' => now()]);
    }

    /** @return array<string> */
    private function clean(Collection $emails): array
    {
        return $emails->filter()->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) && ! str_ends_with($e, '.invalid'))
            ->unique()->values()->all();
    }
}
