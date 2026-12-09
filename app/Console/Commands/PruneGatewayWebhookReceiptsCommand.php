<?php

namespace App\Console\Commands;

use App\Support\GatewayWebhookEventDedup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PruneGatewayWebhookReceiptsCommand extends Command
{
    protected $signature = 'gateway-webhooks:prune-receipts
                            {--days=90 : Manter receipts concluídos dos últimos N dias}';

    protected $description = 'Remove receipts de deduplicação financeira já concluídos e antigos';

    public function handle(): int
    {
        if (! Schema::hasTable('gateway_webhook_event_receipts')) {
            $this->info('Tabela gateway_webhook_event_receipts inexistente.');

            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $deleted = GatewayWebhookEventDedup::pruneCompleted($days);
        $this->info("Removidos {$deleted} receipt(s) concluídos com mais de {$days} dia(s).");

        return self::SUCCESS;
    }
}
