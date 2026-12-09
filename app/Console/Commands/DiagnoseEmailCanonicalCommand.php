<?php

namespace App\Console\Commands;

use App\Support\NormalizedEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Diagnóstico seguro de colisões canônicas (sem expor e-mail completo).
 */
class DiagnoseEmailCanonicalCommand extends Command
{
    protected $signature = 'email-canonical:diagnose {--json : Saída JSON}';

    protected $description = 'Lista grupos de colisão de e-mail canônico (fingerprints apenas)';

    public function handle(): int
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'email')) {
            $this->error('Tabela users/email indisponível.');

            return self::FAILURE;
        }

        $select = ['id', 'email'];
        $hasCanonical = Schema::hasColumn('users', 'email_canonical');
        if ($hasCanonical) {
            $select[] = 'email_canonical';
            $select[] = 'email_canonical_conflict';
        }

        $groups = [];
        DB::table('users')->select($select)
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$groups, $hasCanonical): void {
                foreach ($rows as $row) {
                    $canonical = NormalizedEmail::canonicalForUniqueness((string) $row->email);
                    if ($canonical === '') {
                        continue;
                    }
                    $fp = NormalizedEmail::fingerprint($canonical);
                    $groups[$fp] ??= [
                        'canonical_fingerprint' => $fp,
                        'user_ids' => [],
                        'conflict_flags' => 0,
                        'with_canonical' => 0,
                    ];
                    $groups[$fp]['user_ids'][] = (int) $row->id;
                    if ($hasCanonical && ! empty($row->email_canonical_conflict)) {
                        $groups[$fp]['conflict_flags']++;
                    }
                    if ($hasCanonical && ! empty($row->email_canonical)) {
                        $groups[$fp]['with_canonical']++;
                    }
                }
            });

        $collisions = array_values(array_filter(
            $groups,
            static fn (array $g): bool => count($g['user_ids']) > 1
        ));

        $payload = [
            'collision_groups' => count($collisions),
            'users_in_collision' => array_sum(array_map(static fn ($g) => count($g['user_ids']), $collisions)),
            'groups' => array_map(static function (array $g): array {
                return [
                    'canonical_fingerprint' => $g['canonical_fingerprint'],
                    'count' => count($g['user_ids']),
                    'user_ids' => $g['user_ids'],
                    'conflict_flags' => $g['conflict_flags'],
                    'with_canonical' => $g['with_canonical'],
                ];
            }, $collisions),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info('Grupos de colisão: '.$payload['collision_groups']);
            $this->info('Usuários envolvidos: '.$payload['users_in_collision']);
            foreach ($payload['groups'] as $g) {
                $this->line(sprintf(
                    '- fp=%s count=%d ids=[%s] conflicts=%d canonical_set=%d',
                    $g['canonical_fingerprint'],
                    $g['count'],
                    implode(',', $g['user_ids']),
                    $g['conflict_flags'],
                    $g['with_canonical']
                ));
            }
        }

        return self::SUCCESS;
    }
}
