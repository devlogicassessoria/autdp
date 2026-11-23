<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 5 — usuários reais: senha provisória (definida pelo comando dp:usuario ou pelo seeder do gerente)
 * obriga a troca no primeiro acesso.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE dp.usuarios ADD COLUMN deve_trocar_senha boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE dp.usuarios DROP COLUMN IF EXISTS deve_trocar_senha');
    }
};
