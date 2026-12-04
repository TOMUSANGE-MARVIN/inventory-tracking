<div>
    <x-page-container title="{{ __('Receive new stock') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Receive new stock')]]">
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div class="space-y-4">
                <div class="panel p-4">
                    <ol class="text-xs text-gray-600 dark:text-gray-300 space-y-1 list-decimal list-inside">
                        <li>{{ __('Scan the barcode on each item, then set how many.') }}</li>
                        <li>{{ __('Save and stick a barcode label on every item.') }}</li>
                    </ol>
                </div>

                <x-tracking.scanner id="arrival-reader" />
                <x-tracking.flash :flash="$flash" />
            </div>

            <div class="panel p-4 space-y-3">

                <div class="flex items-baseline justify-between gap-2">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Items') }}</span>
                    <span class="text-xs text-gray-500">{{ __('Quantity = number of packs') }}</span>
                </div>

                {{-- Scanning adds the product; staff only adjust the quantity. Latest scan on top. --}}
                <ul class="divide-y divide-gray-100 dark:divide-gray-800 rounded-xl border border-gray-200 dark:border-gray-800">
                    @forelse (array_reverse($lines, true) as $pid => $n)
                        @php
                            $lp = $lineProducts[$pid] ?? null;
                            $activePacks = $lp?->packs->where('is_active', true)->values() ?? collect();
                            $chosen = $activePacks->firstWhere('id', (int) ($packIds[$pid] ?? 0)) ?? $lp?->defaultPack();
                        @endphp
                        <li wire:key="line-{{ $pid }}" @class(['flex items-center gap-2 px-3 py-2.5', 'bg-primary-50/60 dark:bg-primary-900/20' => $pid === $lastProductId])>
                            <span class="flex-1 min-w-0">
                                <span class="flex items-center gap-1.5">
                                    <span class="text-sm font-medium text-gray-900 dark:text-white truncate">{{ $lp?->name }}</span>
                                    @if ($lp?->isCounted())
                                        <span class="shrink-0 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-amber-100 text-amber-800" title="{{ __('Counted, no label per unit') }}">{{ __('Counted') }}</span>
                                    @else
                                        <span class="shrink-0 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-primary-100 text-primary-800" title="{{ __('A barcode label on every unit') }}">{{ __('Labelled') }}</span>
                                    @endif
                                </span>
                                @if ($activePacks->count() > 1)
                                    <select wire:model.live="packIds.{{ $pid }}" class="mt-1 form-field py-1 text-xs w-full max-w-[14rem]" aria-label="{{ __('Pack size') }}">
                                        @foreach ($activePacks as $pk)
                                            <option value="{{ $pk->id }}" @selected($chosen?->id === $pk->id)>{{ $pk->label() }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                <span class="block text-[11px] text-gray-500 truncate">
                                    <span class="font-mono">{{ $lp?->code }}</span>
                                    @if ($lp) · {{ $n }} × {{ \App\Support\Quantity::format($lp->netQuantity($chosen), $lp->baseUnit()) }} = <strong>{{ \App\Support\Quantity::format($n * $lp->netQuantity($chosen), $lp->baseUnit()) }}</strong>@endif
                                </span>
                            </span>
                            <span class="flex flex-col items-center shrink-0">
                            <span class="flex items-center rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden">
                                <button type="button" wire:click="setLine('{{ $pid }}', {{ $n - 1 }})" class="w-9 h-9 grid place-items-center text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800" aria-label="{{ __('One less') }}"><i class="fas fa-minus text-xs"></i></button>
                                <input type="number" min="0" max="{{ $lp?->isCounted() ? 100000 : 500 }}" inputmode="numeric" value="{{ $n }}" wire:change="setLine('{{ $pid }}', $event.target.value)" aria-label="{{ __('Quantity') }}"
                                    class="w-14 h-9 text-center text-sm font-semibold bg-transparent border-x border-gray-200 dark:border-gray-700 text-gray-900 dark:text-white focus:outline-none [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none">
                                <button type="button" wire:click="setLine('{{ $pid }}', {{ $n + 1 }})" class="w-9 h-9 grid place-items-center text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800" aria-label="{{ __('One more') }}"><i class="fas fa-plus text-xs"></i></button>
                            </span>
                            <span class="mt-0.5 text-[11px] text-gray-500">{{ trans_choice('pack|packs', $n) }}</span>
                            </span>
                        </li>
                    @empty
                        <li class="px-3 py-6 text-center text-sm text-gray-500">
                            <i class="fas fa-barcode text-2xl text-gray-300 dark:text-gray-600 block mb-2"></i>
                            {{ __('Scan the barcode on each item.') }}
                        </li>
                    @endforelse
                </ul>

                {{-- Rare case: a product with no barcode on it. --}}
                <div x-data="{ open: false }">
                    <button type="button" @click="open = !open" class="text-xs font-medium text-primary-600 dark:text-primary-400 hover:underline">
                        <i class="fas fa-search mr-1"></i>{{ __('No barcode on it? Pick the product') }}
                    </button>
                    <div x-show="open" x-cloak class="mt-2 flex gap-2">
                        <select wire:model="productId" class="form-field flex-1 min-w-0">
                            <option value="">{{ __('Choose product…') }}</option>
                            @foreach ($products as $p)
                                <option value="{{ $p->id }}">{{ $p->name }}</option>
                            @endforeach
                        </select>
                        <button type="button" wire:click="addLine" class="btn-secondary px-3 shrink-0"><i class="fas fa-plus"></i>{{ __('Add') }}</button>
                    </div>
                </div>

                <label class="block text-sm">
                    <span class="text-gray-700 dark:text-gray-300">{{ __('Received at') }}</span>
                    <select wire:model="warehouseId" class="mt-1 w-full form-field">
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}">{{ $w->name }}</option>
                        @endforeach
                    </select>
                </label>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <input type="text" wire:model="batch" placeholder="{{ __('Batch / lot (optional)') }}" class="form-field">
                    <input type="text" wire:model="note" placeholder="{{ __('Supplier / delivery note') }}" class="form-field">
                </div>

                @php
                    $units = array_sum($lines);
                    $labelled = collect($lines)->reject(fn ($n, $pid) => $lineProducts[$pid]?->isCounted())->sum();
                    $countedPacks = $units - $labelled;
                @endphp
                @if ($lines)
                    <div class="rounded-lg bg-primary-50 dark:bg-primary-900/20 p-3 text-sm text-primary-900 dark:text-primary-100 space-y-0.5">
                        @if ($labelled)
                            <div>{!! __('<strong>:n</strong>, each with its own barcode.', ['n' => e(trans_choice(':n labelled unit|:n labelled units', $labelled, ['n' => $labelled]))]) !!}</div>
                        @endif
                        @if ($countedPacks)
                            <div>{!! __('<strong>:n</strong>, added to stock without labels.', ['n' => e(trans_choice(':n counted pack|:n counted packs', $countedPacks, ['n' => $countedPacks]))]) !!}</div>
                        @endif
                    </div>
                @endif

                <button type="button" wire:click="save" wire:loading.attr="disabled" @disabled(empty($lines)) class="btn-primary w-full">
                    <i class="fas fa-tags"></i>
                    @if (! $lines)
                        {{ __('Save items & print labels') }}
                    @elseif ($labelled)
                        {{ trans_choice('Save :n pack & print labels|Save :n packs & print labels', $units, ['n' => $units]) }}
                    @else
                        {{ trans_choice('Save :n pack|Save :n packs', $units, ['n' => $units]) }}
                    @endif
                </button>
            </div>
        </div>

        @if ($created->isNotEmpty())
            <div class="mt-4 panel p-4 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-semibold text-gray-900 dark:text-white">
                        {{ __('Labels for this delivery') }} · {{ $created->count() }} {{ __('units') }}
                    </h3>
                    <button type="button" onclick="window.print()" class="btn-primary py-1.5"><i class="fas fa-print"></i>{{ __('Print labels') }}</button>
                </div>
                <div class="print-area space-y-4">
                    <x-tracking.label-sheet :items="$created" type="barcode" :standalone="false" />
                </div>
                <div x-data="{ open: false }" class="border-t border-gray-100 dark:border-gray-800 pt-3">
                    <button type="button" x-show="!open" @click="open = true" class="text-sm text-red-600 hover:underline"><i class="fas fa-undo mr-1"></i>{{ __('Entered by mistake? Undo this delivery') }}</button>
                    <div x-show="open" x-cloak class="rounded-xl border border-red-200 dark:border-red-800 bg-red-50 dark:bg-red-900/20 p-4 space-y-2">
                        <p class="text-sm text-red-900 dark:text-red-200">{{ __('Removes this delivery and its :n units from stock. Only possible before any unit is moved or used. The undo is logged with your name and reason.', ['n' => $created->count()]) }}</p>
                        <input type="text" wire:model="undoReason" placeholder="{{ __('Reason, e.g. wrong quantity entered') }}" class="form-field w-full">
                        @error('undoReason') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <div class="flex gap-2">
                            <button type="button" wire:click="undoLast" wire:loading.attr="disabled" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700"><i class="fas fa-undo"></i>{{ __('Undo delivery') }}</button>
                            <button type="button" @click="open = false" class="btn-secondary py-2 text-sm">{{ __('Keep it') }}</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </x-page-container>
</div>
