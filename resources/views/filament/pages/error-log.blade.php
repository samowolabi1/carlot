<x-filament-panels::page>
    @php($logs = $this->logs())
    <x-filament::section>
        <div class="flex flex-col gap-1 text-sm">
            <p>
                Errors are written to <code class="break-all">{{ str_replace(base_path().'/', '', $logs['file']) }}</code>
                (LOG_CHANNEL={{ $logs['channel'] }}).
            </p>
            @if ($logs['writable'])
                <p class="text-gray-500 dark:text-gray-400">The site can write there. Newest first.</p>
            @else
                <p class="font-medium text-danger-600 dark:text-danger-400">
                    The site can't write that file, so errors go to PHP's own error_log instead. In File Manager set storage/logs to 755 and the
                    log file to 644 (owned by your cPanel user), or delete the file so it is made again.
                </p>
            @endif
        </div>
    </x-filament::section>

    <x-filament::section heading="Latest errors and warnings">
        @forelse ($logs['entries'] as $entry)
            <details class="border-b border-gray-100 py-2 last:border-0 dark:border-white/10">
                <summary class="flex cursor-pointer flex-wrap items-start gap-x-3 gap-y-1 text-sm">
                    <x-filament::badge :color="$entry['level'] === 'warning' ? 'warning' : 'danger'">{{ ucfirst($entry['level']) }}</x-filament::badge>
                    <span class="text-gray-500 dark:text-gray-400">{{ $entry['time'] }}</span>
                    <span class="w-full break-words [overflow-wrap:anywhere]">{{ $entry['message'] }}</span>
                </summary>
                @if ($entry['trace'] !== '')
                    <pre class="mt-2 overflow-x-auto rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ $entry['trace'] }}</pre>
                @endif
            </details>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">No errors or warnings in the latest log files.</p>
        @endforelse
    </x-filament::section>

    @foreach ($logs['others'] as $label => $text)
        <x-filament::section :heading="$label" collapsible collapsed>
            <pre class="overflow-x-auto rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ $text }}</pre>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
