<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0.4 — Contador de reservas atômicas de cupom (NEW-10).
 *
 * Justificativa: used_count só incrementava no completed; N pedidos pendentes
 * podiam aplicar o mesmo max_uses. reserved_count + lockForUpdate limita usos
 * em voo sem rejeitar pagamento tardio de reserva já concedida.
 *
 * Compatibilidade: default 0; pedidos pendentes existentes NÃO entram em
 * reserved_count (não esgotam cupons retroativamente). Novos checkouts passam
 * a reservar. Liberação: cancel/reject + TTL de reservas órfãs.
 *
 * Aplicar só em ambientes autorizados / testes isolados (não no DB operacional
 * sem autorização explícita de deploy).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('coupons')) {
            return;
        }

        Schema::table('coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('coupons', 'reserved_count')) {
                $table->unsignedInteger('reserved_count')->default(0)->after('used_count');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('coupons')) {
            return;
        }

        Schema::table('coupons', function (Blueprint $table) {
            if (Schema::hasColumn('coupons', 'reserved_count')) {
                $table->dropColumn('reserved_count');
            }
        });
    }
};
