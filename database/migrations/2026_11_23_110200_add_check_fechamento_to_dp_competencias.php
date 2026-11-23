<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Competência fechada sempre tem quem e quando fechou; aberta não tem.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE dp.competencias ADD CONSTRAINT competencias_fechamento_check CHECK ((status = 'fechada') = (fechada_em IS NOT NULL AND fechada_por IS NOT NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE dp.competencias DROP CONSTRAINT IF EXISTS competencias_fechamento_check');
    }
};
