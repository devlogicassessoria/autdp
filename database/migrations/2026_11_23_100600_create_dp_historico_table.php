<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dp.historico', function (Blueprint $t) {
            $t->id();
            $t->string('entidade', 40);   // registro, solicitacao, empresa, competencia, feriado
            $t->bigInteger('entidade_id');
            $t->string('acao', 40);       // status, responsavel, etapa, cadastro, abertura, fechamento...
            $t->jsonb('valor_anterior')->nullable();
            $t->jsonb('valor_novo')->nullable();
            $t->foreignId('usuario_id')->nullable()->index()->constrained('dp.usuarios');
            $t->timestampTz('ocorrido_em')->useCurrent();
        });
        DB::statement('CREATE INDEX historico_entidade_idx ON dp.historico (entidade, entidade_id, ocorrido_em DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('dp.historico');
    }
};
