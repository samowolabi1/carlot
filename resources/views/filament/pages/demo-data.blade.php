<x-filament-panels::page>
    @php($status = $this->status())
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Demo sellers, cars, buyers and lenders show the site off before the real sellers join. Clear them all here when you're ready:
        only the demo records go, real sellers, buyers and lenders are never touched.
    </p>

    <x-filament::section heading="What's here now">
        @if ($status['loading'])
            <p class="text-sm"><x-filament::badge color="warning">Loading</x-filament::badge> The cron job is loading the demo data. Refresh in a few minutes.</p>
        @elseif ($status['present'])
            <ul class="grid gap-1 text-sm">
                <li><strong>{{ $status['sellers'] }}</strong> demo sellers with <strong>{{ $status['cars'] }}</strong> cars</li>
                <li><strong>{{ $status['lenders'] }}</strong> demo lenders</li>
                <li><strong>{{ $status['accounts'] }}</strong> demo accounts (sellers, buyers, lender staff, inspector)</li>
            </ul>
        @else
            <p class="text-sm text-gray-600 dark:text-gray-400">No demo data. Use <strong>Load demo data</strong> above to add it.</p>
        @endif
    </x-filament::section>

    @if ($status['present'] && $status['last'])
        <x-filament::section heading="Demo accounts" :description="'Loaded '.\Illuminate\Support\Carbon::parse($status['last']['at'])->diffForHumans()">
            <ul class="grid gap-1 text-sm" style="overflow-wrap: anywhere">
                @foreach ($status['last']['lines'] as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <p class="text-sm text-gray-500 dark:text-gray-400">
        Without this page: an empty file <code>storage/app/load-demo-data</code> loads the demo and <code>storage/app/clear-demo-data</code> clears it
        (the cron job does it within a minute; see <code>storage/logs/auto-update.log</code>). With a terminal: <code>php artisan lotlink:demo-data load|clear</code>.
    </p>
</x-filament-panels::page>
