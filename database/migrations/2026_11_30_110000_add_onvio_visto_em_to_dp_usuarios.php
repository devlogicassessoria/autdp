<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sino do Onvio por usuário: até que instante a pessoa já viu os avisos (abrir a tela do Onvio ou clicar no sino).
 * O número do sino conta só os avisos com evento depois disso. Quem já existe começa "em dia" (now()) para não
 * aparecer a carteira inteira no primeiro acesso; usuário novo (null) começa no primeiro acesso (NotificacoesOnvio).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE usuarios ADD COLUMN onvio_visto_em timestamptz');
        DB::statement('UPDATE usuarios SET onvio_visto_em = now()');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE usuarios DROP COLUMN IF EXISTS onvio_visto_em');
    }
};
