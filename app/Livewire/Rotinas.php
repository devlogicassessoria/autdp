<?php

namespace App\Livewire;

use App\Domain\Prazos\Situacao;
use App\Domain\Rotinas\AlteracaoRegistro;
use App\Domain\Rotinas\AtualizarRegistro;
use App\Domain\Rotinas\Indicadores;
use App\Domain\Rotinas\MarcarEtapa;
use App\Domain\Rotinas\RotinaException;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\Registro;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Rotinas da competência: quadro empresa × serviço com filtros e painel de edição da atividade
 * (status, etapas, pendências, observações, responsável e histórico).
 * Permissões: RegistroPolicy + regras de AtualizarRegistro/MarcarEtapa; o banco recusa competência fechada.
 */
#[Title('Rotinas — Logic DP')]
class Rotinas extends Component
{
    private const POR_PAGINA = 30;

    #[Locked]
    public int $competenciaId;

    #[Url(except: '')]
    public string $busca = '';

    #[Url(except: '')]
    public string $servico = '';

    /** Situação efetiva (inclui em_atraso) ou aguardando_validacao. */
    #[Url(except: '')]
    public string $situacao = '';

    /** '' todos · 'eu' · 'nenhum' · id do usuário */
    #[Url(except: '')]
    public string $responsavel = '';

    #[Url(except: '')]
    public string $tipoFolha = '';

    #[Url(except: 1)]
    public int $pagina = 1;

    // ---- painel da atividade selecionada
    #[Locked]
    public ?int $registroId = null;

    #[Locked]
    public ?string $versao = null;

    #[Locked]
    public ?string $statusOriginal = null;

    public string $status = '';

    public ?string $pendencias = null;

    public ?string $observacoes = null;

    public string $responsavelId = '';

    public ?string $dataConclusao = null;

    public bool $entregaConfirmada = false;

    public bool $semEtapaEntrega = false;

    public string $motivo = '';

    public ?string $mensagem = null;

    public ?string $erro = null;

    /**
     * Muda a cada clique numa etapa: entra no wire:key das caixas para o Livewire trocar o elemento inteiro
     * e a caixa mostrar sempre o que está gravado (o morph só mexe no atributo "checked", não no estado da caixa).
     */
    #[Locked]
    public int $rodadaEtapas = 0;

    public function mount(Competencia $competencia): void
    {
        Gate::authorize('viewAny', Competencia::class);
        $this->competenciaId = $competencia->id;

        // Link do Painel: /competencias/{id}/rotinas?atividade=ID abre a atividade (se for desta competência).
        $atividade = request()->integer('atividade');
        if ($atividade > 0 && Registro::query()->where('competencia_id', $competencia->id)->whereKey($atividade)->exists()) {
            $this->abrir($atividade);
        }
    }

    public function updated(string $propriedade): void
    {
        if (in_array($propriedade, ['busca', 'servico', 'situacao', 'responsavel', 'tipoFolha'], true)) {
            $this->pagina = 1;
        }
    }

    public function limparFiltros(): void
    {
        $this->reset(['busca', 'servico', 'situacao', 'responsavel', 'tipoFolha', 'pagina']);
    }

    public function irParaPagina(int $pagina): void
    {
        $this->pagina = max(1, $pagina);
    }

    public function abrir(int $id): void
    {
        $registro = $this->registro($id);
        Gate::authorize('view', $registro);
        $this->reset(['mensagem', 'erro']);
        $this->carregar($registro);
    }

    public function fecharPainel(): void
    {
        $this->reset(['registroId', 'versao', 'statusOriginal', 'status', 'pendencias', 'observacoes', 'responsavelId',
            'dataConclusao', 'entregaConfirmada', 'semEtapaEntrega', 'motivo', 'mensagem', 'erro']);
    }

    public function salvar(AtualizarRegistro $atualizar): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('update', $registro);

        try {
            $gravou = $atualizar->executar($registro->id, auth()->user(), new AlteracaoRegistro(
                versao: (string) $this->versao,
                status: $this->status,
                pendencias: $this->pendencias,
                observacoes: $this->observacoes,
                responsavelId: $this->responsavelId === '' ? null : (int) $this->responsavelId,
                dataConclusao: $this->dataConclusao,
                entregaConfirmada: $this->entregaConfirmada,
                semEtapaEntrega: $this->semEtapaEntrega,
                motivo: $this->motivo,
            ));
            $this->carregar($registro->fresh());
            $this->erro = null;
            $this->mensagem = $gravou ? 'Alterações salvas.' : 'Nada para salvar.';
        } catch (RotinaException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        }
    }

    public function marcarEtapa(int $etapaId, bool $concluida, MarcarEtapa $marcar): void
    {
        $registro = $this->registro($this->registroId);
        Gate::authorize('update', $registro);

        // Não recarrega o formulário (carregar()): o que a pessoa digitou e ainda não salvou continua na tela.
        // A versão não muda: marcar etapa não altera a linha de registros.
        try {
            $mudou = $marcar->executar($registro->id, $etapaId, $concluida, auth()->user());
            $this->erro = null;
            $this->mensagem = $mudou ? ($concluida ? 'Etapa marcada.' : 'Etapa desmarcada.') : 'A etapa já estava assim.';
        } catch (RotinaException $e) {
            $this->mensagem = null;
            $this->erro = $e->getMessage();
        } finally {
            $this->rodadaEtapas++;
        }
    }

    /** Registro desta competência (nunca de outra, mesmo que o id venha do navegador). */
    private function registro(?int $id): Registro
    {
        abort_if($id === null, 404);

        return Registro::query()->where('competencia_id', $this->competenciaId)
            ->with(['competencia', 'empresa', 'servico', 'responsavel'])
            ->findOrFail($id);
    }

    private function carregar(Registro $registro): void
    {
        $this->registroId = $registro->id;
        $this->versao = AtualizarRegistro::versao($registro->id);
        $this->statusOriginal = $registro->status;
        $this->status = $registro->status;
        $this->pendencias = $registro->pendencias;
        $this->observacoes = $registro->observacoes;
        $this->responsavelId = (string) ($registro->responsavel_id ?? '');
        $this->dataConclusao = $registro->data_conclusao?->format('Y-m-d') ?? now()->toDateString();
        $this->entregaConfirmada = false;
        $this->semEtapaEntrega = false;
        $this->motivo = '';
    }

    // ---------------------------------------------------------------- consulta

    private function hoje(): string
    {
        return now()->toDateString();
    }

    /** Descarta filtro desconhecido vindo da URL (link antigo ou forjado): evita erro de enum no banco. */
    private function sanearFiltros(): void
    {
        if (! in_array($this->tipoFolha, Empresa::TIPOS_FOLHA, true)) {
            $this->tipoFolha = '';
        }
        if ($this->situacao !== Indicadores::AGUARDANDO_VALIDACAO && ! array_key_exists($this->situacao, Situacao::ROTULOS)) {
            $this->situacao = '';
        }
        if ($this->responsavel !== 'eu' && $this->responsavel !== 'nenhum' && ! ctype_digit($this->responsavel)) {
            $this->responsavel = '';
        }
        if (mb_strlen($this->servico) > 10) {
            $this->servico = '';
        }
    }

    /** Filtros que valem para cada célula (atividade). */
    private function filtrarCelulas(Builder $q): Builder
    {
        return $q
            ->when($this->servico !== '', fn (Builder $q) => $q->where('r.servico_codigo', $this->servico))
            ->when($this->tipoFolha !== '', fn (Builder $q) => $q->where('r.tipo_folha', $this->tipoFolha))
            ->when($this->situacao === Indicadores::AGUARDANDO_VALIDACAO,
                fn (Builder $q) => $q->whereRaw(Indicadores::aguardandoValidacaoSql(), Indicadores::aguardandoValidacaoBindings()))
            ->when($this->situacao !== '' && $this->situacao !== Indicadores::AGUARDANDO_VALIDACAO,
                fn (Builder $q) => $q->whereRaw('('.Indicadores::situacaoSql().') = ?', [$this->hoje(), $this->situacao]))
            ->tap(fn (Builder $q) => Indicadores::filtrarResponsavel($q, $this->responsavel === 'eu' ? (string) auth()->id() : $this->responsavel));
    }

    private function temFiltroDeCelula(): bool
    {
        return $this->servico !== '' || $this->situacao !== '' || $this->responsavel !== '' || $this->tipoFolha !== '';
    }

    public function render()
    {
        $competencia = Competencia::query()->findOrFail($this->competenciaId);
        $hoje = $this->hoje();
        $this->sanearFiltros();

        $servicos = DB::table('servicos as s')
            ->whereExists(fn (Builder $q) => $q->from('registros as r')
                ->whereColumn('r.servico_codigo', 's.codigo')->where('r.competencia_id', $competencia->id))
            ->orderBy('s.ordem')->get(['s.codigo', 's.nome', 's.nome_curto']);

        $empresas = DB::table('empresas as e')
            ->whereExists(fn (Builder $q) => $this->filtrarCelulas($q->from('registros as r')
                ->whereColumn('r.empresa_id', 'e.id')->where('r.competencia_id', $competencia->id)))
            ->when(trim($this->busca) !== '', function (Builder $q) {
                $termo = '%'.addcslashes(trim($this->busca), '\\%_').'%';
                $q->where(fn (Builder $q) => $q->where('e.codigo', 'ilike', $termo)->orWhere('e.razao_social', 'ilike', $termo));
            });

        $totalEmpresas = (clone $empresas)->count();
        $paginas = max(1, (int) ceil($totalEmpresas / self::POR_PAGINA));
        $pagina = min($this->pagina, $paginas);
        $empresas = $empresas->orderBy('e.razao_social')->orderBy('e.id')
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA)
            ->get(['e.id', 'e.codigo', 'e.razao_social']);

        $celulas = $this->celulas($competencia, $empresas->pluck('id')->all(), $hoje);

        return view('livewire.rotinas', [
            'competencia' => $competencia,
            'competencias' => Competencia::query()->orderByDesc('referencia')->get(['id', 'referencia', 'status']),
            'servicos' => $servicos,
            'empresas' => $empresas,
            'celulas' => $celulas,
            'totalEmpresas' => $totalEmpresas,
            'paginaAtual' => $pagina,
            'paginas' => $paginas,
            'totais' => $this->totais($competencia, $hoje),
            'responsaveis' => $this->responsaveis($competencia),
            'painel' => $this->registroId ? $this->painel($hoje) : null,
        ]);
    }

    /**
     * @param  list<int>  $empresaIds
     * @return Collection<string, object> chave "empresa|servico"
     */
    private function celulas(Competencia $competencia, array $empresaIds, string $hoje): Collection
    {
        if ($empresaIds === []) {
            return collect();
        }

        $base = fn () => DB::table('registros as r')
            ->where('r.competencia_id', $competencia->id)
            ->whereIn('r.empresa_id', $empresaIds);

        $destacados = $this->temFiltroDeCelula()
            ? $this->filtrarCelulas($base())->pluck('r.id')->flip()
            : null;

        return $base()
            ->leftJoin('usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->select('r.id', 'r.empresa_id', 'r.servico_codigo', 'r.status', 'r.prazo', 'r.tipo_folha', 'u.nome as responsavel')
            ->selectRaw('(SELECT count(*) FILTER (WHERE re.concluida) FROM registro_etapas re WHERE re.registro_id = r.id) AS etapas_ok')
            ->selectRaw('(SELECT count(*) FROM registro_etapas re WHERE re.registro_id = r.id) AS etapas_total')
            ->selectRaw(Indicadores::aguardandoValidacaoSql().' AS aguardando_validacao', Indicadores::aguardandoValidacaoBindings())
            ->get()
            ->map(function ($c) use ($hoje, $destacados) {
                $c->situacao = Situacao::de($c->prazo, $c->status, $hoje);
                $c->destaque = $destacados === null || isset($destacados[$c->id]);

                return $c;
            })
            ->keyBy(fn ($c) => "{$c->empresa_id}|{$c->servico_codigo}");
    }

    /** @return array<string, int> situação → quantidade (competência inteira, sem filtros) */
    private function totais(Competencia $competencia, string $hoje): array
    {
        $totais = DB::table('registros as r')
            ->where('r.competencia_id', $competencia->id)
            ->selectRaw(Indicadores::situacaoSql().' AS situacao, count(*) AS n', [$hoje])
            ->groupByRaw('1')
            ->pluck('n', 'situacao')
            ->map(fn ($n) => (int) $n)
            ->all();

        $totais[Indicadores::AGUARDANDO_VALIDACAO] = DB::table('registros as r')
            ->where('r.competencia_id', $competencia->id)
            ->whereRaw(Indicadores::aguardandoValidacaoSql(), Indicadores::aguardandoValidacaoBindings())
            ->count();

        return $totais;
    }

    /** @return Collection<int, object> responsáveis presentes na competência (inclui analistas ainda inativos) */
    private function responsaveis(Competencia $competencia): Collection
    {
        return DB::table('usuarios as u')
            ->whereExists(fn (Builder $q) => $q->from('registros as r')
                ->whereColumn('r.responsavel_id', 'u.id')->where('r.competencia_id', $competencia->id))
            ->orderBy('u.nome')->get(['u.id', 'u.nome']);
    }

    /** @return array<string, mixed> */
    private function painel(string $hoje): array
    {
        $registro = $this->registro($this->registroId);
        $usuario = auth()->user();

        $etapas = DB::table('registro_etapas as re')
            ->join('servico_etapas as se', 'se.id', '=', 're.etapa_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 're.concluida_por')
            ->where('re.registro_id', $registro->id)
            ->orderBy('se.ordem')
            ->get(['re.etapa_id', 're.concluida', 're.concluida_em', 'se.descricao', 'se.indica_entrega', 'u.nome as concluida_por']);

        $historico = Historico::query()
            ->from('historico as h')
            ->leftJoin('usuarios as u', 'u.id', '=', 'h.usuario_id')
            ->where('h.entidade', 'registro')->where('h.entidade_id', $registro->id)
            ->orderByDesc('h.ocorrido_em')->orderByDesc('h.id')->limit(20)
            ->get(['h.*', 'u.nome as usuario_nome'])
            ->map(fn (Historico $h) => (object) [
                'quando' => $h->ocorrido_em,
                'quem' => $h->usuario_nome ?? 'sistema',
                'texto' => self::descrever($h->acao, $h->valor_anterior ?? [], $h->valor_novo ?? []),
            ]);

        $podeEditar = Gate::allows('update', $registro);
        $gerente = $usuario->isGerente();

        // Gerente: usuários ativos que podem editar + o responsável atual (mesmo inativo, para o select mostrar).
        $opcoesResponsavel = $gerente
            ? User::query()->where(fn ($q) => $q->where('ativo', true)->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
                ->orWhere('id', $registro->responsavel_id))->orderBy('nome')->get(['id', 'nome', 'ativo'])
            : collect();

        $mudouStatus = $this->status !== $this->statusOriginal;

        return [
            'registro' => $registro,
            'situacao' => Situacao::de($registro->prazo, $registro->status, $hoje),
            'etapas' => $etapas,
            'entregaPendente' => $etapas->first(fn ($e) => $e->indica_entrega && ! $e->concluida)?->descricao,
            'historico' => $historico,
            'podeEditar' => $podeEditar,
            'gerente' => $gerente,
            // Colaborador não mexe em concluída nem em não aplicável (decisão 23/11/2026).
            'statusTravado' => ! $gerente && in_array($this->statusOriginal, ['concluida', 'nao_aplicavel'], true),
            'etapasTravadas' => ! $podeEditar || $registro->status === 'nao_aplicavel' || ($registro->status === 'concluida' && ! $gerente),
            'pedeMotivo' => $mudouStatus && ($this->status === 'suspensa' || $this->status === 'nao_aplicavel'
                || in_array($this->statusOriginal, ['concluida', 'nao_aplicavel'], true)),
            'pedeConclusao' => $mudouStatus && $this->status === 'concluida',
            'opcoesResponsavel' => $opcoesResponsavel,
        ];
    }

    /**
     * Texto legível de uma linha do histórico da atividade.
     *
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $novo
     */
    public static function descrever(string $acao, array $anterior, array $novo): string
    {
        $data = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : '';

        return match ($acao) {
            'status' => 'Status: '.Situacao::rotulo($anterior['status'] ?? '?').' → '.Situacao::rotulo($novo['status'] ?? '?')
                .(isset($novo['data_conclusao']) ? ' (conclusão '.$data($novo['data_conclusao']).')' : '')
                .(isset($novo['sem_etapa_entrega']) ? " — concluída sem a etapa “{$novo['sem_etapa_entrega']}”" : '')
                .(isset($novo['motivo']) ? " — motivo: {$novo['motivo']}" : ''),
            'etapa' => 'Etapa “'.($novo['descricao'] ?? '?').'” '.(($novo['concluida'] ?? false) ? 'marcada' : 'desmarcada'),
            'responsavel' => 'Responsável: '.($anterior['nome'] ?? 'ninguém').' → '.($novo['nome'] ?? 'ninguém'),
            'anotacoes' => implode(' e ', array_map(fn ($c) => $c === 'pendencias' ? 'Pendências' : 'Observações', $novo['campos'] ?? [])).' atualizadas',
            default => ucfirst(str_replace('_', ' ', $acao)),
        };
    }
}
