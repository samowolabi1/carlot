<?php

namespace App\Console\Commands;

use App\Domain\System\Actions\ClearDemoData;
use App\Domain\System\Actions\LoadDemoData;
use Illuminate\Console\Command;

/** Load or clear the demo data from a terminal; without one, use /admin → System → Demo data (or the storage/app flag files). */
class DemoDataCommand extends Command
{
    protected $signature = 'lotlink:demo-data {action : load or clear} {--force : clear without asking}';

    protected $description = 'Load the demo sellers, cars, buyers and lenders, or clear them all';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['load', 'clear'], true)) {
            $this->error('Use "load" or "clear".');

            return self::INVALID;
        }

        if ($action === 'clear' && ! $this->option('force') && ! $this->confirm('Remove the demo sellers, their cars, the demo lenders and the demo accounts?')) {
            return self::SUCCESS;
        }

        $lines = $action === 'load' ? app(LoadDemoData::class)->run() : app(ClearDemoData::class)->run();
        foreach ($lines as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
