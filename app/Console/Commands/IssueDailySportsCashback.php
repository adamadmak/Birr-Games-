<?php

namespace App\Console\Commands;

use App\Models\SportCashbackClaim;
use App\Services\SportsCashbackService;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class IssueDailySportsCashback extends Command
{
    protected $signature = 'sports:issue-cashback
        {--date= : Closed calendar date YYYY-MM-DD to issue cashback for (defaults to yesterday)}';

    protected $description = 'Calculate and credit Daily Sports Cashback (default 10% net loss) to all eligible players';

    public function handle(SportsCashbackService $service): int
    {
        if (! $service->hasSchema()) {
            $this->warn('sport_cashback_claims table does not exist yet. Run migrations first.');

            return self::SUCCESS;
        }

        $cfg = $service->config();
        if (! $cfg['enabled']) {
            $this->info('Daily Sports Cashback is currently disabled in platform settings.');

            return self::SUCCESS;
        }

        $dateOpt = trim((string) $this->option('date'));
        try {
            $targetDate = $dateOpt !== '' ? Carbon::createFromFormat('Y-m-d', $dateOpt)->startOfDay() : now()->subDay()->startOfDay();
        } catch (\Throwable) {
            $this->error('Invalid --date format. Use YYYY-MM-DD.');

            return self::FAILURE;
        }

        try {
            $result = $service->issueBatchForDate($targetDate, SportCashbackClaim::SOURCE_SCHEDULED, null);
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?: 'Cannot issue sports cashback for that date.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Daily Sports Cashback [%s]: issued to %d player(s), total %s (skipped: %d).',
            $result['period_date'],
            $result['issued_count'],
            Money::format($result['total_paid'], 2),
            $result['skipped_count'],
        ));

        return self::SUCCESS;
    }
}
