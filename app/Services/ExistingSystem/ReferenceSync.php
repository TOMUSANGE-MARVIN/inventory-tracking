<?php

declare(strict_types=1);

namespace App\Services\ExistingSystem;

use App\Models\Category;
use App\Models\ExternalRole;
use App\Models\ExternalStockLevel;
use App\Models\GoodsReceipt;
use App\Models\IntegrationSyncState;
use App\Models\OutboundTransaction;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductPack;
use App\Models\ProductWarehouse;
use App\Models\PurchaseOrder;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\TransferRequest;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Copies the existing system's reference data into the module's tables. Each
 * record is matched by the existing system's own id (external_id), so running
 * it again only updates what changed. A record that refers to something not
 * copied yet is skipped and reported, and the rest still go through.
 *
 * All knowledge of their field names lives in this class: when their API
 * specification is final, this is the place to adjust.
 */
class ReferenceSync
{
    /** In dependency order: branches and products before what refers to them. */
    public const RESOURCES = [
        'branches', 'roles', 'users', 'products', 'services', 'suppliers',
        'purchase-orders', 'requisitions', 'transfers', 'stock-levels',
    ];

    /** @var array<string, string> their product id → our product id */
    private array $products = [];

    public function __construct(private readonly ExistingSystemClient $client) {}

    /**
     * @param array<string>|null $only   resources to sync (default: all)
     * @param bool               $recent only documents from the last recent_days (config existing_system.sync)
     *
     * @return array<string, IntegrationSyncState>
     */
    public function run(?array $only = null, bool $recent = false): array
    {
        $results = [];
        foreach (self::RESOURCES as $resource) {
            if ($only === null || in_array($resource, $only, true)) {
                $results[$resource] = $this->sync($resource, $recent);
            }
        }

        return $results;
    }

    /**
     * Copy one kind of record. With $recent, documents are read only from the
     * last recent_days (their date filter): older ones keep their last copy
     * until the nightly full read, since nothing is removed for not being listed.
     */
    public function sync(string $resource, bool $recent = false): IntegrationSyncState
    {
        $state = IntegrationSyncState::query()->firstOrNew(['resource' => $resource]);
        $state->fill(['status' => 'running', 'last_started_at' => now(), 'error' => null])->save();

        $saved = 0;
        $skipped = [];
        $orders = [];

        $query = ['limit' => (int) config('existing_system.page_size', 200)];
        $dateFilter = config("existing_system.sync.date_filters.{$resource}");
        if ($recent && $dateFilter) {
            $query[$dateFilter] = today()->subDays((int) config('existing_system.sync.recent_days', 60))->toDateString();
        }

        // Receipts their system had accepted before we read its orders: their received figures include these.
        $acceptedReceipts = $resource === 'purchase-orders'
            ? OutboundTransaction::query()->where('type', Postings::GOODS_RECEIPT)->where('status', OutboundTransaction::ACCEPTED)->pluck('natural_key')->all()
            : [];

        try {
            $this->products = Product::withTrashed()->whereNotNull('external_id')->pluck('id', 'external_id')
                ->mapWithKeys(fn ($id, $ext) => [(string) $ext => $id])->all();

            $cursor = null;
            do {
                $page = $this->client->list($resource, $query, $cursor);

                foreach ($page->data as $record) {
                    try {
                        DB::transaction(fn () => $this->save($resource, $record));
                        $saved++;
                        if ($resource === 'purchase-orders') {
                            $orders[] = (string) $record['order_number'];
                        }
                    } catch (UnknownReference $e) {
                        $skipped[] = $this->label($resource, $record) . ': ' . $e->getMessage();
                    }
                }

                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        } catch (Throwable $e) {
            report($e);
            $state->fill(['status' => 'failed', 'records' => $saved, 'error' => Str::limit($e->getMessage(), 2000)])->save();

            return $state;
        }

        // Only for orders read just now: an order outside a recent read still shows its old received figures.
        if ($acceptedReceipts !== [] && $orders !== []) {
            GoodsReceipt::query()->whereIn('id', $acceptedReceipts)->whereNull('reflected_at')
                ->whereHas('order', fn ($q) => $q->whereIn('external_id', $orders))
                ->update(['reflected_at' => now()]);
        }
        if ($orders !== []) {
            PurchaseOrder::query()->whereIn('external_id', $orders)->has('receipts')->get()->each(fn (PurchaseOrder $o) => $this->settleOrderStatus($o));
        }

        $state->fill([
            'status' => $skipped === [] ? 'ok' : 'partial',
            'records' => $saved,
            'last_succeeded_at' => now(),
            'error' => $skipped === [] ? null : Str::limit(count($skipped) . ' skipped. ' . implode(' | ', array_slice($skipped, 0, 20)), 2000),
        ])->save();

        return $state;
    }

    private function save(string $resource, array $r): void
    {
        match ($resource) {
            'branches' => $this->branch($r),
            'roles' => $this->role($r),
            'users' => $this->user($r),
            'products' => $this->product($r),
            'services' => $this->service($r),
            'suppliers' => $this->supplier($r),
            'purchase-orders' => $this->purchaseOrder($r),
            'requisitions' => $this->transferRequest(TransferRequest::REQUISITION, $r),
            'transfers' => $this->transferRequest(TransferRequest::TRANSFER, $r),
            'stock-levels' => $this->stockLevel($r),
        };
    }

    // ---------------------------------------------------------------- Records

    private function branch(array $r): void
    {
        $isHeadOffice = ($r['location_type'] ?? null) === Locations::HEAD_OFFICE;
        $branch = Warehouse::query()->firstOrNew([
            'external_id' => $isHeadOffice ? Locations::HEAD_OFFICE_EXTERNAL_ID : (string) $r['branch_id'],
        ]);

        $branch->fill([
            'name' => $r['name'],
            'status' => $this->active($r),
            'is_head_office' => $isHeadOffice,
        ])->save();

        if ($isHeadOffice) {
            Warehouse::query()->whereKeyNot($branch->id)->update(['is_head_office' => false]);
        }
    }

    private function role(array $r): void
    {
        ExternalRole::query()->updateOrCreate(['external_id' => (string) $r['id']], [
            'name' => $r['name'],
            'status' => $this->active($r),
            'permissions' => $r['permissions'] ?? [],
        ]);
    }

    private function user(array $r): void
    {
        $id = (string) $r['id'];
        $warehouseId = Locations::warehouseId(($r['location_type'] ?? null) === Locations::HEAD_OFFICE ? null : $r['branch_id']);

        $user = User::query()->firstOrNew(['external_id' => $id]);
        if (! $user->exists) {
            // Their API never shares usernames, emails or passwords. Signing in is settled separately.
            $user->email = "user-{$id}@existing-system.invalid";
            $user->password = Hash::make(Str::random(40));
        }

        $user->fill([
            'name' => $r['display_name'],
            'status' => $this->active($r),
            'external_role' => isset($r['role_id']) ? (string) $r['role_id'] : null,
            // Assumed: which employee the user is, as booked services name the staff by employee id.
            'employee_id' => isset($r['employee_id']) ? (string) $r['employee_id'] : $user->employee_id,
        ])->save();

        $user->warehouses()->sync([$warehouseId]);

        $roleName = ExternalRole::query()->where('external_id', $user->external_role)->value('name');
        $mapped = config('existing_system.roles.' . $roleName);
        if ($mapped && Role::query()->where('name', $mapped)->exists()) {
            $user->syncRoles([$mapped]);
        }
    }

    private function product(array $r): void
    {
        $id = (string) $r['id'];
        $packs = collect($r['packs'] ?? []);
        $defaultPack = $packs->firstWhere('is_default', true) ?? $packs->first();
        $tracking = $r['tracking'] ?? [];

        $product = Product::withTrashed()->firstOrNew(['external_id' => $id]);
        if (! $product->exists) {
            $product->slug = Str::slug($r['name']) . '-es' . Str::slug($id);
            $product->cost = 0;
        }

        $product->fill([
            'name' => trim($r['name']),
            'category_id' => $this->category($r['category']['label'] ?? null)->id,
            'unit' => $r['base_uom']['code'] ?? null,
            'base_uom' => $r['base_uom']['code'] ?? null,
            'grams_per_unit' => $defaultPack['net_quantity'] ?? null,
            'price' => $r['sale_price'] ?? 0,
            'status' => $this->active($r),
            'tracking_mode' => strtolower((string) ($tracking['mode'] ?? 'individual')),
            'is_refillable' => (bool) ($tracking['refillable'] ?? false),
            'reorder_level' => $r['reorder_level'] ?? null,
            'expected_heads_per_pack' => $r['expected_heads_per_pack'] ?? null,
            'reference_price' => $r['reference_price'] ?? null,
        ])->save();

        $this->products[$id] = $product->id;

        foreach ($packs as $pack) {
            ProductPack::query()->updateOrCreate(['external_id' => (string) $pack['pack_id']], [
                'product_id' => $product->id,
                'package_type' => $pack['package_type'] ?? null,
                'net_quantity' => $pack['net_quantity'] ?? 0,
                'is_default' => (bool) ($pack['is_default'] ?? false),
                'is_active' => (bool) ($pack['is_active'] ?? true),
            ]);
        }
        // A pack size they no longer list is kept (labelled items may be of it) but no longer offered.
        ProductPack::query()->where('product_id', $product->id)
            ->whereNotIn('external_id', $packs->pluck('pack_id')->map(fn ($p) => (string) $p))->update(['is_active' => false]);

        // Their barcodes are the truth: a barcode moves to the product they say it belongs to.
        $barcodes = collect($tracking['manufacturer_barcodes'] ?? [])->map(fn ($b) => trim((string) $b))->filter()->unique();
        foreach ($barcodes as $barcode) {
            ProductBarcode::query()->updateOrCreate(['barcode' => $barcode], ['product_id' => $product->id]);
        }
        ProductBarcode::query()->where('product_id', $product->id)->whereNotIn('barcode', $barcodes)->delete();
    }

    private function service(array $r): void
    {
        $usage = collect($r['product_usage'] ?? []);

        $products = $usage->mapWithKeys(fn ($u) => [$this->productId($u['product_id']) => [
            'grams' => is_numeric($u['quantity_per_service'] ?? null) ? $u['quantity_per_service'] : 0,
            'invalid_config' => (bool) ($u['invalid_config'] ?? false) || ! is_numeric($u['quantity_per_service'] ?? null),
        ]])->all();

        $service = Service::query()->updateOrCreate(['external_id' => (string) $r['id']], [
            'name' => $r['name'],
            'status' => $this->active($r),
        ]);
        $service->products()->sync($products);
    }

    private function supplier(array $r): void
    {
        $supplier = Supplier::withTrashed()->firstOrNew(['external_id' => (string) $r['id']]);
        $supplier->fill([
            'name' => $r['name'],
            'status' => $this->active($r),
            'is_emergency_supplier' => (bool) ($r['is_emergency_supplier'] ?? false),
            'payable_gl_code' => $r['payable_gl_code'] ?? null,
            'tax_number' => $r['tin'] ?? $supplier->tax_number,
        ])->save();
    }

    private function purchaseOrder(array $r): void
    {
        $lines = array_map(fn ($l) => [
            'external_id' => (string) $l['line_id'],
            'product_id' => $this->productId($l['product_id']),
            'pack_external_id' => isset($l['pack_id']) ? (string) $l['pack_id'] : null,
            'ordered_packs' => $l['ordered_packs'] ?? null,
            'quantity' => $l['ordered_base_quantity'] ?? 0,
            'unit_cost_per_pack' => $l['unit_cost_per_pack'] ?? null,
            'received_packs' => $l['received_packs'] ?? 0,
        ], $r['lines'] ?? []);

        $order = PurchaseOrder::query()->updateOrCreate(['external_id' => (string) $r['order_number']], [
            'reference' => (string) $r['order_number'],
            'supplier_external_id' => isset($r['supplier_id']) ? (string) $r['supplier_id'] : null,
            'supplier_name' => isset($r['supplier_id']) ? Supplier::query()->where('external_id', (string) $r['supplier_id'])->value('name') : null,
            'warehouse_id' => Locations::warehouseId(Locations::HEAD_OFFICE), // purchase orders are received at Head Office
            'status' => $r['status'] ?? null,
            'ordered_at' => $r['order_date'] ?? null,
            'total_cost' => $r['total_cost'] ?? null,
        ]);

        // Update lines in place: goods receipts point at them.
        foreach ($lines as $line) {
            $order->lines()->updateOrCreate(['external_id' => $line['external_id']], $line);
        }
        $order->lines()->whereNotIn('external_id', array_column($lines, 'external_id'))->delete();
    }

    /**
     * Their orders are only ORDERED or RECEIVED (Statuses workbook): RECEIVED
     * once any delivery is captured. An order Head Office has started receiving
     * in the module stays open here while packs are outstanding, so the rest
     * of the delivery can still be received.
     */
    private function settleOrderStatus(PurchaseOrder $order): void
    {
        if (! in_array($order->status, [null, PurchaseOrder::ORDERED, PurchaseOrder::RECEIVED], true)) {
            return;
        }

        $outstanding = $order->lines()->get()->sum(fn ($l) => $l->outstandingPacks());
        $status = $outstanding > 0.0005 ? PurchaseOrder::PARTIALLY_RECEIVED : PurchaseOrder::RECEIVED;
        if ($order->status !== $status) {
            $order->update(['status' => $status]);
        }
    }

    private function transferRequest(string $kind, array $r): void
    {
        $isTransfer = $kind === TransferRequest::TRANSFER;

        $lines = array_map(fn ($l) => [
            'external_id' => isset($l['line_id']) ? (string) $l['line_id'] : null,
            'product_id' => $this->productId($l['product_id']),
            'pack_external_id' => isset($l['pack_id']) ? (string) $l['pack_id'] : null,
            'packs' => $l['quantity_packs'] ?? null,
            'quantity' => $l['quantity_base'] ?? 0,
        ], $r['lines'] ?? []);

        $document = TransferRequest::query()->updateOrCreate([
            'kind' => $kind,
            'external_id' => (string) ($isTransfer ? $r['transfer_number'] : $r['requisition_number']),
        ], [
            'reference' => (string) ($isTransfer ? $r['transfer_number'] : $r['requisition_number']),
            // A requisition names only the requesting branch; where it is sent from is decided at dispatch.
            'from_warehouse_id' => $isTransfer ? Locations::warehouseId($r['from_location'] ?? null) : null,
            'to_warehouse_id' => Locations::warehouseId($isTransfer ? $r['to_branch_id'] : $r['branch_id']),
            'status' => $r['status'] ?? null,
            'requested_at' => $r['date'] ?? null,
        ]);

        $document->lines()->delete();
        $document->lines()->createMany($lines);
    }

    private function stockLevel(array $r): void
    {
        $warehouseId = Locations::warehouseId($r['location'] ?? null);
        $productId = $this->productId($r['product_id']);

        ExternalStockLevel::query()->updateOrCreate([
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
        ], [
            'quantity' => $r['quantity_base_units'] ?? 0,
            'unit_cost' => $r['unit_cost'] ?? null,
            'in_transit_quantity' => $r['in_transit_quantity'] ?? null,
            'minimum_level' => $r['minimum_level'] ?? null,
            'version' => $r['version'] ?? null,
            'reported_at' => now(),
            // The module's level at the same moment, to follow the level until the next read (see StockAlerts).
            'module_base_at_report' => (float) ProductWarehouse::query()->where('warehouse_id', $warehouseId)->where('product_id', $productId)->value('quantity_base'),
        ]);
    }

    // ---------------------------------------------------------------- Helpers

    private function productId(mixed $externalId): string
    {
        return $this->products[(string) $externalId] ?? throw new UnknownReference("product {$externalId}");
    }

    private function active(array $r): bool
    {
        return strtoupper((string) ($r['status'] ?? 'ACTIVE')) === 'ACTIVE';
    }

    private function category(?string $label): Category
    {
        $name = trim((string) $label) ?: 'Uncategorised';

        return Category::query()->firstOrCreate(
            ['name' => $name],
            ['code' => Str::upper(Str::limit(Str::slug($name), 40, '')) . '-' . Str::upper(Str::random(4))],
        );
    }

    private function label(string $resource, array $r): string
    {
        $id = $r['id'] ?? $r['order_number'] ?? $r['requisition_number'] ?? $r['transfer_number'] ?? $r['branch_id']
            ?? (isset($r['product_id']) ? ($r['location'] ?? 'HO') . '/' . $r['product_id'] : '?');

        return Str::singular(str_replace('-', ' ', $resource)) . ' ' . $id;
    }
}
