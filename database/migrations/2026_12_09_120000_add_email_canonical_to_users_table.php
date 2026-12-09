<?php

use App\Support\NormalizedEmail;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * P2.5 — persiste e-mail canônico (P1.4) com unicidade SQL.
 * Colisões preexistentes: menor id mantém canônico; demais ficam NULL + conflict=true (sem merge).
 */
return new class extends Migration
{
    private const BATCH = 500;

    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'email')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'email_canonical')) {
                $table->string('email_canonical', 255)->nullable()->after('email');
            }
            if (! Schema::hasColumn('users', 'email_canonical_conflict')) {
                $table->boolean('email_canonical_conflict')->default(false)->after('email_canonical');
            }
        });

        $this->backfill();

        if (! $this->uniqueIndexExists()) {
            Schema::table('users', function (Blueprint $table) {
                $table->unique('email_canonical', 'users_email_canonical_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if ($this->uniqueIndexExists()) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique('users_email_canonical_unique');
            });
        }

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'email_canonical_conflict')) {
                $table->dropColumn('email_canonical_conflict');
            }
            if (Schema::hasColumn('users', 'email_canonical')) {
                $table->dropColumn('email_canonical');
            }
        });
    }

    private function backfill(): void
    {
        $seen = [];
        $lastId = 0;

        do {
            $rows = DB::table('users')
                ->select(['id', 'email'])
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                $canonical = NormalizedEmail::canonicalForUniqueness((string) $row->email);
                if ($canonical === '') {
                    DB::table('users')->where('id', $row->id)->update([
                        'email_canonical' => null,
                        'email_canonical_conflict' => false,
                    ]);

                    continue;
                }

                if (isset($seen[$canonical])) {
                    DB::table('users')->where('id', $row->id)->update([
                        'email_canonical' => null,
                        'email_canonical_conflict' => true,
                    ]);
                    Log::warning('email_canonical backfill: collision reserved for admin review', [
                        'user_id' => (int) $row->id,
                        'kept_user_id' => $seen[$canonical],
                        'email_fingerprint' => NormalizedEmail::fingerprint((string) $row->email),
                        'canonical_fingerprint' => NormalizedEmail::fingerprint($canonical),
                    ]);

                    continue;
                }

                // Já pode existir no lote anterior / DB (reexecução).
                $holder = DB::table('users')
                    ->where('email_canonical', $canonical)
                    ->where('id', '!=', $row->id)
                    ->orderBy('id')
                    ->value('id');

                if ($holder !== null) {
                    DB::table('users')->where('id', $row->id)->update([
                        'email_canonical' => null,
                        'email_canonical_conflict' => true,
                    ]);
                    $seen[$canonical] = (int) $holder;
                    Log::warning('email_canonical backfill: collision reserved for admin review', [
                        'user_id' => (int) $row->id,
                        'kept_user_id' => (int) $holder,
                        'email_fingerprint' => NormalizedEmail::fingerprint((string) $row->email),
                        'canonical_fingerprint' => NormalizedEmail::fingerprint($canonical),
                    ]);

                    continue;
                }

                DB::table('users')->where('id', $row->id)->update([
                    'email_canonical' => $canonical,
                    'email_canonical_conflict' => false,
                ]);
                $seen[$canonical] = (int) $row->id;
            }
        } while ($rows->count() === self::BATCH);
    }

    private function uniqueIndexExists(): bool
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'pgsql') {
            $row = DB::selectOne(
                "SELECT 1 AS ok FROM pg_indexes WHERE schemaname = ANY (current_schemas(false)) AND indexname = 'users_email_canonical_unique'"
            );

            return $row !== null;
        }

        if ($driver === 'sqlite') {
            $row = DB::selectOne(
                "SELECT 1 AS ok FROM sqlite_master WHERE type = 'index' AND name = 'users_email_canonical_unique'"
            );

            return $row !== null;
        }

        try {
            $indexes = DB::select('SHOW INDEX FROM users WHERE Key_name = ?', ['users_email_canonical_unique']);

            return $indexes !== [];
        } catch (\Throwable) {
            return false;
        }
    }
};
