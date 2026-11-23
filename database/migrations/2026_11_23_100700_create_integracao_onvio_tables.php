<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelas escritas pelo n8n (contrato em docs/integracao-onvio-n8n.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integracao.onvio_solicitacoes', function (Blueprint $t) {
            $t->string('onvio_id', 40)->primary();
            $t->string('tipo', 60);                 // Férias, Rescisão, Admissão / Cadastro, Afastamento...
            $t->string('subtipo', 80)->nullable();
            $t->string('titulo', 250)->nullable();
            $t->string('cliente_onvio', 200)->nullable();
            $t->string('cod_cliente', 80)->nullable(); // código único ou candidatos separados por "|"
            $t->boolean('cliente_ok')->default(false);
            $t->string('responsavel', 80)->nullable();
            $t->string('status', 40);               // Aguardando escritório, Nova movimentação, Concluída, Verificar
            $t->string('ultimo_evento', 20);        // cadastrada, tramite, concluida, outro
            $t->timestampTz('ultimo_evento_em');
            $t->timestampTz('aberta_em')->nullable();
            $t->text('link');
            $t->boolean('lida')->default(false);
            $t->bigInteger('lida_por')->nullable(); // preenchido pelo sistema DP
            $t->timestampTz('lida_em')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('integracao.onvio_eventos', function (Blueprint $t) {
            $t->id();
            $t->string('onvio_id', 40);
            $t->string('evento', 20);
            $t->string('tipo', 60)->nullable();
            $t->string('subtipo', 80)->nullable();
            $t->string('titulo', 250)->nullable();
            $t->string('cliente_onvio', 200)->nullable();
            $t->string('cod_cliente', 80)->nullable();
            $t->timestampTz('recebido_em');
            $t->string('assunto', 250)->nullable();
            $t->string('message_id', 250)->nullable()->unique(); // evita duplicar o mesmo e-mail
        });
        DB::statement('CREATE INDEX onvio_eventos_onvio_id_idx ON integracao.onvio_eventos (onvio_id, recebido_em DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('integracao.onvio_eventos');
        Schema::dropIfExists('integracao.onvio_solicitacoes');
    }
};
