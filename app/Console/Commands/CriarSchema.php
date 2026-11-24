<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cria o schema do sistema (DB_SCHEMA, padrão logic_dp) no banco configurado, antes das migrations.
 * O banco pode ser compartilhado com outros projetos (projetosdev): nada fora deste schema é tocado.
 */
class CriarSchema extends Command
{
    protected $signature = 'dp:criar-schema';

    protected $description = 'Cria o schema do Logic DP (DB_SCHEMA) no banco, se ainda não existir';

    public function handle(): int
    {
        $schema = trim(explode(',', (string) config('database.connections.pgsql.search_path'))[0]);
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $schema)) {
            $this->error("Schema inválido em DB_SCHEMA: {$schema}");

            return self::FAILURE;
        }
        $existe = DB::selectOne('SELECT 1 AS ok FROM pg_namespace WHERE nspname = ?', [$schema]);
        if ($existe) {
            $this->line("Schema {$schema} já existe no banco ".DB::getDatabaseName().'.');

            return self::SUCCESS;
        }
        DB::statement("CREATE SCHEMA \"{$schema}\"");
        $this->info("Schema {$schema} criado no banco ".DB::getDatabaseName().'.');

        return self::SUCCESS;
    }
}
