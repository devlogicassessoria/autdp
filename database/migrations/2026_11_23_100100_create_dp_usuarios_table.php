<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dp.usuarios', function (Blueprint $t) {
            $t->id();
            $t->string('nome', 120);
            $t->string('email', 180)->unique();
            $t->rawColumn('papel', 'dp.papel_usuario')->default('colaborador');
            $t->boolean('analista')->default(true); // aparece nas listas de responsável
            $t->boolean('ativo')->default(true);
            $t->string('password', 255);
            $t->string('remember_token', 100)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dp.usuarios');
    }
};
