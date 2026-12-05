<?php

namespace App\Console\Commands;

use App\Http\Services\SystemUserMetaService;
use Illuminate\Console\Command;
use Throwable;

class SyncSystemUserMetaAccounts extends Command
{
    protected $signature = 'social-studio:sync-system-user';

    protected $description = 'Discover, verify, and sync TST Meta Business System User Facebook Page and Instagram assets';

    public function handle(SystemUserMetaService $service): int
    {
        try {
            $result = $service->syncAccounts(null);
            $count = $result['accounts']->count();
            $this->info("Synced and verified {$count} Meta System User account(s).");

            foreach ($result['accounts'] as $acc) {
                $this->line(" - [{$acc->platform}] {$acc->account_name} ({$acc->masked_external_id})");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('System User sync failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
