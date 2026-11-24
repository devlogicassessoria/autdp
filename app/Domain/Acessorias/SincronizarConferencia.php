<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Data;
use App\Models\User;
use App\Services\Acessorias\AcessoriasException;
use App\Services\Acessorias\ClienteAcessorias;
use App\Services\Acessorias\EntregaAcessorias;
use App\Services\Acessorias\MapaObrigacoes;
use App\Services\Acessorias\ResultadoConsulta;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Lê o Acessórias e grava a fotografia da competência (docs/regras-negocio.md §6c).
 *
 * Regra de ouro: só LÊ o Acessórias (ClienteAcessorias só faz GET) e só GRAVA nas tabelas acessorias_*.
 * Nunca toca em registros, registro_etapas, historico, solicitacoes ou empresas.
 * Logs e mensagens sem nome de cliente, CNPJ/CPF ou token.
 */
class SincronizarConferencia
{
    /** Serviços conferidos com o Acessórias. */
    public const SERVICOS = ['folha', 'fgts', 'inss'];

    public const ORIGEM_AGENDADA = 'agendada';

    public const ORIGEM_MANUAL = 'manual';

    /** Em andamento há mais que isso = execução interrompida (processo morto, timeout do job). */
    public const LIMITE_EM_ANDAMENTO_MINUTOS = 120;

    private const INDICE_UMA_EM_ANDAMENTO = 'acessorias_sincronizacoes_uma_em_andamento';

    private ClienteAcessorias $cliente;

    private MapaObrigacoes $mapa;

    public function __construct(?ClienteAcessorias $cliente = null, ?MapaObrigacoes $mapa = null)
    {
        $this->cliente = $cliente ?? new ClienteAcessorias;
        $this->mapa = $mapa ?? new MapaObrigacoes;
    }

    /**
     * @param  DateTimeInterface|string  $competencia  'YYYY-MM' ou data do mês
     * @param  string  $origem  agendada | manual
     * @param  User|null  $disparadaPor  obrigatório (e gerente ativo) na origem manual; ignorado na agendada
     *
     * @throws SincronizacaoException já existe sincronização em andamento na competência
     */
    public function executar(DateTimeInterface|string $competencia, string $origem, ?User $disparadaPor = null): ResultadoSincronizacao
    {
        if (! in_array($origem, [self::ORIGEM_AGENDADA, self::ORIGEM_MANUAL], true)) {
            throw new InvalidArgumentException("Origem inválida: {$origem}");
        }
        if ($origem === self::ORIGEM_MANUAL) {
            if ($disparadaPor === null) {
                throw new InvalidArgumentException('Atualização manual exige o usuário que a disparou.');
            }
            Gate::forUser($disparadaPor)->authorize('atualizar-conferencia-acessorias');
        }

        $ref = Data::competencia($competencia)->format('Y-m-d');
        $id = $this->iniciar($ref, $origem, $origem === self::ORIGEM_MANUAL ? $disparadaPor?->id : null);

        $contadores = ['empresas_consultadas' => 0, 'entregas_lidas' => 0, 'erros' => 0];
        $situacao = ResultadoSincronizacao::FALHOU;
        $mensagem = 'Sincronização interrompida antes do fim.';

        try {
            if (trim((string) config('dp.acessorias.token')) === '') {
                throw AcessoriasException::tokenAusente();
            }

            $maxErrosSeguidos = max(1, (int) config('dp.acessorias.max_erros_seguidos', 5));
            $errosSeguidos = 0;

            foreach ($this->documentosAConsultar($ref) as $documento => $empresas) {
                $resultado = $this->cliente->entregas($documento, $ref);
                foreach ($empresas as $empresaId) {
                    $contadores['entregas_lidas'] += $this->gravar($id, $ref, $empresaId, $documento, $resultado);
                    $contadores['empresas_consultadas']++;
                    if ($resultado->resultado === ResultadoConsulta::ERRO) {
                        $contadores['erros']++;
                    }
                }

                // Uma consulta por documento: N seguidas com erro = Acessórias fora do ar; para o lote.
                $errosSeguidos = $resultado->resultado === ResultadoConsulta::ERRO ? $errosSeguidos + 1 : 0;
                if ($errosSeguidos >= $maxErrosSeguidos) {
                    throw AcessoriasException::indisponivel($errosSeguidos);
                }
            }

            $situacao = ResultadoSincronizacao::CONCLUIDA;
            $mensagem = null;
        } catch (AcessoriasException $e) {
            // Mensagem própria do cliente: técnica, sem token nem documento.
            $mensagem = $e->getMessage();
        } catch (Throwable $e) {
            // Não repassa a mensagem: exceções de banco/HTTP podem trazer CNPJ/CPF nos parâmetros ou na URL.
            $mensagem = 'Erro inesperado na sincronização ('.class_basename($e).'). Detalhes no log do servidor.';
            Log::error('Sincronização do Acessórias falhou', ['sincronizacao_id' => $id, 'excecao' => $e::class, 'linha' => $e->getFile().':'.$e->getLine()]);
        } finally {
            // A linha nunca pode ficar em_andamento.
            DB::table('acessorias_sincronizacoes')->where('id', $id)->where('situacao', 'em_andamento')->update($contadores + [
                'situacao' => $situacao,
                'concluida_em' => Carbon::now(),
                'mensagem_erro' => $mensagem,
            ]);
        }

        if ($situacao === ResultadoSincronizacao::FALHOU) {
            Log::warning('Sincronização do Acessórias terminou com falha', ['sincronizacao_id' => $id]);
        }

        return new ResultadoSincronizacao($id, $situacao, $contadores['empresas_consultadas'], $contadores['entregas_lidas'], $contadores['erros'], $mensagem);
    }

    /** Fecha execuções presas há mais de 2 h e cria a linha em_andamento (índice único parcial = uma por competência). */
    private function iniciar(string $ref, string $origem, ?int $usuarioId): int
    {
        $agora = Carbon::now();

        DB::table('acessorias_sincronizacoes')
            ->where('competencia', $ref)
            ->where('situacao', 'em_andamento')
            ->where('iniciada_em', '<', $agora->copy()->subMinutes(self::LIMITE_EM_ANDAMENTO_MINUTOS))
            ->update([
                'situacao' => ResultadoSincronizacao::FALHOU,
                'concluida_em' => $agora,
                'mensagem_erro' => 'Sincronização interrompida: ficou mais de '.(self::LIMITE_EM_ANDAMENTO_MINUTOS / 60).' horas em andamento.',
            ]);

        if (DB::table('acessorias_sincronizacoes')->where('competencia', $ref)->where('situacao', 'em_andamento')->exists()) {
            throw $this->emAndamento($ref);
        }

        try {
            // Savepoint: a violação do índice (corrida entre dois disparos) não derruba a transação externa.
            return DB::transaction(fn () => (int) DB::table('acessorias_sincronizacoes')->insertGetId([
                'competencia' => $ref,
                'origem' => $origem,
                'disparada_por' => $usuarioId,
                'iniciada_em' => $agora,
                'situacao' => 'em_andamento',
            ]));
        } catch (QueryException $e) {
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), self::INDICE_UMA_EM_ANDAMENTO)) {
                throw $this->emAndamento($ref);
            }
            throw $e;
        }
    }

    private function emAndamento(string $ref): SincronizacaoException
    {
        $inicio = DB::table('acessorias_sincronizacoes')->where('competencia', $ref)->where('situacao', 'em_andamento')->value('iniciada_em');

        return SincronizacaoException::emAndamento(
            Data::de($ref)->format('m/Y'),
            $inicio === null ? null : Carbon::parse($inicio)->timezone(EntregaAcessorias::FUSO)->format('d/m/Y H:i'),
        );
    }

    /**
     * Empresas a consultar, agrupadas por documento normalizado (documento repetido = uma consulta só).
     * Entram as que têm registro de folha/fgts/inss na competência e as ativas. Sem documento ou com documento
     * fora do padrão (ClienteAcessorias::PADRAO_DOCUMENTO): fora — a conferência mostra "verificar cadastro".
     *
     * @return array<string, list<int>> documento → ids das empresas
     */
    private function documentosAConsultar(string $ref): array
    {
        $comRegistro = DB::table('registros as r')
            ->join('competencias as c', 'c.id', '=', 'r.competencia_id')
            ->where('c.referencia', $ref)
            ->whereIn('r.servico_codigo', self::SERVICOS)
            ->select('r.empresa_id');

        $empresas = DB::table('empresas')
            ->where(fn ($q) => $q->where('ativo', true)->orWhereIn('id', $comRegistro))
            ->whereNotNull('documento')
            ->orderBy('id')
            ->get(['id', 'documento']);

        $porDocumento = [];
        foreach ($empresas as $e) {
            $doc = ClienteAcessorias::normalizarDocumento((string) $e->documento);
            if ($doc !== null) {
                $porDocumento[$doc][] = (int) $e->id;
            }
        }

        return $porDocumento;
    }

    /**
     * Grava a consulta da empresa e, se ok/sem_dados, substitui a fotografia (erro mantém a anterior).
     *
     * @return int linhas gravadas em acessorias_entregas
     */
    private function gravar(int $sincronizacaoId, string $ref, int $empresaId, string $documento, ResultadoConsulta $resultado): int
    {
        // Trava: só documento no padrão do CHECK do banco chega ao upsert (documentosAConsultar já filtra).
        if (ClienteAcessorias::normalizarDocumento($documento) !== $documento) {
            throw new InvalidArgumentException('Documento fora do padrão não pode ser gravado na conferência.');
        }

        $agora = Carbon::now();

        return DB::transaction(function () use ($sincronizacaoId, $ref, $empresaId, $documento, $resultado, $agora) {
            DB::table('acessorias_consultas')->upsert([[
                'competencia' => $ref,
                'empresa_id' => $empresaId,
                'documento' => $documento,
                'sincronizacao_id' => $sincronizacaoId,
                'consultado_em' => $agora,
                'resultado' => $resultado->resultado,
            ]], ['competencia', 'empresa_id'], ['documento', 'sincronizacao_id', 'consultado_em', 'resultado']);

            if ($resultado->resultado === ResultadoConsulta::ERRO) {
                return 0;
            }

            DB::table('acessorias_entregas')->where('competencia', $ref)->where('empresa_id', $empresaId)->delete();

            $linhas = [];
            foreach ($resultado->entregas as $entrega) {
                foreach ($this->mapa->servicosDe($entrega->obrigacao) as $servico) {
                    if (! in_array($servico, self::SERVICOS, true)) {
                        continue;
                    }
                    $linhas[] = [
                        'competencia' => $ref,
                        'empresa_id' => $empresaId,
                        'servico_codigo' => $servico,
                        'obrigacao' => mb_substr($entrega->obrigacao, 0, 120),
                        'status_acs' => mb_substr($entrega->statusAcs, 0, 40),
                        'prazo_tecnico' => $entrega->prazoTecnico?->format('Y-m-d'),
                        'atraso_a_partir' => $entrega->atrasoAPartir?->format('Y-m-d'),
                        'enviado_em' => $entrega->enviadoEm?->format('Y-m-d'),
                        'finalizado_em' => $entrega->finalizadoEm?->format('Y-m-d H:i:sP'),
                        'guia_lida' => $entrega->guiaLida,
                        'sincronizacao_id' => $sincronizacaoId,
                        'consultado_em' => $agora,
                    ];
                }
            }

            if ($linhas !== []) {
                DB::table('acessorias_entregas')->insert($linhas);
            }

            return count($linhas);
        });
    }
}
