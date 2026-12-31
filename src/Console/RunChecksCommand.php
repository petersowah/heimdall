<?php

namespace PeterSowah\Heimdall\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use PeterSowah\Heimdall\Heimdall;
use PeterSowah\Heimdall\Models\Domain;

class RunChecksCommand extends Command
{
    protected $signature = 'heimdall:check {--force : Check every active domain, ignoring intervals}';

    protected $description = 'Dispatch Heimdall checks for domains that are due';

    public function handle(): int
    {
        $now = now();
        $force = (bool) $this->option('force');
        $expiryHours = max(1, (int) config('heimdall.expiry_check_hours', 6));
        $dispatched = 0;

        Domain::query()
            ->where('is_active', true)
            ->when(! $force, function (Builder $query) use ($now, $expiryHours) {
                $query->where(function (Builder $query) use ($now, $expiryHours) {
                    $query->whereNull('last_checked_at')
                        ->orWhereNull('last_expiry_checked_at')
                        ->orWhere('last_expiry_checked_at', '<=', $now->copy()->subHours($expiryHours))
                        ->orWhere('last_checked_at', '<=', $now->copy()->subMinute()->addSeconds(5));
                });
            })
            ->chunkById(100, function ($domains) use ($now, $force, $expiryHours, &$dispatched) {
                foreach ($domains as $domain) {
                    $frequentDue = $force || $domain->isDueForCheck($now);
                    $expiryDue = $force || $domain->isDueForExpiryCheck($now, $expiryHours);

                    if (! $frequentDue && ! $expiryDue) {
                        continue;
                    }

                    Heimdall::dispatchChecks($domain, frequent: $frequentDue, expiry: $expiryDue);
                    $dispatched++;
                }
            });

        $this->components->info("Dispatched checks for {$dispatched} domain(s).");

        return self::SUCCESS;
    }
}
