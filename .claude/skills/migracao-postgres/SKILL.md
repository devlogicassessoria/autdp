---
name: migracao-postgres
description: Convenções para criar migrations Laravel no PostgreSQL do Logic DP (schemas dp e integracao, enums, CHECKs, views, índices parciais) e manter database/schema.sql em sincronia. Use em qualquer mudança de banco.
---

# Migrations no Logic DP

## Regras
- Uma migration por mudança lógica, nome descritivo: `2026_11_24_120000_add_canal_to_dp_solicitacoes.php`.
- **Nunca** editar migration já aplicada em qualquer ambiente. Corrigir sempre com uma nova.
- Tabelas sempre qualificadas com schema: `Schema::create('dp.registros', ...)`. No model: `protected $table = 'dp.registros';`.
- Enums do Postgres (`dp.status_atividade` etc.) via `DB::statement`. Para incluir valor: `ALTER TYPE dp.status_atividade ADD VALUE 'novo'` (fora de transação: `public $withinTransaction = false;`).
- CHECKs, triggers e views via `DB::statement` no `up()`, removidos no `down()`.
- Toda FK com índice. Listas de "em aberto" com índice parcial.
- Prazos como `date`; carimbos como `timestampTz`.
- Sem colunas para senha de portal, login de terceiros ou dado de saúde.

## Modelo

```php
return new class extends Migration {
    public function up(): void
    {
        Schema::table('dp.solicitacoes', function (Blueprint $t) {
            $t->string('canal', 40)->default('onvio');
        });
        DB::statement("CREATE INDEX solicitacoes_abertas_idx ON dp.solicitacoes (prazo) WHERE status NOT IN ('concluida','nao_aplicavel','suspensa')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS dp.solicitacoes_abertas_idx');
        Schema::table('dp.solicitacoes', fn (Blueprint $t) => $t->dropColumn('canal'));
    }
};
```

## Checklist de entrega
1. `php artisan migrate` e `php artisan migrate:rollback --step=1 && php artisan migrate` sem erro.
2. `database/schema.sql` atualizado com a mesma mudança.
3. `docs/modelo-dados.md` atualizado se mudou tabela, coluna ou significado.
4. Se tocar o schema `integracao`: atualizar `docs/integracao-onvio-n8n.md` e o fluxo do n8n (agente `integrador-n8n`).
5. `./vendor/bin/pest` passando.
