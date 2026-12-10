<div>
    <x-page-container title="{{ __('Stock take') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Stock take')]]">
        @php
            $th = 'px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
            $td = 'px-3 py-2 text-sm text-gray-800 dark:text-gray-200 align-top';
            $q = fn ($n, $p) => $n === null ? '—' : \App\Support\Quantity::format((float) $n, $p?->baseUnit());
            $counting = $take?->status === \App\Models\StockTake::COUNTING;
        @endphp

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="space-y-4">
                @if ($locations->count() > 1 && (! $take || $counting))
                    <select wire:model.live="warehouseId" class="form-field w-full" aria-label="{{ __('Location') }}">
                        @foreach ($locations as $l)
                            <option value="{{ $l->id }}">{{ $l->name }}</option>
                        @endforeach
                    </select>
                @endif
                <x-tracking.flash :flash="$flash" />

                @if (! $take)
                    <button type="button" wire:click="start" wire:loading.attr="disabled" class="btn-primary w-full"><i class="fas fa-clipboard-list"></i>{{ __('Start a stock take here') }}</button>
                    <div class="panel p-4 text-xs text-gray-600 dark:text-gray-300">
                        <ol class="space-y-1 list-decimal list-inside">
                            <li>{{ __('Scan every labelled unit at the location, opened ones too.') }}</li>
                            <li>{{ __('Count the packs of counted products (or scan their barcode once per pack).') }}</li>
                            <li>{{ __('Say why for every difference from the official stock.') }}</li>
                            <li>{{ __('Head Office approves. Units not found are written off, units found here are moved here, and the differences go to the existing system.') }}</li>
                        </ol>
                    </div>
                @elseif ($counting)
                    <x-tracking.scanner id="stocktake-reader" />
                    <div class="panel p-4">
                        <h3 class="font-semibold text-gray-900 dark:text-white mb-2">{{ __('Last scanned') }}</h3>
                        <ul class="divide-y divide-gray-100 dark:divide-gray-800 text-sm">
                            @forelse ($scanned as $s)
                                <li wire:key="sti-{{ $s->id }}" class="py-1.5 flex items-center justify-between gap-2">
                                    <span class="min-w-0 truncate"><span class="font-mono">{{ $s->item?->code }}</span> · {{ $s->item?->product?->name }}
                                        @if ($s->item?->warehouse_id !== $take->warehouse_id)<span class="text-xs text-amber-700">· {{ __('recorded elsewhere') }}</span>@endif
                                    </span>
                                    <button type="button" wire:click="unscan({{ $s->stock_item_id }})" class="text-xs text-gray-500 hover:text-red-700" aria-label="{{ __('Remove') }}"><i class="fas fa-times"></i></button>
                                </li>
                            @empty
                                <li class="py-4 text-center text-gray-500">{{ __('Nothing scanned yet.') }}</li>
                            @endforelse
                        </ul>
                    </div>
                @endif

                <div class="panel p-4">
                    <h3 class="font-semibold text-gray-900 dark:text-white mb-2">{{ __('Stock takes') }}</h3>
                    <ul class="divide-y divide-gray-100 dark:divide-gray-800 text-sm">
                        @forelse ($recent as $r)
                            @php
                                $p = $r->status === \App\Models\StockTake::APPROVED ? $r->posting() : null;
                            @endphp
                            <li wire:key="st-{{ $r->id }}">
                                <button type="button" wire:click="open({{ $r->id }})" @class(['w-full text-left py-1.5 flex flex-wrap items-center justify-between gap-x-2', 'font-semibold' => $take?->id === $r->id])>
                                    <span><span class="font-mono text-xs">{{ $r->reference }}</span> · {{ $r->warehouse?->name }}</span>
                                    <span class="text-xs text-gray-500">
                                        {{ $r->statusLabel() }}@if ($p) · {{ \App\Models\OutboundTransaction::label($p->status) }}@endif
                                        @if ($r->needsRecount())<span class="text-red-700">· {{ __('count again') }}</span>@endif
                                    </span>
                                </button>
                            </li>
                        @empty
                            <li class="py-4 text-center text-gray-500">{{ __('None yet.') }}</li>
                        @endforelse
                    </ul>
                </div>
            </div>

            <div class="lg:col-span-2 space-y-4">
                @if ($take)
                    <div class="panel p-4 space-y-3">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <h3 class="font-mono text-lg font-semibold text-gray-900 dark:text-white">{{ $take->reference }}</h3>
                                <p class="text-sm text-gray-600 dark:text-gray-300">{{ $take->warehouse?->name }} · {{ __('counted by :name', ['name' => $take->counter?->name ?? '—']) }} · {{ $take->started_at->format('j M Y H:i') }}</p>
                            </div>
                            <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800">{{ $take->statusLabel() }}</span>
                        </div>
                        @if ($take->decision_note)<p class="text-sm text-gray-700 dark:text-gray-300">{{ __(':name: :note', ['name' => $take->approver?->name, 'note' => $take->decision_note]) }}</p>@endif
                        @if ($take->needsRecount())
                            <p class="text-sm rounded-lg bg-red-50 text-red-800 px-3 py-2">{{ __('The existing system\'s stock here changed after this count, so it refused the adjustment. Count the location again.') }}</p>
                        @endif

                        <div class="overflow-x-auto -mx-4">
                            <table class="min-w-full">
                                <thead class="border-y border-gray-100 dark:border-gray-800"><tr>
                                    <th class="{{ $th }}">{{ __('Product') }}</th>
                                    <th class="{{ $th }} text-right">{{ __('Official') }}</th>
                                    <th class="{{ $th }} text-right">{{ __('Counted') }}</th>
                                    <th class="{{ $th }} text-right">{{ __('Difference') }}</th>
                                    <th class="{{ $th }}">{{ __('Reason') }}</th>
                                </tr></thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @forelse ($lines as $l)
                                        @php
                                            $product = data_get($l, 'product');
                                            $pid = data_get($l, 'product_id');
                                            $delta = (float) data_get($l, 'delta_base');
                                        @endphp
                                        <tr wire:key="stl-{{ $pid }}" @class(['bg-amber-50/60 dark:bg-amber-900/10' => abs($delta) >= 0.0005])>
                                            <td class="{{ $td }}">
                                                <div class="font-medium text-gray-900 dark:text-white">{{ $product?->name }}</div>
                                                <div class="text-xs text-gray-500">
                                                    @if ($product?->isCounted())
                                                        @if ($counting)
                                                            <label class="inline-flex items-center gap-1">{{ __('Packs') }}
                                                                <input type="number" min="0" value="{{ $l['units'] }}" wire:change="setPacks('{{ $pid }}', $event.target.value)" class="form-field w-20 py-0.5 text-center">
                                                            </label>
                                                        @else
                                                            {{ trans_choice(':n pack|:n packs', (int) $l->counted_packs, ['n' => (int) $l->counted_packs]) }}
                                                        @endif
                                                    @elseif ($counting)
                                                        {{ trans_choice(':n unit scanned|:n units scanned', $l['units'], ['n' => $l['units']]) }}
                                                    @endif
                                                </div>
                                            </td>
                                            <td class="{{ $td }} text-right tabular-nums whitespace-nowrap">{{ $q(data_get($l, 'expected_base'), $product) }}</td>
                                            <td class="{{ $td }} text-right tabular-nums whitespace-nowrap">{{ $q(data_get($l, 'counted_base'), $product) }}</td>
                                            <td @class([$td, 'text-right tabular-nums whitespace-nowrap font-semibold', 'text-[#b02f2f]' => $delta < 0, 'text-[#13805a]' => $delta > 0])>
                                                {{ abs($delta) < 0.0005 ? '–' : ($delta > 0 ? '+' : '−') . \App\Support\Quantity::format(abs($delta), $product?->baseUnit()) }}
                                            </td>
                                            <td class="{{ $td }}">
                                                @if (abs($delta) >= 0.0005)
                                                    @if ($counting)
                                                        <input type="text" wire:model="reasons.{{ $pid }}" placeholder="{{ __('Why?') }}" class="form-field w-44 py-1 text-xs">
                                                    @else
                                                        <span class="text-xs italic">{{ $l->reason }}</span>
                                                    @endif
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="px-3 py-6 text-center text-sm text-gray-500">{{ __('No stock recorded here yet.') }}</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @if ($counting && $unscanned->isNotEmpty())
                            <div class="rounded-xl border border-amber-200 bg-amber-50 dark:bg-amber-900/20 p-3">
                                <div class="text-sm font-medium text-amber-900 dark:text-amber-100">{{ trans_choice(':n labelled unit recorded here is not scanned yet. If it is not found, it will be written off.|:n labelled units recorded here are not scanned yet. Those not found will be written off.', $unscanned->count(), ['n' => $unscanned->count()]) }}</div>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    @foreach ($unscanned->take(60) as $u)
                                        <span class="px-1.5 py-0.5 rounded bg-white dark:bg-gray-900 text-xs font-mono" title="{{ $u->product?->name }}">{{ $u->code }}</span>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if ($counting)
                            <div class="flex gap-2">
                                <button type="button" wire:click="submit" wire:loading.attr="disabled" class="btn-primary flex-1"><i class="fas fa-paper-plane"></i>{{ __('Send to Head Office') }}</button>
                                <button type="button" wire:click="cancel" wire:confirm="{{ __('Cancel this stock take? What was scanned is dropped.') }}" class="btn-secondary">{{ __('Cancel') }}</button>
                            </div>
                        @elseif ($take->status === \App\Models\StockTake::SUBMITTED)
                            @if ($canApprove)
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" wire:click="approve" wire:confirm="{{ __('Approve? Stock here is set to the count, units not found are written off, and the differences go to the existing system.') }}" class="btn-primary"><i class="fas fa-check"></i>{{ __('Approve') }}</button>
                                    <input type="text" wire:model="note" placeholder="{{ __('Why reject? e.g. count the store room again') }}" class="form-field flex-1 min-w-48">
                                    <button type="button" wire:click="reject" class="btn-secondary">{{ __('Reject') }}</button>
                                </div>
                            @else
                                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Waiting for Head Office to approve.') }}</p>
                            @endif
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </x-page-container>
</div>
