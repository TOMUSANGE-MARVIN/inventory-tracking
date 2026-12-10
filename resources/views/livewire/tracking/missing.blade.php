<div>
    <x-page-container title="{{ __('Missing items') }}" :breadcrumbs="[['label' => __('Stock tracking'), 'url' => route('tracking.overview')], ['label' => __('Missing items')]]">
        @php
            $th = 'px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
            $td = 'px-3 py-2 text-sm text-gray-800 dark:text-gray-200 align-top';
        @endphp

        <div class="space-y-4">
            <x-tracking.flash :flash="$flash" />

            <div class="panel p-4 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="inline-flex rounded-xl border border-gray-200 dark:border-gray-700 p-0.5 text-sm">
                        <button type="button" wire:click="$set('show', 'open')" @class(['px-3 py-1 rounded-lg', 'bg-primary-600 text-white' => $show === 'open', 'text-gray-600 dark:text-gray-300' => $show !== 'open'])>
                            {{ __('Awaiting decision') }} <span class="ml-1 tabular-nums">{{ $openCount }}</span>
                        </button>
                        <button type="button" wire:click="$set('show', 'decided')" @class(['px-3 py-1 rounded-lg', 'bg-primary-600 text-white' => $show === 'decided', 'text-gray-600 dark:text-gray-300' => $show !== 'decided'])>
                            {{ __('Decided') }}
                        </button>
                    </div>
                    <input type="search" wire:model.live.debounce.250ms="search" placeholder="{{ __('Label, product or transfer') }}" class="form-field py-1.5 w-full sm:w-64">
                </div>

                @if ($show === 'open')
                    <p class="text-xs text-gray-600 dark:text-gray-300">
                        {{ __('These were sent but not scanned in when the transfer was received.') }}
                        @if ($canDecide)
                            {{ __('Write each off as a loss, or say where it was found to put it back into stock. The decision is sent to the existing system.') }}
                        @else
                            {{ __('Head Office decides what happens to each. If you find one, tell Head Office where it is.') }}
                        @endif
                    </p>
                @endif

                <div class="overflow-x-auto -mx-4">
                    <table class="min-w-full">
                        <thead class="border-y border-gray-100 dark:border-gray-800"><tr>
                            <th class="{{ $th }}">{{ __('What') }}</th>
                            <th class="{{ $th }}">{{ __('Amount') }}</th>
                            <th class="{{ $th }}">{{ __('Transfer') }}</th>
                            <th class="{{ $th }}">{{ __('Reported') }}</th>
                            @if ($show === 'open')
                                <th class="{{ $th }}"></th>
                            @else
                                <th class="{{ $th }}">{{ __('Decision') }}</th>
                                <th class="{{ $th }}">{{ __('Existing system') }}</th>
                            @endif
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($cases as $case)
                                <tr wire:key="mi-{{ $case->id }}" @class(['bg-primary-50/50 dark:bg-primary-900/10' => $decidingId === $case->id])>
                                    <td class="{{ $td }}">
                                        <div class="font-medium text-gray-900 dark:text-white">{{ $case->product?->name }}</div>
                                        <div class="text-xs text-gray-500">
                                            <span @class(['font-mono' => $case->item])>{{ $case->label() }}</span>
                                            @if ($case->pack) · {{ $case->pack->label() }} @endif
                                            @if ($case->empty_container) · <span class="text-amber-700">{{ __('empty container') }}</span> @endif
                                        </div>
                                    </td>
                                    <td class="{{ $td }} whitespace-nowrap tabular-nums">{{ \App\Support\Quantity::format((float) $case->quantity_base, $case->product?->baseUnit()) }}</td>
                                    <td class="{{ $td }}">
                                        <div class="font-mono text-xs">{{ $case->transfer?->reference }}</div>
                                        <div class="text-xs text-gray-500">{{ $case->fromWarehouse?->name }} → {{ $case->toWarehouse?->name }}</div>
                                    </td>
                                    <td class="{{ $td }} whitespace-nowrap text-xs text-gray-600 dark:text-gray-300">{{ $case->created_at->format('j M Y') }}</td>

                                    @if ($show === 'open')
                                        <td class="{{ $td }} whitespace-nowrap text-right">
                                            @if ($canDecide && $decidingId !== $case->id)
                                                <button type="button" wire:click="start({{ $case->id }}, 'found')" class="btn-secondary py-1 text-xs"><i class="fas fa-search-location"></i>{{ __('Found') }}</button>
                                                <button type="button" wire:click="start({{ $case->id }}, 'write_off')" class="btn-secondary py-1 text-xs text-red-700"><i class="fas fa-ban"></i>{{ __('Write off') }}</button>
                                            @endif
                                        </td>
                                    @else
                                        <td class="{{ $td }}">
                                            <span @class(['px-2 py-0.5 rounded-full text-xs font-medium',
                                                'bg-green-100 text-green-800' => $case->status === \App\Models\MissingItem::RECOVERED,
                                                'bg-gray-200 text-gray-800' => $case->status === \App\Models\MissingItem::WRITTEN_OFF])>{{ $case->statusLabel() }}</span>
                                            @if ($case->foundWarehouse) <span class="text-xs">{{ __('at :place', ['place' => $case->foundWarehouse->name]) }}</span> @endif
                                            <div class="mt-0.5 text-xs text-gray-500">{{ $case->decider?->name }} · {{ $case->decided_at?->format('j M Y H:i') }}</div>
                                            @if ($case->reason) <div class="text-xs text-gray-600 dark:text-gray-300 italic">{{ $case->reason }}</div> @endif
                                        </td>
                                        <td class="{{ $td }} whitespace-nowrap">
                                            @php
                                                $posting = $case->posting();
                                                $state = $posting?->status ?? 'pending';
                                            @endphp
                                            <span @class(['px-2 py-0.5 rounded-full text-xs font-medium',
                                                'bg-green-100 text-green-800' => $state === \App\Models\OutboundTransaction::ACCEPTED,
                                                'bg-red-100 text-red-800' => in_array($state, [\App\Models\OutboundTransaction::REJECTED, \App\Models\OutboundTransaction::FAILED], true),
                                                'bg-gray-100 text-gray-700' => $state === \App\Models\OutboundTransaction::PENDING,
                                            ]) title="{{ $posting?->last_error }}">{{ \App\Models\OutboundTransaction::label($state) }}</span>
                                        </td>
                                    @endif
                                </tr>

                                @if ($decidingId === $case->id)
                                    <tr wire:key="mid-{{ $case->id }}" class="bg-primary-50/50 dark:bg-primary-900/10">
                                        <td colspan="5" class="px-3 pb-3">
                                            <div class="flex flex-wrap items-end gap-2">
                                                @if ($outcome === 'found')
                                                    <label class="text-xs text-gray-600 dark:text-gray-300">{{ __('Found at') }}
                                                        <select wire:model="foundWarehouseId" class="form-field mt-0.5 py-1 block">
                                                            @foreach ($locations as $l)
                                                                <option value="{{ $l->id }}">{{ $l->name }}</option>
                                                            @endforeach
                                                        </select>
                                                    </label>
                                                    <input type="text" wire:model="reason" placeholder="{{ __('Note (optional), e.g. left in the van') }}" class="form-field py-1 flex-1 min-w-48">
                                                    <button type="button" wire:click="confirm" wire:loading.attr="disabled" class="btn-primary py-1 text-sm"><i class="fas fa-check"></i>{{ __('Return to stock') }}</button>
                                                @else
                                                    <input type="text" wire:model="reason" placeholder="{{ __('Why is it being written off?') }}" class="form-field py-1 flex-1 min-w-48">
                                                    <button type="button" wire:click="confirm" wire:loading.attr="disabled" class="btn-primary bg-red-600 hover:bg-red-700 shadow-red-600/30 py-1 text-sm"><i class="fas fa-ban"></i>{{ __('Write off') }}</button>
                                                @endif
                                                <button type="button" wire:click="cancel" class="btn-secondary py-1 text-sm">{{ __('Cancel') }}</button>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr><td colspan="6" class="px-3 py-8 text-center text-sm text-gray-500">
                                    {{ $show === 'open' ? __('Nothing is missing. Everything sent has been scanned in.') : __('No decisions yet.') }}
                                </td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $cases->links() }}
            </div>
        </div>
    </x-page-container>
</div>
