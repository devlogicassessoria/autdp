<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo: serviços, etapas, exceções por empresa e feriados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dp.servicos', function (Blueprint $t) {
            $t->string('codigo', 10)->primary();     // folha, fgts, inss, dctf, d13a, f13a, d13b, i13b, f13b
            $t->string('nome', 120);
            $t->string('nome_curto', 30);
            $t->smallInteger('mes_competencia')->nullable(); // null = mensal
            $t->jsonb('regra_prazo');                // interpretada por App\Domain\Prazos
            $t->smallInteger('ordem');
            $t->rawColumn('tipos_aplicaveis', 'dp.tipo_folha[]');
        });
        DB::statement('ALTER TABLE dp.servicos ADD CONSTRAINT servicos_mes_competencia_check CHECK (mes_competencia BETWEEN 1 AND 12)');

        Schema::create('dp.servico_etapas', function (Blueprint $t) {
            $t->id();
            $t->string('servico_codigo', 10);
            $t->foreign('servico_codigo')->references('codigo')->on('dp.servicos');
            $t->rawColumn('tipo_folha', 'dp.tipo_folha')->nullable(); // null = vale para todos
            $t->smallInteger('ordem');
            $t->string('descricao', 120);
            $t->boolean('indica_entrega')->default(false); // "Enviada ao cliente" / "Transmitida"
        });
        // NULLS NOT DISTINCT: etapas gerais (tipo_folha nulo) também não podem se repetir.
        DB::statement('ALTER TABLE dp.servico_etapas ADD CONSTRAINT servico_etapas_unica UNIQUE NULLS NOT DISTINCT (servico_codigo, tipo_folha, ordem)');

        Schema::create('dp.empresa_servico_excecoes', function (Blueprint $t) {
            $t->foreignId('empresa_id')->constrained('dp.empresas');
            $t->string('servico_codigo', 10)->index();
            $t->foreign('servico_codigo')->references('codigo')->on('dp.servicos');
            $t->text('motivo')->nullable();
            $t->primary(['empresa_id', 'servico_codigo']);
        });

        Schema::create('dp.feriados', function (Blueprint $t) {
            $t->date('data')->primary();
            $t->string('descricao', 80);
            $t->string('abrangencia', 20)->default('nacional'); // nacional, estadual, municipal, ponto_facultativo
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dp.feriados');
        Schema::dropIfExists('dp.empresa_servico_excecoes');
        Schema::dropIfExists('dp.servico_etapas');
        Schema::dropIfExists('dp.servicos');
    }
};
