@php
    $th = 'px-4 py-2.5 text-left text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-4 py-2.5 text-sm text-gray-800 dark:text-gray-200';
    $badge = fn (?string $s) => match ($s) {
        'ok', 'accepted' => 'bg-green-100 text-green-800',
        'partial', 'pending', 'running' => 'bg-amber-100 text-amber-800',
        'failed', 'rejected' => 'bg-red-100 text-red-800',
        default => 'bg-gray-100 text-gray-700',
    };
@endphp

<div class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-gray-900 dark:text-white">{{ __('Existing system link') }}</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('Records copied from the existing system, and the postings sent back to it.') }}
                <span class="ml-1 px-2 py-0.5 rounded-full text-xs font-medium {{ $driver === 'http' ? 'bg-blue-100 text-blue-800' : 'bg-purple-100 text-purple-800' }}">
                    {{ $driver === 'http' ? __('Live API') : __('Sample data (no live connection)') }}
                </span>
                @unless ($enabled)
                    <span class="ml-1 px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700">{{ __('Automatic runs off') }}</span>
                @endunless
            </p>
        </div>
        <div class="flex gap-2">
            <button type="button" wire:click="syncNow" wire:loading.attr="disabled" class="btn-secondary py-2"><i class="fas fa-download"></i>{{ __('Copy records now') }}</button>
            <button type="button" wire:click="sendNow" wire:loading.attr="disabled" class="btn-primary py-2"><i class="fas fa-paper-plane"></i>{{ __('Send postings now') }}</button>
        </div>
    </div>

    <x-tracking.flash :flash="$flash" />

    <div class="grid grid-cols-2 xl:grid-cols-4 gap-4">
        @foreach ([
            [__('Waiting to send'), $counts['pending'] ?? 0, 'clock'],
            [__('Accepted'), $counts['accepted'] ?? 0, 'check-circle'],
            [__('Refused'), $counts['rejected'] ?? 0, 'ban'],
            [__('Failed to send'), $counts['failed'] ?? 0, 'exclamation-triangle'],
            ...(($counts['not_sent'] ?? 0) > 0 ? [[__('Not sent: their system moves it'), $counts['not_sent'], 'pause-circle']] : []),
        ] as [$label, $value, $icon])
            <div class="panel p-4 flex items-start justify-between gap-2">
                <div>
                    <div class="text-xs sm:text-sm text-gray-600 dark:text-gray-300">{{ $label }}</div>
                    <div class="mt-1 text-lg sm:text-2xl font-bold text-gray-900 dark:text-white">{{ number_format($value) }}</div>
                </div>
                <span class="w-9 h-9 shrink-0 rounded-lg grid place-items-center bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300"><i class="fas fa-{{ $icon }} text-sm"></i></span>
            </div>
        @endforeach
    </div>

    <x-dash.card :title="__('Records copied from the existing system')">
        <div class="overflow-x-auto -mx-4">
            <table class="min-w-full divide-y divide-gray-100 dark:divide-gray-800">
                <thead><tr>
                    <th class="{{ $th }}">{{ __('Records') }}</th>
                    <th class="{{ $th }}">{{ __('Status') }}</th>
                    <th class="{{ $th }}">{{ __('Copied') }}</th>
                    <th class="{{ $th }}">{{ __('Last success') }}</th>
                    <th class="{{ $th }}">{{ __('Problem') }}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($resources as $row)
                        <tr wire:key="res-{{ $row['resource'] }}">
                            <td class="{{ $td }} font-medium">{{ \Illuminate\Support\Str::headline($row['resource']) }}</td>
                            <td class="{{ $td }}"><span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $badge($row['state']?->status) }}">{{ $row['state']?->status ?? __('never') }}</span></td>
                            <td class="{{ $td }}">{{ number_format($row['state']?->records ?? 0) }}</td>
                            <td class="{{ $td }} whitespace-nowrap">{{ $row['state']?->last_succeeded_at?->diffForHumans() ?? '—' }}</td>
                            <td class="{{ $td }} text-xs text-red-700 dark:text-red-400">{{ $row['state']?->error }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-dash.card>

    <x-dash.card :title="__('Postings to the existing system')">
        <div class="flex flex-wrap gap-2 mb-3">
            <select wire:model.live="status" class="form-field py-1.5 w-auto">
                <option value="">{{ __('All') }}</option>
                <option value="pending">{{ __('Waiting to send') }}</option>
                <option value="accepted">{{ __('Accepted') }}</option>
                <option value="rejected">{{ __('Refused') }}</option>
                <option value="failed">{{ __('Failed to send') }}</option>
                <option value="not_sent">{{ __('Not sent') }}</option>
            </select>
        </div>
        <div class="overflow-x-auto -mx-4">
            <table class="min-w-full divide-y divide-gray-100 dark:divide-gray-800">
                <thead><tr>
                    <th class="{{ $th }}">#</th>
                    <th class="{{ $th }}">{{ __('Posting') }}</th>
                    <th class="{{ $th }}">{{ __('Status') }}</th>
                    <th class="{{ $th }}">{{ __('Tries') }}</th>
                    <th class="{{ $th }}">{{ __('Their reference') }}</th>
                    <th class="{{ $th }}">{{ __('Problem') }}</th>
                    <th class="{{ $th }}"></th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($transactions as $tx)
                        <tr wire:key="tx-{{ $tx->id }}">
                            <td class="{{ $td }} text-gray-500">{{ $tx->id }}</td>
                            <td class="{{ $td }}">
                                <div class="font-medium">{{ \Illuminate\Support\Str::headline($tx->type) }}</div>
                                <div class="text-xs text-gray-500 font-mono">{{ $tx->path }} · {{ \Illuminate\Support\Str::limit($tx->natural_key, 24) }} · {{ $tx->created_at->format('d M H:i') }}</div>
                            </td>
                            <td class="{{ $td }}"><span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $badge($tx->status) }}">{{ \App\Models\OutboundTransaction::label($tx->status) }}</span></td>
                            <td class="{{ $td }}">{{ $tx->attempts }}</td>
                            <td class="{{ $td }} font-mono text-xs">{{ $tx->es_reference ?? '—' }}</td>
                            <td class="{{ $td }} text-xs text-red-700 dark:text-red-400">{{ $tx->last_error }}</td>
                            <td class="{{ $td }} text-right">
                                @if (in_array($tx->status, ['rejected', 'failed'], true))
                                    <button type="button" wire:click="retry({{ $tx->id }})" class="btn-secondary py-1 text-xs">{{ __('Retry') }}</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-6 text-center text-sm text-gray-500">{{ __('Nothing sent yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $transactions->links() }}</div>
    </x-dash.card>

    @if ($callErrors->isNotEmpty())
        <x-dash.card :title="__('Recent call errors')" :subtitle="__('Give the correlation id to their developer to trace a call')">
            <ul class="divide-y divide-gray-100 dark:divide-gray-800 text-sm -my-2">
                @foreach ($callErrors as $log)
                    <li wire:key="log-{{ $log->id }}" class="py-2">
                        <span class="font-mono text-xs">{{ $log->method }} {{ $log->path }}</span>
                        <span class="ml-2 px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800">{{ $log->status ?: __('no answer') }}</span>
                        <span class="ml-2 text-xs text-gray-500">{{ $log->created_at?->format('d M H:i') }} · {{ $log->correlation_id }}</span>
                        <div class="text-xs text-red-700 dark:text-red-400">{{ $log->error }}</div>
                    </li>
                @endforeach
            </ul>
        </x-dash.card>
    @endif
</div>
