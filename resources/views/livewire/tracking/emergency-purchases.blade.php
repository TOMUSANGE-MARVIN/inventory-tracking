<div>
    <x-page-container title="{{ __('Emergency purchases') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Emergency purchases')]]">
        @php
            $th = 'px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
            $td = 'px-3 py-2 text-sm text-gray-800 dark:text-gray-200 align-top';
            $money = fn ($n) => $n === null ? '—' : 'UGX ' . number_format((float) $n);
        @endphp

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="space-y-4">
                <x-tracking.flash :flash="$flash" />

                @if (! $requesting)
                    <button type="button" wire:click="$set('requesting', true)" class="btn-primary w-full"><i class="fas fa-plus"></i>{{ __('Request an emergency purchase') }}</button>
                    <div class="panel p-4 text-xs text-gray-600 dark:text-gray-300">
                        <ol class="space-y-1 list-decimal list-inside">
                            <li>{{ __('Ask: what ran out, how many, and why it cannot wait for a requisition.') }}</li>
                            <li>{{ __('A branch admin or Head Office approves, with the most that may be spent.') }}</li>
                            <li>{{ __('Someone other than the approver buys it, and records the amount paid with a photo of the receipt.') }}</li>
                            <li>{{ __('It goes into the branch\'s stock and to the existing system (petty cash). Stick on the labels.') }}</li>
                        </ol>
                    </div>
                @else
                    <div class="panel p-4 space-y-3">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold text-gray-900 dark:text-white">{{ __('New request') }}</h3>
                            <button type="button" wire:click="$set('requesting', false)" class="text-gray-400 hover:text-gray-600" aria-label="{{ __('Close') }}"><i class="fas fa-times"></i></button>
                        </div>
                        @if ($branches->count() > 1)
                            <select wire:model="warehouseId" class="form-field w-full" aria-label="{{ __('Branch') }}">
                                @foreach ($branches as $b)
                                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                                @endforeach
                            </select>
                        @endif
                        <x-tracking.scanner id="ep-reader" />
                        <div class="relative">
                            <input type="search" wire:model.live.debounce.250ms="productSearch" placeholder="{{ __('Product name, or scan its barcode') }}" class="form-field w-full">
                            @if ($matches->isNotEmpty())
                                <ul class="absolute z-10 mt-1 w-full rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 shadow-lg divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($matches as $m)
                                        <li><button type="button" wire:click="pickProduct('{{ $m->id }}')" class="w-full text-left px-3 py-2 text-sm hover:bg-gray-50 dark:hover:bg-gray-800">{{ $m->name }}</button></li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                        @if ($product)
                            <div class="grid grid-cols-2 gap-2">
                                <select wire:model="packId" class="form-field" aria-label="{{ __('Pack size') }}">
                                    @foreach ($product->packs->where('is_active', true) as $p)
                                        <option value="{{ $p->id }}">{{ $p->label() }}</option>
                                    @endforeach
                                </select>
                                <label class="text-xs text-gray-600 dark:text-gray-300 flex items-center gap-2">{{ __('Packs') }}
                                    <input type="number" min="1" wire:model="packs" class="form-field w-20 py-1.5">
                                </label>
                            </div>
                            @if ($product->reference_price)
                                <p class="text-xs text-gray-500">{{ __('Reference price: :p a pack', ['p' => $money($product->reference_price)]) }}</p>
                            @endif
                        @endif
                        <input type="number" min="0" wire:model="estimate" placeholder="{{ __('Expected cost in UGX (optional)') }}" class="form-field w-full">
                        <textarea wire:model="reason" rows="2" placeholder="{{ __('Why it cannot wait, e.g. ran out mid-service') }}" class="form-field w-full"></textarea>
                        <button type="button" wire:click="submitRequest" wire:loading.attr="disabled" class="btn-primary w-full"><i class="fas fa-paper-plane"></i>{{ __('Send for approval') }}</button>
                    </div>
                @endif
            </div>

            <div class="lg:col-span-2 space-y-4">
                <div class="panel p-4 space-y-3">
                    <div class="inline-flex rounded-xl border border-gray-200 dark:border-gray-700 p-0.5 text-sm">
                        @foreach (['open' => __('In progress') . ' ' . $openCount, 'done' => __('Bought'), 'closed' => __('Rejected / cancelled')] as $key => $label)
                            <button type="button" wire:click="$set('show', '{{ $key }}')" @class(['px-3 py-1 rounded-lg', 'bg-primary-600 text-white' => $show === $key, 'text-gray-600 dark:text-gray-300' => $show !== $key])>{{ $label }}</button>
                        @endforeach
                    </div>

                    <ul class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($purchases as $ep)
                            @php
                                $canApprove = \App\Services\EmergencyPurchases::canApprove($ep);
                                $unit = $ep->product?->baseUnit();
                                $posting = $ep->status === \App\Models\EmergencyPurchase::POSTED ? $ep->posting() : null;
                            @endphp
                            <li wire:key="ep-{{ $ep->id }}" class="py-3 space-y-2">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="font-medium text-gray-900 dark:text-white">
                                            {{ $ep->quantity_packs }} × {{ $ep->product?->name }} <span class="text-xs font-normal text-gray-500">{{ $ep->pack?->label() }}</span>
                                        </div>
                                        <div class="text-xs text-gray-500">
                                            <span class="font-mono">{{ $ep->reference }}</span> · {{ $ep->warehouse?->name }} · {{ __('asked by :name', ['name' => $ep->requester?->name ?? '—']) }} {{ $ep->created_at->diffForHumans() }}
                                        </div>
                                        <div class="text-xs text-gray-600 dark:text-gray-300 italic">{{ $ep->reason }}</div>
                                    </div>
                                    <span class="whitespace-nowrap px-2 py-0.5 rounded-full text-xs font-medium {{ $ep->statusColor() }}">{{ $ep->statusLabel() }}</span>
                                </div>

                                <div class="text-xs text-gray-600 dark:text-gray-300 flex flex-wrap gap-x-4 gap-y-0.5">
                                    @if ($ep->estimated_amount)<span>{{ __('Expected :a', ['a' => $money($ep->estimated_amount)]) }}</span>@endif
                                    @if ($ep->approved_maximum)<span>{{ __('Approved up to :a by :name', ['a' => $money($ep->approved_maximum), 'name' => $ep->approver?->name]) }}</span>@endif
                                    @if ($ep->status === \App\Models\EmergencyPurchase::REJECTED)<span>{{ __('Rejected by :name: :note', ['name' => $ep->approver?->name, 'note' => $ep->decision_note]) }}</span>@endif
                                    @if ($ep->actual_amount)
                                        <span class="font-semibold">{{ __('Paid :a', ['a' => $money($ep->actual_amount)]) }}</span>
                                        @if ($ep->variance() !== null)<span @class(['text-[#b02f2f]' => $ep->variance() > 0])>{{ __('vs reference :v', ['v' => ($ep->variance() > 0 ? '+' : '') . number_format($ep->variance())]) }}</span>@endif
                                        <span>{{ __('from :s', ['s' => $ep->supplierName() ?? '—']) }}@if ($ep->submission && ! $ep->supplier_id) ({{ mb_strtolower($ep->submission->statusLabel()) }})@endif</span>
                                        <span>{{ __('bought by :name', ['name' => $ep->purchaser?->name]) }}</span>
                                        @if ($ep->receipt_path)<a href="{{ URL::signedRoute('emergency-purchases.receipt', $ep) }}" target="_blank" class="text-primary-600 hover:underline"><i class="fas fa-receipt mr-0.5"></i>{{ __('Receipt') }}</a>@elseif ($ep->missing_receipt)<span class="text-amber-700">{{ __('No receipt: :r', ['r' => $ep->missing_receipt_reason]) }}</span>@endif
                                    @endif
                                    @if ($ep->overLimitApprover)<span>{{ __('Amount over the limit accepted by :name', ['name' => $ep->overLimitApprover->name]) }}</span>@endif
                                    @if ($posting)<span title="{{ $posting->last_error }}">{{ __('Existing system: :s', ['s' => $posting->response['data']['status'] ?? ucfirst($posting->status)]) }}</span>@endif
                                </div>

                                @if ($actingId === $ep->id)
                                    <div class="rounded-xl bg-gray-50 dark:bg-gray-800/60 p-3 space-y-2">
                                        @if ($mode === 'approve')
                                            <div class="flex flex-wrap gap-2 items-end">
                                                <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Most that may be spent (UGX)') }}<input type="number" min="0" wire:model="amount" class="form-field mt-0.5 w-40 block"></label>
                                                <input type="text" wire:model="note" placeholder="{{ __('Note (optional)') }}" class="form-field flex-1 min-w-40">
                                            </div>
                                        @elseif ($mode === 'reject')
                                            <input type="text" wire:model="note" placeholder="{{ __('Why is it rejected?') }}" class="form-field w-full">
                                        @else
                                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                                <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Amount paid (UGX)') }}<input type="number" min="0" wire:model="amount" class="form-field mt-0.5 w-full"></label>
                                                <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Packs bought') }}<input type="number" min="1" wire:model="packs" class="form-field mt-0.5 w-full"></label>
                                            </div>
                                            <div class="space-y-1">
                                                <label class="text-xs text-gray-600 dark:text-gray-300 inline-flex items-center gap-1.5"><input type="checkbox" wire:model.live="newSupplier" class="rounded">{{ __('A supplier not on the list') }}</label>
                                                @if ($newSupplier)
                                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                                        <input type="text" wire:model="supplierName" maxlength="100" placeholder="{{ __('Supplier name') }}" class="form-field">
                                                        <input type="tel" wire:model="supplierPhone" placeholder="{{ __('Phone, e.g. 0772 123456') }}" class="form-field">
                                                        <input type="text" wire:model="supplierTin" placeholder="{{ __('TIN (if known)') }}" class="form-field">
                                                    </div>
                                                    <p class="text-[11px] text-gray-500">{{ __('Sent to the existing system, which matches it to a supplier it has or adds it.') }}</p>
                                                @else
                                                    <select wire:model="supplierId" class="form-field w-full" aria-label="{{ __('Supplier') }}">
                                                        <option value="">{{ __('Supplier…') }}</option>
                                                        @foreach ($suppliers as $s)
                                                            <option value="{{ $s->id }}">{{ $s->name }}@if ($s->is_emergency_supplier) · {{ __('emergency') }}@endif</option>
                                                        @endforeach
                                                    </select>
                                                @endif
                                            </div>
                                            <div class="space-y-1">
                                                <label class="text-xs text-gray-600 dark:text-gray-300 block">{{ __('Photo of the receipt') }}
                                                    <input type="file" wire:model="receipt" accept="image/*" capture="environment" class="mt-0.5 block text-sm">
                                                </label>
                                                <div wire:loading wire:target="receipt" class="text-xs text-gray-500">{{ __('Uploading…') }}</div>
                                                @error('receipt')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                                                @if (! $receipt)
                                                    <label class="text-xs text-gray-600 dark:text-gray-300 inline-flex items-center gap-1.5"><input type="checkbox" wire:model.live="missingReceipt" class="rounded">{{ __('There is no receipt (it will be reviewed)') }}</label>
                                                    @if ($missingReceipt)
                                                        <input type="text" wire:model="missingReason" placeholder="{{ __('Why? e.g. market stall gives none') }}" class="form-field w-full">
                                                    @endif
                                                @endif
                                            </div>
                                        @endif
                                        <div class="flex gap-2">
                                            <button type="button" wire:click="confirm" wire:loading.attr="disabled" @class(['btn-primary py-1.5 text-sm', 'bg-red-600 hover:bg-red-700' => $mode === 'reject'])>
                                                {{ match ($mode) { 'approve' => __('Approve'), 'reject' => __('Reject'), default => __('Save purchase') } }}
                                            </button>
                                            <button type="button" wire:click="stopActing" class="btn-secondary py-1.5 text-sm">{{ __('Cancel') }}</button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex flex-wrap gap-2">
                                        @if ($ep->status === \App\Models\EmergencyPurchase::REQUESTED && $canApprove)
                                            <button type="button" wire:click="act({{ $ep->id }}, 'approve')" class="btn-primary py-1 px-3 text-xs"><i class="fas fa-check"></i>{{ __('Approve') }}</button>
                                            <button type="button" wire:click="act({{ $ep->id }}, 'reject')" class="btn-secondary py-1 px-3 text-xs">{{ __('Reject') }}</button>
                                        @endif
                                        @if ($ep->status === \App\Models\EmergencyPurchase::APPROVED && auth()->id() !== $ep->approved_by)
                                            <button type="button" wire:click="act({{ $ep->id }}, 'buy')" class="btn-primary py-1 px-3 text-xs"><i class="fas fa-shopping-basket"></i>{{ __('Record purchase') }}</button>
                                        @endif
                                        @if ($ep->status === \App\Models\EmergencyPurchase::OVER_LIMIT && $canApprove)
                                            <button type="button" wire:click="approveOverLimit({{ $ep->id }})" wire:confirm="{{ __('Accept :a, over the approved :m?', ['a' => $money($ep->actual_amount), 'm' => $money($ep->approved_maximum)]) }}" class="btn-primary py-1 px-3 text-xs">{{ __('Accept the amount') }}</button>
                                        @endif
                                        @if (in_array($ep->status, [\App\Models\EmergencyPurchase::REQUESTED, \App\Models\EmergencyPurchase::APPROVED], true))
                                            <button type="button" wire:click="cancel({{ $ep->id }})" wire:confirm="{{ __('Cancel :ref?', ['ref' => $ep->reference]) }}" class="btn-secondary py-1 px-3 text-xs">{{ __('Cancel') }}</button>
                                        @endif
                                    </div>
                                @endif
                            </li>
                        @empty
                            <li class="py-8 text-center text-sm text-gray-500">{{ $show === 'open' ? __('No emergency purchases in progress.') : __('None yet.') }}</li>
                        @endforelse
                    </ul>
                </div>

                @if ($created->isNotEmpty())
                    <div class="panel p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-gray-900 dark:text-white">{{ __('Labels') }} · {{ $created->count() }} {{ __('units') }}</h3>
                            <button type="button" onclick="window.print()" class="btn-primary py-1.5"><i class="fas fa-print"></i>{{ __('Print labels') }}</button>
                        </div>
                        <x-tracking.label-sheet :items="$created" type="barcode" />
                    </div>
                @endif
            </div>
        </div>
    </x-page-container>
</div>
