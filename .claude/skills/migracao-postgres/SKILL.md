---
name: migracao-postgres
description: Convenções para criar migrations Laravel no PostgreSQL do Logic DP (schema único logic_dp no banco compartilhado projetosdev, enums, CHECKs, views, índices parciais) e manter database/schema.sql em sincronia. Use em qualquer mudança de banco.
---

# Migrations no Logic DP

## Regras
- Uma migration por mudança lógica, nome descritivo: `2026_11_24_120000_add_canal_to_dp_solicitacoes.php`.
- **Nunca** editar migration já aplicada em qualquer ambiente. Corrigir sempre com uma nova.
- **Sem schema no nome**: `Schema::create('registros', ...)`, `protected $table = 'registros';`, SQL cru com `registros`. O schema vem da conexão (`DB_SCHEMA`: logic_dp; testes: logic_dp_test). Qualificar com `logic_dp.` quebraria os testes e o isolamento.
- Funções plpgsql: fixar o search_path depois de criar: `DO $$ BEGIN EXECUTE format('ALTER FUNCTION f() SET search_path = %I, pg_temp', current_schema()); END $$;` (obrigatório em SECURITY DEFINER). GRANTs em schema também com `format(..., current_schema())`.
- O banco é compartilhado: nunca criar nada fora do schema da conexão, nunca `DROP SCHEMA`, nunca mexer em `public` nem nos schemas de outros projetos.
- Enums do Postgres (`status_atividade` etc.) via `DB::statement`. Para incluir valor: `ALTER TYPE status_atividade ADD VALUE 'novo'` (fora de transação: `public $withinTransaction = false;`).
- CHECKs, triggers e views via `DB::statement` no `up()`, removidos no `down()`.
- Toda FK com índice. Listas de "em aberto" com índice parcial.
- Prazos como `date`; carimbos como `timestampTz`.
- Sem colunas para senha de portal, login de terceiros ou dado de saúde.

## Modelo

```php
return new class extends Migration {
    public function up(): void
    {
        Schema::table('solicitacoes', function (Blueprint $t) {
            $t->string('canal', 40)->default('onvio');
        });
        DB::statement("CREATE INDEX solicitacoes_abertas_idx ON solicitacoes (prazo) WHERE status NOT IN ('concluida','nao_aplicavel','suspensa')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS solicitacoes_abertas_idx');
        Schema::table('solicitacoes', fn (Blueprint $t) => $t->dropColumn('canal'));
    }
};
```

## Checklist de entrega
1. `php artisan migrate` e `php artisan migrate:rollback --step=1 && php artisan migrate` sem erro.
2. `database/schema.sql` atualizado com a mesma mudança.
3. `docs/modelo-dados.md` atualizado se mudou tabela, coluna ou significado.
4. Se tocar as tabelas da integração (`onvio_*`) ou a função `registrar_evento_onvio`: atualizar `docs/integracao-onvio-n8n.md` e o fluxo do n8n (agente `integrador-n8n`).
5. `./vendor/bin/pest` passando.
