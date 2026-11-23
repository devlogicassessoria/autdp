<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dp.solicitacoes', function (Blueprint $t) {
            $t->id();
            $t->rawColumn('tipo', 'dp.tipo_solicitacao');
            $t->foreignId('empresa_id')->nullable()->index()->constrained('dp.empresas'); // null enquanto "cliente a confirmar"
            $t->string('funcionario_nome', 150)->nullable();
            $t->string('titulo', 250)->nullable();
            $t->string('canal', 40);                          // onvio, email, digisac, outro
            $t->date('recebida_em');
            $t->boolean('documentacao_completa')->default(true);
            $t->date('documentacao_completa_em')->nullable();
            $t->text('documentacao_pendente')->nullable();
            $t->date('prazo')->nullable();                    // null enquanto documentação incompleta
            $t->foreignId('responsavel_id')->nullable()->index()->constrained('dp.usuarios');
            $t->rawColumn('status', 'dp.status_atividade')->default('pendente');
            $t->boolean('entrega_confirmada')->default(false);
            $t->date('concluida_em')->nullable();
            $t->string('onvio_id', 40)->nullable()->unique(); // vínculo com integracao.onvio_solicitacoes
            $t->text('observacoes')->nullable();
            $t->foreignId('criada_por')->nullable()->index()->constrained('dp.usuarios');
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
        });
        DB::statement("ALTER TABLE dp.solicitacoes ADD CONSTRAINT solicitacoes_concluida_check CHECK (status <> 'concluida' OR (entrega_confirmada AND concluida_em IS NOT NULL))");
        DB::statement("ALTER TABLE dp.solicitacoes ADD CONSTRAINT solicitacoes_aguardando_doc_check CHECK (status <> 'aguardando_documentacao' OR coalesce(trim(documentacao_pendente), '') <> '')");
        DB::statement('ALTER TABLE dp.solicitacoes ADD CONSTRAINT solicitacoes_sem_prazo_doc_incompleta_check CHECK (documentacao_completa OR documentacao_completa_em IS NOT NULL OR prazo IS NULL)');
        DB::statement('CREATE INDEX solicitacoes_status_prazo_idx ON dp.solicitacoes (status, prazo)');

        Schema::create('dp.solicitacao_etapas', function (Blueprint $t) {
            $t->foreignId('solicitacao_id')->constrained('dp.solicitacoes')->cascadeOnDelete();
            $t->smallInteger('ordem');
            $t->string('descricao', 120);
            $t->boolean('concluida')->default(false);
            $t->timestampTz('concluida_em')->nullable();
            $t->foreignId('concluida_por')->nullable()->index()->constrained('dp.usuarios');
            $t->primary(['solicitacao_id', 'ordem']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dp.solicitacao_etapas');
        Schema::dropIfExists('dp.solicitacoes');
    }
};
