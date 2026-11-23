<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FINAIS = "('concluida', 'nao_aplicavel', 'suspensa')";

    public function up(): void
    {
        Schema::create('dp.competencias', function (Blueprint $t) {
            $t->id();
            $t->date('referencia')->unique();
            $t->rawColumn('status', 'dp.status_competencia')->default('aberta');
            $t->timestampTz('aberta_em')->useCurrent();
            $t->foreignId('aberta_por')->nullable()->index()->constrained('dp.usuarios');
            $t->timestampTz('fechada_em')->nullable();
            $t->foreignId('fechada_por')->nullable()->index()->constrained('dp.usuarios');
        });
        DB::statement('ALTER TABLE dp.competencias ADD CONSTRAINT competencias_referencia_dia_1_check CHECK (extract(day FROM referencia) = 1)');

        // Um registro por empresa × serviço × competência.
        Schema::create('dp.registros', function (Blueprint $t) {
            $t->id();
            $t->foreignId('competencia_id')->constrained('dp.competencias');
            $t->foreignId('empresa_id')->index()->constrained('dp.empresas');
            $t->string('servico_codigo', 10)->index();
            $t->foreign('servico_codigo')->references('codigo')->on('dp.servicos');
            $t->rawColumn('status', 'dp.status_atividade')->default('pendente');
            $t->date('prazo_base')->nullable();   // data pela regra, antes do ajuste de dia útil
            $t->date('prazo')->nullable();        // data efetiva (próximo dia útil)
            $t->foreignId('responsavel_id')->nullable()->constrained('dp.usuarios');
            $t->date('data_inicio')->nullable();
            $t->date('data_conclusao')->nullable();
            $t->boolean('entrega_confirmada')->default(false);
            $t->text('pendencias')->nullable();
            $t->text('observacoes')->nullable();
            $t->foreignId('atualizado_por')->nullable()->index()->constrained('dp.usuarios');
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
            $t->unique(['competencia_id', 'empresa_id', 'servico_codigo']);
        });
        DB::statement("ALTER TABLE dp.registros ADD CONSTRAINT registros_concluida_check CHECK (status <> 'concluida' OR (entrega_confirmada AND data_conclusao IS NOT NULL))");
        DB::statement("ALTER TABLE dp.registros ADD CONSTRAINT registros_aguardando_doc_check CHECK (status <> 'aguardando_documentacao' OR coalesce(trim(pendencias), '') <> '')");
        DB::statement('CREATE INDEX registros_competencia_servico_status_idx ON dp.registros (competencia_id, servico_codigo, status)');
        DB::statement('CREATE INDEX registros_responsavel_abertos_idx ON dp.registros (responsavel_id) WHERE status NOT IN '.self::FINAIS);
        DB::statement('CREATE INDEX registros_prazo_abertos_idx ON dp.registros (prazo) WHERE status NOT IN '.self::FINAIS);

        Schema::create('dp.registro_etapas', function (Blueprint $t) {
            $t->foreignId('registro_id')->constrained('dp.registros')->cascadeOnDelete();
            $t->foreignId('etapa_id')->index()->constrained('dp.servico_etapas');
            $t->boolean('concluida')->default(false);
            $t->timestampTz('concluida_em')->nullable();
            $t->foreignId('concluida_por')->nullable()->index()->constrained('dp.usuarios');
            $t->primary(['registro_id', 'etapa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dp.registro_etapas');
        Schema::dropIfExists('dp.registros');
        Schema::dropIfExists('dp.competencias');
    }
};
