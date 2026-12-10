<div>
    <x-page-container title="{{ __('Receive purchase order') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Receive purchase order')]]">
        @php
            $th = 'px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
            $td = 'px-3 py-2 text-sm text-gray-800 dark:text-gray-200';
            $packs = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ','), '0'), '.');
        @endphp

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="space-y-4">
                <x-tracking.scanner id="po-reader" />
                <x-tracking.flash :flash="$flash" />
                <div class="panel p-4 text-xs text-gray-600 dark:text-gray-300">
                    <ol class="space-y-1 list-decimal list-inside">
                        <li>{{ __('Pick the purchase order (or scan its number).') }}</li>
                        <li>{{ __('Scan each pack as it is unloaded, or type how many came.') }}</li>
                        <li>{{ __('Reject damaged or wrong packs with a reason – they are not added to stock.') }}</li>
                        <li>{{ __('Save, then stick a barcode on every labelled unit.') }}</li>
                    </ol>
                </div>
            </div>

            <div class="lg:col-span-2 space-y-4">
                @if (! $order)
                    <div class="panel p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-gray-900 dark:text-white">{{ __('Open purchase orders') }}</h3>
                            <input type="search" wire:model.live.debounce.250ms="search" placeholder="{{ __('Order number or supplier') }}" class="form-field py-1.5 w-full sm:w-64">
                        </div>
                        <ul class="divide-y divide-gray-100 dark:divide-gray-800 rounded-xl border border-gray-200 dark:border-gray-800">
                            @forelse ($orders as $o)
                                <li wire:key="po-{{ $o->id }}">
                                    <button type="button" wire:click="open({{ $o->id }})" class="w-full text-left px-3 py-2.5 flex flex-wrap items-center gap-x-4 gap-y-1 hover:bg-gray-50 dark:hover:bg-gray-800/50">
                                        <span class="font-mono font-semibold text-gray-900 dark:text-white">{{ $o->reference }}</span>
                                        <span class="flex-1 min-w-0 text-sm text-gray-700 dark:text-gray-300 truncate">{{ $o->supplier_name ?? '—' }}</span>
                                        <span class="text-xs text-gray-500">{{ $o->ordered_at?->format('j M Y') }} · {{ trans_choice(':n line|:n lines', $o->lines_count, ['n' => $o->lines_count]) }}</span>
                                        <span @class(['px-2 py-0.5 rounded-full text-xs font-medium', 'bg-amber-100 text-amber-800' => $o->status === \App\Models\PurchaseOrder::PARTIALLY_RECEIVED, 'bg-blue-100 text-blue-800' => $o->status !== \App\Models\PurchaseOrder::PARTIALLY_RECEIVED])>
                                            {{ $o->status === \App\Models\PurchaseOrder::PARTIALLY_RECEIVED ? __('Partly received') : __('Ordered') }}
                                        </span>
                                    </button>
                                </li>
                            @empty
                                <li class="px-3 py-8 text-center text-sm text-gray-500">{{ __('No open purchase orders. They come from the existing system on its next sync.') }}</li>
                            @endforelse
                        </ul>
                    </div>
                @else
                    <div class="panel p-4 space-y-4">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <h3 class="font-mono text-lg font-semibold text-gray-900 dark:text-white">{{ $order->reference }}</h3>
                                <p class="text-sm text-gray-600 dark:text-gray-300">{{ $order->supplier_name ?? '—' }} · {{ $order->ordered_at?->format('j M Y') }}</p>
                            </div>
                            <button type="button" wire:click="close" class="btn-secondary py-1.5 text-sm"><i class="fas fa-arrow-left"></i>{{ __('Other orders') }}</button>
                        </div>

                        <div class="overflow-x-auto -mx-4">
                            <table class="min-w-full">
                                <thead class="border-y border-gray-100 dark:border-gray-800"><tr>
                                    <th class="{{ $th }}">{{ __('Product') }}</th>
                                    <th class="{{ $th }} text-right">{{ __('Ordered') }}</th>
                                    <th class="{{ $th }} text-right">{{ __('Received') }}</th>
                                    <th class="{{ $th }} text-right">{{ __('Still to come') }}</th>
                                    <th class="{{ $th }}">{{ __('Delivered now') }}</th>
                                    <th class="{{ $th }}">{{ __('Rejected') }}</th>
                                </tr></thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($order->lines as $line)
                                        @php
                                            $p = $line->product;
                                            $pack = $line->pack ?? $p?->defaultPack();
                                            $outstanding = $line->outstandingPacks();
                                            $entry = $lines[$line->id] ?? ['delivered' => 0, 'rejected' => 0];
                                            $accepted = max(0, (int) $entry['delivered'] - (int) $entry['rejected']);
                                            $over = $accepted > $outstanding + 0.0005;
                                        @endphp
                                        <tr wire:key="pol-{{ $line->id }}" @class(['bg-amber-50/60 dark:bg-amber-900/10' => $over])>
                                            <td class="{{ $td }}">
                                                <div class="font-medium text-gray-900 dark:text-white">{{ $p?->name }}
                                                    <span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-semibold {{ $p?->isCounted() ? 'bg-amber-100 text-amber-800' : 'bg-primary-100 text-primary-800' }}">{{ $p?->isCounted() ? __('Counted') : __('Labelled') }}</span>
                                                </div>
                                                <div class="text-xs text-gray-500">{{ $pack?->label() ?? \App\Support\Quantity::format($p?->netQuantity(), $p?->baseUnit()) }}</div>
                                            </td>
                                            <td class="{{ $td }} text-right tabular-nums">{{ $packs($line->ordered_packs) }}</td>
                                            <td class="{{ $td }} text-right tabular-nums">{{ $packs($line->receivedPacks()) }}</td>
                                            <td class="{{ $td }} text-right tabular-nums font-semibold">{{ $packs($outstanding) }}</td>
                                            <td class="{{ $td }}">
                                                <input type="number" min="0" inputmode="numeric" wire:model.live.debounce.400ms="lines.{{ $line->id }}.delivered" aria-label="{{ __('Delivered') }}" class="form-field w-20 py-1 text-center">
                                                @if ($accepted && $p)
                                                    <div class="mt-0.5 text-[11px] text-gray-500 whitespace-nowrap">= {{ \App\Support\Quantity::format($accepted * $p->netQuantity($pack), $p->baseUnit()) }}</div>
                                                @endif
                                            </td>
                                            <td class="{{ $td }}">
                                                <input type="number" min="0" inputmode="numeric" wire:model.live.debounce.400ms="lines.{{ $line->id }}.rejected" aria-label="{{ __('Rejected') }}" class="form-field w-20 py-1 text-center">
                                                @if ((int) $entry['rejected'] > 0)
                                                    <input type="text" wire:model="lines.{{ $line->id }}.reason" placeholder="{{ __('Why? e.g. damaged') }}" class="mt-1 form-field w-40 py-1 text-xs">
                                                @endif
                                            </td>
                                        </tr>
                                        @if ($over)
                                            <tr wire:key="polo-{{ $line->id }}" class="bg-amber-50/60 dark:bg-amber-900/10">
                                                <td colspan="6" class="px-3 pb-2 text-xs text-amber-900 dark:text-amber-200">
                                                    <i class="fas fa-exclamation-triangle mr-1"></i>{{ __('More than is still on order (:n).', ['n' => $packs($outstanding)]) }}
                                                    @if ($isSuperAdmin)
                                                        <label class="ml-2 inline-flex items-center gap-1.5"><input type="checkbox" wire:model.live="lines.{{ $line->id }}.over_delivery_approved" class="rounded">{{ __('I approve this over-delivery') }}</label>
                                                    @else
                                                        {{ __('A super admin must approve it, or reject the extra packs.') }}
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <input type="text" wire:model="deliveryNote" placeholder="{{ __('Supplier delivery note / invoice no.') }}" class="form-field">
                            <input type="text" wire:model="note" placeholder="{{ __('Note (optional)') }}" class="form-field">
                        </div>

                        <button type="button" wire:click="save" wire:loading.attr="disabled" class="btn-primary w-full">
                            <i class="fas fa-clipboard-check"></i>{{ __('Save receipt & print labels') }}
                        </button>
                    </div>
                @endif

                @if ($created->isNotEmpty())
                    <div class="panel p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-gray-900 dark:text-white">{{ __('Labels for this receipt') }} · {{ $created->count() }} {{ __('units') }}</h3>
                            <button type="button" onclick="window.print()" class="btn-primary py-1.5"><i class="fas fa-print"></i>{{ __('Print labels') }}</button>
                        </div>
                        <x-tracking.label-sheet :items="$created" type="barcode" />
                    </div>
                @endif

                <div class="panel p-4">
                    <h3 class="font-semibold text-gray-900 dark:text-white mb-2">{{ __('Recent receipts') }}</h3>
                    <div class="overflow-x-auto -mx-4">
                        <table class="min-w-full">
                            <thead class="border-y border-gray-100 dark:border-gray-800"><tr>
                                @foreach ([__('Receipt'), __('Order'), __('Supplier'), __('Received'), __('By'), __('Existing system')] as $h)
                                    <th class="{{ $th }}">{{ $h }}</th>
                                @endforeach
                            </tr></thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @forelse ($recent as $r)
                                    @php($posting = $r->posting())
                                    <tr wire:key="grn-{{ $r->id }}">
                                        <td class="{{ $td }} font-mono whitespace-nowrap">{{ $r->reference }}</td>
                                        <td class="{{ $td }} font-mono whitespace-nowrap">{{ $r->order?->reference }}</td>
                                        <td class="{{ $td }}">{{ $r->order?->supplier_name ?? '—' }}</td>
                                        <td class="{{ $td }} whitespace-nowrap">{{ $r->received_at->format('j M Y H:i') }}</td>
                                        <td class="{{ $td }}">{{ $r->receiver?->name }}</td>
                                        <td class="{{ $td }} whitespace-nowrap">
                                            @php($state = $posting?->status ?? 'pending')
                                            <span @class(['px-2 py-0.5 rounded-full text-xs font-medium',
                                                'bg-green-100 text-green-800' => $state === \App\Models\OutboundTransaction::ACCEPTED,
                                                'bg-red-100 text-red-800' => in_array($state, [\App\Models\OutboundTransaction::REJECTED, \App\Models\OutboundTransaction::FAILED], true),
                                                'bg-gray-100 text-gray-700' => $state === \App\Models\OutboundTransaction::PENDING,
                                            ]) title="{{ $posting?->last_error }}">{{ \App\Models\OutboundTransaction::label($state) }}</span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="px-3 py-6 text-center text-sm text-gray-500">{{ __('No receipts yet.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </x-page-container>
</div>
