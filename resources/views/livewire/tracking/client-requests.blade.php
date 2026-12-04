<div>
    <x-page-container title="{{ __('Client requests') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Client requests')]]">
        @php
            $th = 'px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
            $td = 'px-3 py-2 text-sm text-gray-800 dark:text-gray-200 align-top';
            $ugx = fn ($v) => $v === null ? '—' : 'UGX ' . number_format((float) $v);
            $badge = fn ($s) => match ($s) {
                \App\Models\ClientRequest::ARRIVED => 'bg-green-100 text-green-800',
                \App\Models\ClientRequest::ORDERED => 'bg-blue-100 text-blue-800',
                \App\Models\ClientRequest::REQUESTED => 'bg-amber-100 text-amber-800',
                default => 'bg-gray-200 text-gray-700',
            };
        @endphp

        <div class="space-y-4">
            <x-tracking.flash :flash="$flash" />

            {{-- New request --}}
            @if ($adding)
                <div class="panel p-4 space-y-3">
                    <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('New client request') }}</h2>
                    <p class="text-xs text-gray-600 dark:text-gray-300">{{ __('For something the salon does not stock. The client pays for it, so it is not added to stock.') }}</p>
                    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        @if ($branches->count() > 1)
                            <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Branch') }}
                                <select wire:model="warehouseId" class="form-field mt-1 py-1.5 block w-full">
                                    @foreach ($branches as $b)
                                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                        <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Client') }}
                            <input type="text" wire:model="clientName" class="form-field mt-1 py-1.5 block w-full" placeholder="{{ __('Name') }}">
                        </label>
                        <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Phone (optional)') }}
                            <input type="tel" wire:model="clientPhone" class="form-field mt-1 py-1.5 block w-full" placeholder="0772 123456">
                        </label>
                        <label class="text-xs text-gray-600 dark:text-gray-300 lg:col-span-2">{{ __('What they asked for') }}
                            <input type="text" wire:model="item" class="form-field mt-1 py-1.5 block w-full" placeholder="{{ __('e.g. Gold hoop earrings, small') }}">
                        </label>
                        <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('How many') }}
                            <input type="number" min="1" max="100" wire:model="quantity" class="form-field mt-1 py-1.5 block w-full">
                        </label>
                        <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Price quoted (total)') }}
                            <input type="text" inputmode="numeric" wire:model="quoted" class="form-field mt-1 py-1.5 block w-full" placeholder="UGX">
                        </label>
                        <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Deposit paid') }}
                            <input type="text" inputmode="numeric" wire:model="deposit" class="form-field mt-1 py-1.5 block w-full" placeholder="UGX">
                        </label>
                        <label class="text-xs text-gray-600 dark:text-gray-300 sm:col-span-2 lg:col-span-4">{{ __('Note (optional)') }}
                            <input type="text" wire:model="note" class="form-field mt-1 py-1.5 block w-full" placeholder="{{ __('Colour, size, when they need it') }}">
                        </label>
                    </div>
                    <div class="flex gap-2">
                        <button type="button" wire:click="save" wire:loading.attr="disabled" class="btn-primary py-1.5 text-sm"><i class="fas fa-check"></i>{{ __('Save request') }}</button>
                        <button type="button" wire:click="$set('adding', false)" class="btn-secondary py-1.5 text-sm">{{ __('Cancel') }}</button>
                    </div>
                </div>
            @endif

            <div class="panel p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="inline-flex rounded-xl border border-gray-200 dark:border-gray-700 p-0.5 text-sm">
                        <button type="button" wire:click="$set('show', 'open')" @class(['px-3 py-1 rounded-lg', 'bg-primary-600 text-white' => $show === 'open', 'text-gray-600 dark:text-gray-300' => $show !== 'open'])>
                            {{ __('Open') }} <span class="ml-1 tabular-nums">{{ $openCount }}</span>
                        </button>
                        <button type="button" wire:click="$set('show', 'done')" @class(['px-3 py-1 rounded-lg', 'bg-primary-600 text-white' => $show === 'done', 'text-gray-600 dark:text-gray-300' => $show !== 'done'])>
                            {{ __('Collected or cancelled') }}
                        </button>
                    </div>
                    <div class="flex gap-2 w-full sm:w-auto">
                        <input type="search" wire:model.live.debounce.250ms="search" placeholder="{{ __('Client, phone, item or reference') }}" class="form-field py-1.5 flex-1 sm:w-64">
                        @if (! $adding && $branches->isNotEmpty())
                            <button type="button" wire:click="$set('adding', true)" class="btn-primary py-1.5 text-sm whitespace-nowrap"><i class="fas fa-plus"></i>{{ __('New request') }}</button>
                        @endif
                    </div>
                </div>

                <div class="overflow-x-auto -mx-4">
                    <table class="min-w-full">
                        <thead class="border-y border-gray-100 dark:border-gray-800"><tr>
                            <th class="{{ $th }}">{{ __('Client') }}</th>
                            <th class="{{ $th }}">{{ __('Item') }}</th>
                            <th class="{{ $th }}">{{ __('Status') }}</th>
                            <th class="{{ $th }} text-right">{{ __('Quoted') }}</th>
                            <th class="{{ $th }} text-right">{{ __('Deposit') }}</th>
                            <th class="{{ $th }} text-right">{{ $show === 'open' ? __('Cost') : __('Paid') }}</th>
                            <th class="{{ $th }}"></th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($requests as $r)
                                <tr wire:key="cr-{{ $r->id }}" @class(['bg-primary-50/50 dark:bg-primary-900/10' => $actingId === $r->id])>
                                    <td class="{{ $td }}">
                                        <div class="font-medium text-gray-900 dark:text-white">{{ $r->client_name }}</div>
                                        <div class="text-xs text-gray-500">{{ $r->client_phone }} @if ($r->client_phone) · @endif <span class="font-mono">{{ $r->reference }}</span></div>
                                    </td>
                                    <td class="{{ $td }}">
                                        <div>{{ $r->quantity > 1 ? $r->quantity . ' × ' : '' }}{{ $r->item }}</div>
                                        <div class="text-xs text-gray-500">{{ $r->warehouse?->name }} · {{ $r->created_at->format('j M') }} · {{ $r->requester?->name }}</div>
                                        @if ($r->note) <div class="text-xs italic text-gray-600 dark:text-gray-300">{{ $r->note }}</div> @endif
                                    </td>
                                    <td class="{{ $td }} whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $badge($r->status) }}">{{ $r->statusLabel() }}</span>
                                        @if ($r->bought_from) <div class="mt-0.5 text-xs text-gray-500">{{ $r->bought_from }}</div> @endif
                                        @if ($r->cancel_reason) <div class="mt-0.5 text-xs italic text-gray-500">{{ $r->cancel_reason }}</div> @endif
                                        @if ($r->receipt_no) <div class="mt-0.5 text-xs text-gray-500">{{ __('Receipt') }} {{ $r->receipt_no }}</div> @endif
                                    </td>
                                    <td class="{{ $td }} text-right tabular-nums whitespace-nowrap">{{ $ugx($r->quoted_price) }}</td>
                                    <td class="{{ $td }} text-right tabular-nums whitespace-nowrap">{{ (float) $r->deposit ? $ugx($r->deposit) : '—' }}</td>
                                    <td class="{{ $td }} text-right tabular-nums whitespace-nowrap">
                                        @if ($show === 'open')
                                            {{ $ugx($r->cost) }}
                                        @else
                                            {{ $ugx($r->amount_paid) }}
                                            @if (($d = $r->difference()) !== null && $d < 0)
                                                <div class="text-xs text-red-700">{{ __(':amount not covered', ['amount' => number_format(-$d)]) }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="{{ $td }} whitespace-nowrap text-right">
                                        @if ($show === 'open' && $actingId !== $r->id && \App\Services\ClientRequests::canManage($r))
                                            @if ($r->status === \App\Models\ClientRequest::REQUESTED)
                                                <button type="button" wire:click="act({{ $r->id }}, 'order')" class="btn-secondary py-1 text-xs"><i class="fas fa-shopping-cart"></i>{{ __('Ordered') }}</button>
                                            @endif
                                            @if ($r->status !== \App\Models\ClientRequest::ARRIVED)
                                                <button type="button" wire:click="act({{ $r->id }}, 'arrived')" class="btn-secondary py-1 text-xs"><i class="fas fa-box"></i>{{ __('It\'s in') }}</button>
                                            @else
                                                <button type="button" wire:click="act({{ $r->id }}, 'collect')" class="btn-primary py-1 text-xs"><i class="fas fa-hand-holding"></i>{{ __('Collected') }}</button>
                                            @endif
                                            <button type="button" wire:click="act({{ $r->id }}, 'cancel')" class="btn-secondary py-1 text-xs text-red-700" title="{{ __('Cancel') }}"><i class="fas fa-times"></i></button>
                                        @endif
                                    </td>
                                </tr>

                                @if ($actingId === $r->id)
                                    <tr wire:key="cra-{{ $r->id }}" class="bg-primary-50/50 dark:bg-primary-900/10">
                                        <td colspan="7" class="px-3 pb-3">
                                            <div class="flex flex-wrap items-end gap-2">
                                                @if (in_array($step, ['order', 'arrived'], true))
                                                    <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Bought from') }}
                                                        <input type="text" wire:model="boughtFrom" class="form-field mt-0.5 py-1 block" placeholder="{{ __('Shop or supplier') }}">
                                                    </label>
                                                    <label class="text-xs text-gray-600 dark:text-gray-300">{{ $step === 'arrived' ? __('What the salon paid') : __('Cost, if known') }}
                                                        <input type="text" inputmode="numeric" wire:model="amount" class="form-field mt-0.5 py-1 block" placeholder="UGX">
                                                    </label>
                                                @elseif ($step === 'collect')
                                                    <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Paid in total, deposit included') }}
                                                        <input type="text" inputmode="numeric" wire:model="amount" class="form-field mt-0.5 py-1 block" placeholder="UGX">
                                                    </label>
                                                    <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Till receipt no. (optional)') }}
                                                        <input type="text" wire:model="receiptNo" class="form-field mt-0.5 py-1 block">
                                                    </label>
                                                @else
                                                    <input type="text" wire:model="reason" placeholder="{{ __('Why, and what happened to any deposit') }}" class="form-field py-1 flex-1 min-w-48">
                                                @endif
                                                <button type="button" wire:click="confirm" wire:loading.attr="disabled" @class(['btn-primary py-1 text-sm', 'bg-red-600 hover:bg-red-700 shadow-red-600/30' => $step === 'cancel'])>
                                                    <i class="fas fa-check"></i>{{ match ($step) { 'order' => __('Mark ordered'), 'arrived' => __('Mark in'), 'collect' => __('Mark collected'), default => __('Cancel request') } }}
                                                </button>
                                                <button type="button" wire:click="stop" class="btn-secondary py-1 text-sm">{{ __('Back') }}</button>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr><td colspan="7" class="px-3 py-8 text-center text-sm text-gray-500">
                                    {{ $show === 'open' ? __('No open requests.') : __('Nothing collected or cancelled yet.') }}
                                </td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $requests->links() }}
            </div>
        </div>
    </x-page-container>
</div>
