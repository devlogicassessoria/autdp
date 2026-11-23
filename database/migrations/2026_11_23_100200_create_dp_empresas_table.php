<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dp.empresas', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 20)->unique();             // código Domínio; domésticas usam D01..Dnn
            $t->boolean('codigo_dominio')->default(true);   // false para domésticas (processo no eSocial)
            $t->string('razao_social', 200);
            $t->string('documento', 14)->nullable();        // CNPJ ou CPF, só dígitos
            $t->string('grupo', 80)->nullable();
            $t->integer('qtd_funcionarios')->nullable();
            $t->rawColumn('tipo_folha', 'dp.tipo_folha');
            $t->foreignId('analista_id')->nullable()->index()->constrained('dp.usuarios');
            $t->foreignId('resp_rescisao_id')->nullable()->index()->constrained('dp.usuarios');
            $t->string('terceirizado', 80)->nullable();
            $t->string('canal_recebimento', 60)->nullable(); // Onvio, Digisac, e-mail
            $t->string('canal_envio', 60)->nullable();       // Onvio/Acessórias, Digisac
            $t->text('observacao_fixa')->nullable();
            $t->text('revisar')->nullable();                 // motivo; vazio = conferido
            $t->date('inicio_competencia');                  // 1º dia do mês
            $t->date('saida_competencia')->nullable();
            $t->boolean('ativo')->default(true);
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE dp.empresas ADD CONSTRAINT empresas_inicio_dia_1_check CHECK (extract(day FROM inicio_competencia) = 1)');
        DB::statement('ALTER TABLE dp.empresas ADD CONSTRAINT empresas_saida_dia_1_check CHECK (saida_competencia IS NULL OR extract(day FROM saida_competencia) = 1)');
        DB::statement('ALTER TABLE dp.empresas ADD CONSTRAINT empresas_saida_apos_inicio_check CHECK (saida_competencia IS NULL OR saida_competencia >= inicio_competencia)');
        DB::statement('CREATE INDEX empresas_tipo_folha_ativas_idx ON dp.empresas (tipo_folha) WHERE ativo');
    }

    public function down(): void
    {
        Schema::dropIfExists('dp.empresas');
    }
};
