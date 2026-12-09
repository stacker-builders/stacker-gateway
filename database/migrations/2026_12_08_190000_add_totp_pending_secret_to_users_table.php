<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3 — Segredo TOTP pendente separado do ativo.
 *
 * Justificativa: beginEnrollment não pode sobrescrever/desativar o TOTP ativo.
 * Sem coluna dedicada, enrollment concorrente e abandono deixam a conta sem 2FA.
 * Aplicar apenas em ambientes autorizados / testes isolados (não no DB operacional
 * sem autorização explícita de deploy).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'totp_pending_secret')) {
                $table->text('totp_pending_secret')->nullable()->after('totp_secret');
            }
            if (! Schema::hasColumn('users', 'totp_pending_started_at')) {
                $table->timestamp('totp_pending_started_at')->nullable()->after('totp_pending_secret');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'totp_pending_started_at')) {
                $table->dropColumn('totp_pending_started_at');
            }
            if (Schema::hasColumn('users', 'totp_pending_secret')) {
                $table->dropColumn('totp_pending_secret');
            }
        });
    }
};
