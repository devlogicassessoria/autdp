<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Confere se a instalação está pronta (validação local e servidor). Não mostra segredos.
 * Saída: lista de verificações com OK / ATENÇÃO / ERRO; código 1 se houver ERRO.
 */
class VerificarInstalacao extends Command
{
    protected $signature = 'dp:verificar-instalacao {--producao : Exige as configurações de produção (APP_DEBUG=false, https, cookie seguro, backup)}';

    protected $description = 'Confere banco, migrations, cargas, gerente, feriados, permissões, configuração de produção e backup';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $linhas = [];

    public function handle(): int
    {
        // O Artisan reaproveita a instância do comando no mesmo processo: zera a cada execução.
        $this->linhas = [];
        $producao = (bool) $this->option('producao') || app()->environment('production');

        $this->checar('APP_KEY definida', fn () => config('app.key') ? ['OK', ''] : ['ERRO', 'rode php artisan key:generate']);
        $this->checar('Fuso America/Sao_Paulo', fn () => config('app.timezone') === 'America/Sao_Paulo'
            ? ['OK', ''] : ['ERRO', 'config app.timezone = '.config('app.timezone')]);

        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $this->linhas[] = ['Conexão com o Postgres', 'ERRO', 'verifique DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME'];

            return $this->fim();
        }
        $this->checar('Conexão com o Postgres', fn () => ['OK', DB::selectOne('SHOW server_version')->server_version]);
        $this->checar('Fuso da conexão', fn () => ($tz = DB::selectOne('SHOW TimeZone')->TimeZone) === 'America/Sao_Paulo'
            ? ['OK', ''] : ['ERRO', "TimeZone = {$tz} (o 'em atraso' depende disso)"]);

        $this->checar('Migrations aplicadas', function () {
            $arquivos = collect(glob(database_path('migrations/*.php')))->map(fn ($f) => basename($f, '.php'));
            $faltam = $arquivos->diff(DB::table('migrations')->pluck('migration'));

            return $faltam->isEmpty() ? ['OK', $arquivos->count().' migrations'] : ['ERRO', 'pendentes: '.$faltam->implode(', ')];
        });
        $this->checar('Catálogo de serviços e etapas', fn () => [
            DB::table('servicos')->count() >= 9 && DB::table('servico_etapas')->count() >= 43 ? 'OK' : 'ERRO',
            DB::table('servicos')->count().' serviços, '.DB::table('servico_etapas')->count().' etapas (db:seed)',
        ]);
        $this->checar('Checklists das solicitações', fn () => [
            DB::table('solicitacao_modelo_etapas')->distinct()->count('tipo') >= 7 ? 'OK' : 'ERRO',
            DB::table('solicitacao_modelo_etapas')->count().' etapas (SolicitacaoEtapasSeeder)',
        ]);
        $this->checar('Feriados dos próximos 12 meses', function () {
            $ate = DB::table('feriados')->max('data');
            $limite = now()->addYear()->toDateString();

            return [$ate && $ate >= $limite ? 'OK' : 'ATENÇÃO', $ate ? "cadastrados até {$ate}" : 'nenhum feriado'
                .($ate && $ate < $limite ? ' — cadastre os do ano seguinte e rode dp:recalcular-prazos' : '')];
        });
        $this->checar('Carteira de empresas', fn () => ($n = DB::table('empresas')->where('ativo', true)->count()) > 0
            ? ['OK', "{$n} ativas"] : ['ATENÇÃO', 'vazia — rode dp:importar-carteira']);
        $this->checar('Gerente ativo', fn () => User::query()->where('papel', User::PAPEL_GERENTE)->where('ativo', true)->exists()
            ? ['OK', ''] : ['ERRO', 'crie com dp:usuario criar --papel=gerente']);
        $this->checar('Usuários com e-mail pendente', function () {
            $n = User::query()->where('ativo', true)->where('email', 'like', '%.invalid')->count();

            return $n === 0 ? ['OK', ''] : ['ATENÇÃO', "{$n} ativo(s) com e-mail @pendente.invalid"];
        });
        // O n8n envia os avisos pelo endpoint (token no .env). O papel n8n_writer só existe na alternativa
        // de acesso direto ao banco; se existir, as permissões dele continuam conferidas.
        $this->checar('Integração Onvio (n8n)', function () {
            $endpoint = (bool) preg_match('/^[0-9a-f]{64}$/', strtolower(trim((string) config('dp.integracao.onvio_token_sha256'))));
            $papel = DB::selectOne("SELECT rolcanlogin FROM pg_roles WHERE rolname = 'n8n_writer'");
            if ($papel !== null) {
                $pode = DB::selectOne("SELECT has_function_privilege('n8n_writer', 'registrar_evento_onvio(jsonb)', 'EXECUTE') AS ok")->ok;
                $tabela = DB::selectOne("SELECT has_table_privilege('n8n_writer', 'empresas', 'SELECT') AS ok")->ok;
                if (! $pode || $tabela) {
                    return ['ERRO', 'papel n8n_writer com permissões fora do contrato (só EXECUTE na função)'];
                }
            }
            if ($endpoint) {
                return ['OK', 'endpoint com token configurado'];
            }
            if ($papel !== null && $papel->rolcanlogin) {
                return ['OK', 'pelo papel n8n_writer (acesso direto ao banco)'];
            }

            return ['ATENÇÃO', 'desligada — gere o token com dp:token-onvio (ONVIO_API_TOKEN_SHA256 no .env)'];
        });
        $this->checar('Pasta storage gravável', fn () => is_writable(storage_path('app/private')) && is_writable(storage_path('logs'))
            ? ['OK', ''] : ['ERRO', 'storage/app/private ou storage/logs sem permissão de escrita']);
        $this->checar('Tabela de sessões', fn () => Schema::hasTable('sessions') ? ['OK', ''] : ['ERRO', 'rode as migrations']);

        if ($producao) {
            $this->checar('APP_DEBUG desligado', fn () => config('app.debug') ? ['ERRO', 'APP_DEBUG=true expõe dados em erros'] : ['OK', '']);
            $this->checar('APP_ENV=production', fn () => app()->environment('production') ? ['OK', ''] : ['ERRO', 'APP_ENV='.app()->environment()]);
            $this->checar('APP_URL com https', fn () => str_starts_with((string) config('app.url'), 'https://') ? ['OK', config('app.url')] : ['ERRO', 'APP_URL deve ser https://']);
            $this->checar('Cookie de sessão seguro', fn () => config('session.secure') ? ['OK', ''] : ['ERRO', 'SESSION_SECURE_COOKIE=true']);
            $this->checar('Senha do gerente fora do .env', fn () => config('dp.gerente.senha') ? ['ATENÇÃO', 'apague DP_GERENTE_SENHA do .env depois do 1º acesso'] : ['OK', '']);
            $this->checar('Backup recente', fn () => $this->backup());
        }

        return $this->fim();
    }

    /** @return array{0: string, 1: string} */
    private function backup(): array
    {
        $pasta = config('dp.backup_dir');
        if (! $pasta) {
            return ['ATENÇÃO', 'DP_BACKUP_DIR não definido'];
        }
        $pasta = rtrim($pasta, '/');
        $status = @file_get_contents($pasta.'/ultimo-status');
        if ($status === false) {
            return ['ERRO', "sem {$pasta}/ultimo-status (o backup nunca rodou?)"];
        }
        if (! str_starts_with($status, 'OK ')) {
            return ['ERRO', 'último backup falhou: '.trim($status)];
        }
        $ultimo = collect(glob($pasta.'/logic_dp-2*.dump.enc') ?: [])->sortByDesc(fn ($f) => filemtime($f))->first();
        if (! $ultimo || filemtime($ultimo) < time() - 36 * 3600) {
            return ['ERRO', 'nenhum backup nas últimas 36 h em '.$pasta];
        }
        if (filesize($ultimo) < 10 * 1024) {
            return ['ERRO', 'último backup suspeito: '.filesize($ultimo).' bytes'];
        }
        $semCopia = str_contains($status, 'sem-copia-externa');

        return [$semCopia ? 'ATENÇÃO' : 'OK', date('d/m/Y H:i', filemtime($ultimo))
            .($semCopia ? ' — sem cópia externa (BACKUP_RCLONE_DESTINO)' : ', com cópia externa')];
    }

    /** @param callable(): array{0: string, 1: string} $teste */
    private function checar(string $nome, callable $teste): void
    {
        try {
            [$situacao, $detalhe] = $teste();
        } catch (Throwable $e) {
            [$situacao, $detalhe] = ['ERRO', class_basename($e)];
        }
        $this->linhas[] = [$nome, $situacao, $detalhe];
    }

    private function fim(): int
    {
        $this->table(['Verificação', 'Situação', 'Detalhe'], $this->linhas);
        $erros = collect($this->linhas)->where(1, 'ERRO')->count();
        $erros === 0 ? $this->info('Instalação OK.') : $this->error("{$erros} erro(s): corrija antes de usar.");

        return $erros === 0 ? self::SUCCESS : self::FAILURE;
    }
}
