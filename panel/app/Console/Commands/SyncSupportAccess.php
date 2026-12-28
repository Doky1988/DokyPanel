<?php

namespace App\Console\Commands;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Support\SupportAudit;
use Illuminate\Console\Command;

class SyncSupportAccess extends Command
{
    protected $signature = 'dokypanel:support-sync';

    protected $description = 'Record temporary support access expiry and automatic closure events in the audit log';

    public function handle(AgentClient $agent): int
    {
        try {
            $status = $agent->supportStatus();
        } catch (AgentException $e) {
            $this->warn('Agent unavailable: '.$e->getMessage());

            return self::SUCCESS;
        }

        SupportAudit::syncLastEnded($status);

        return self::SUCCESS;
    }
}
