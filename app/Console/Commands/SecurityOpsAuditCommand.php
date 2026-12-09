<?php

namespace App\Console\Commands;

use App\Support\SecurityOpsAudit;
use Illuminate\Console\Command;

/**
 * P2.6 / R2-34 — mapa antiabuso + defaults seguros (somente leitura).
 */
class SecurityOpsAuditCommand extends Command
{
    protected $signature = 'security:ops-audit {--json : Saída JSON}';

    protected $description = 'Inventário operacional de antiabuso e defaults seguros (não altera ambiente)';

    public function handle(): int
    {
        $report = SecurityOpsAudit::report();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('VERSION: '.($report['version'] !== '' ? $report['version'] : '(desconhecida)'));
        $this->newLine();
        $this->info('=== Antiabuso (R2-34) ===');
        foreach ($report['antiabuse'] as $row) {
            $mark = $row['status'] === 'registered' ? 'OK' : 'MISSING';
            $this->line(sprintf('[%s] %s → %s (%s)', $mark, $row['surface'], $row['limiter'], $row['notes']));
        }

        $this->newLine();
        $this->info('=== Defaults seguros ===');
        foreach ($report['defaults'] as $d) {
            $mark = $d['ok'] ? 'OK' : 'WARN';
            $this->line(sprintf('[%s] %s — %s [%s] %s', $mark, $d['id'], $d['check'], $d['responsibility'], $d['detail']));
        }

        $this->newLine();
        $ts = $report['turnstile'];
        $this->info('=== Turnstile ===');
        $this->line(sprintf(
            'keys=%s login=%s registration=%s checkout=%s',
            $ts['keys_configured'] ? 'yes' : 'no',
            $ts['login'] ? 'on' : 'off',
            $ts['registration'] ? 'on' : 'off',
            $ts['checkout'] ? 'on' : 'off'
        ));
        if (! $ts['keys_configured'] || ! $ts['login'] || ! $ts['registration']) {
            $this->warn('Runbook: security/auditoria-seguranca/75-runbook-turnstile-antiabuso.md');
        }

        $ec = $report['email_canonical'];
        $this->newLine();
        $this->info('=== E-mail canônico (P2.5) ===');
        if (! $ec['column']) {
            $this->warn('Coluna ausente — migration P2.5 pendente neste ambiente.');
        } else {
            $this->line('conflicts='.$ec['conflicts']);
            if ((int) $ec['conflicts'] > 0) {
                $this->warn('Unicidade integral pendente — rode email-canonical:diagnose e resolva com auditoria.');
            }
        }

        $this->newLine();
        $this->info(sprintf(
            'Resumo: antiabuso=%d defaults_ok=%d defaults_warn=%d',
            $report['summary']['antiabuse_surfaces'],
            $report['summary']['defaults_ok'],
            $report['summary']['defaults_warn']
        ));

        return self::SUCCESS;
    }
}
