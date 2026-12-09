<?php

namespace App\Domain\Clientes;

use App\Domain\Competencias\AplicarTipoFolhaNasAbertas;
use App\Domain\Competencias\GeradorRegistros;
use App\Domain\Solicitacoes\Regras as RegrasSolicitacao;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\User;
use App\Services\Carteira\ImportadorCarteira;
use App\Support\Documento;
use App\Support\TextoLivre;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Cadastro de clientes (empresas da carteira) pela tela — só gerente (CLAUDE.md, papéis).
 *
 * Efeitos na carteira (decisão de 24/11/2026, docs/regras-negocio.md §6b):
 * - empresa nova (ou reativada) com competência aberta ganha seus registros na hora (§6);
 * - trocar o analista repassa, nas competências ABERTAS, as atividades não concluídas e as solicitações em
 *   aberto de todos os tipos, inclusive rescisões, que ainda estavam com o analista anterior (as que a gerência
 *   já tinha passado para outra pessoa ficam como estão). Cada repasse gera histórico. Não existe mais
 *   responsável separado para rescisões (24/11/2026): o analista faz todas as obrigações da empresa;
 * - tipo de folha novo vale a partir da próxima competência (o registro congela o tipo na abertura), salvo se a
 *   gerência escolher aplicá-lo já às competências abertas (08/12/2026, AplicarTipoFolhaNasAbertas);
 * - segmento (ex.: Produtor rural) é separado do grupo de empresas; auditor (cargo auditor) torna a auditoria
 *   obrigatória antes de concluir (08/12/2026, regras §3 "Auditoria"). Trocar o auditor fica no histórico.
 */
class SalvarCliente
{
    public const ROTULOS_TIPO = [
        'variavel' => 'Folha com variáveis', 'fixa' => 'Folha fixa', 'domestica' => 'Doméstica',
        'prolabore' => 'Pró-labore', 'sem_folha' => 'Sem folha',
    ];

    /** Campos gravados, na ordem do formulário. */
    public const CAMPOS = [
        'codigo', 'codigo_dominio', 'razao_social', 'documento', 'grupo', 'segmento', 'qtd_funcionarios', 'tipo_folha',
        'analista_id', 'auditor_id', 'terceirizado', 'canal_recebimento', 'canal_envio', 'observacao_fixa',
        'revisar', 'inicio_competencia', 'saida_competencia', 'ativo',
    ];

    /** Formato do código do cliente (também usado pela importação de empresas sem folha). */
    public const PADRAO_CODIGO = '/^[A-Z0-9][A-Z0-9.\-\/]{0,19}$/';

    private const TAMANHOS = ['grupo' => 80, 'segmento' => 60, 'terceirizado' => 80, 'canal_recebimento' => 60, 'canal_envio' => 60];

    public function __construct(private GeradorRegistros $gerador, private AplicarTipoFolhaNasAbertas $aplicarTipo) {}

    /** Versão da empresa para a trava otimista. */
    public static function versao(int $empresaId): ?string
    {
        return DB::table('empresas')->where('id', $empresaId)->value(DB::raw('updated_at::text'));
    }

    /**
     * @param  array<string, mixed>  $dados  valores do formulário (competências em "AAAA-MM")
     * @return list<string> mensagens para a tela
     */
    public function criar(array $dados, User $autor): array
    {
        Gate::forUser($autor)->authorize('gerenciar');

        return DB::transaction(function () use ($dados, $autor) {
            $novo = $this->normalizar($dados, null);
            try {
                $empresa = Empresa::query()->create($novo);
            } catch (QueryException $e) {
                // Dois cadastros simultâneos com o mesmo código: o UNIQUE do banco decide.
                if ($e->getCode() === '23505') {
                    throw new ClienteException("Já existe cliente com o código {$novo['codigo']}.");
                }
                throw $e;
            }
            Historico::registrar('empresa', $empresa->id, 'criacao', null, self::semDocumento($novo), $autor->id);

            return ["Cliente {$empresa->codigo} — {$empresa->razao_social} cadastrado.", ...$this->gerarRegistros($empresa, $autor)];
        });
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  bool  $tipoAgora  aplicar o novo tipo de folha também às competências abertas (padrão: só na próxima)
     * @return list<string> mensagens para a tela (vazia = nada mudou)
     */
    public function alterar(int $empresaId, string $versao, array $dados, User $autor, bool $repassar = true, bool $tipoAgora = false): array
    {
        Gate::forUser($autor)->authorize('gerenciar');

        return DB::transaction(function () use ($empresaId, $versao, $dados, $autor, $repassar, $tipoAgora) {
            $empresa = Empresa::query()->lockForUpdate()->findOrFail($empresaId);
            if (self::versao($empresaId) !== $versao) {
                throw new ClienteException('Este cliente foi alterado por outra pessoa enquanto você editava. Reabra o cadastro para ver a versão atual.');
            }

            $novo = $this->normalizar($dados, $empresa);
            $atual = $this->comoGravado($empresa);
            $anterior = [];
            $alterados = [];
            foreach ($novo as $campo => $valor) {
                if ($atual[$campo] !== $valor) {
                    $anterior[$campo] = $atual[$campo];
                    $alterados[$campo] = $valor;
                }
            }
            if ($alterados === []) {
                return [];
            }

            $antes = clone $empresa;
            try {
                DB::table('empresas')->where('id', $empresa->id)->update($alterados + ['updated_at' => DB::raw('clock_timestamp()')]);
            } catch (QueryException $e) {
                if ($e->getCode() === '23505') {
                    throw new ClienteException("Já existe cliente com o código {$novo['codigo']}.");
                }
                throw $e;
            }
            Historico::registrar('empresa', $empresa->id, 'alteracao', self::semDocumento($anterior), self::semDocumento($alterados), $autor->id);
            $empresa->refresh();

            $mensagens = ['Cadastro atualizado.', ...$this->gerarRegistros($empresa, $autor)];
            if ($tipoAgora && array_key_exists('tipo_folha', $alterados)) {
                array_push($mensagens, ...$this->aplicarTipo->executar($empresa, (string) $anterior['tipo_folha'], $autor));
            }
            if ($repassar && array_key_exists('analista_id', $alterados)) {
                array_push($mensagens, ...$this->repassar($antes, $empresa, $autor));
            }

            return [...$mensagens, ...$this->avisos($empresa, $alterados, $tipoAgora)];
        });
    }

    /**
     * Valida e normaliza o formulário. $atual = null na criação.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function normalizar(array $d, ?Empresa $atual): array
    {
        $texto = fn (string $c) => TextoLivre::normalizar(preg_replace('/\s+/u', ' ', (string) ($d[$c] ?? '')));

        $codigo = mb_strtoupper((string) $texto('codigo'));
        if ($codigo === '' || ! preg_match(self::PADRAO_CODIGO, $codigo)) {
            throw new ClienteException('Código: informe até 20 letras, números, ponto, hífen ou barra (ex.: 1234 ou D01).');
        }
        if (Empresa::query()->whereRaw('upper(codigo) = ?', [$codigo])->when($atual, fn ($q) => $q->whereKeyNot($atual->id))->exists()) {
            throw new ClienteException("Já existe cliente com o código {$codigo}.");
        }

        $razao = mb_strtoupper((string) $texto('razao_social'));
        if ($razao === '' || mb_strlen($razao) > 200) {
            throw new ClienteException('Razão social: obrigatória, até 200 caracteres.');
        }

        $documento = Documento::normalizar((string) ($d['documento'] ?? ''));
        if ($documento !== null && ! Documento::valido($documento)) {
            throw new ClienteException('CNPJ/CPF inválido: confira os números (ou deixe em branco).');
        }

        $qtd = trim((string) ($d['qtd_funcionarios'] ?? ''));
        if ($qtd !== '' && (! ctype_digit($qtd) || (int) $qtd > 100000)) {
            throw new ClienteException('Funcionários: informe um número inteiro (ou deixe em branco).');
        }

        $tipo = (string) ($d['tipo_folha'] ?? '');
        if (! in_array($tipo, Empresa::TIPOS_FOLHA, true)) {
            throw new ClienteException('Escolha o tipo de folha.');
        }

        $curtos = [];
        foreach (self::TAMANHOS as $campo => $tamanho) {
            $v = $texto($campo);
            if ($v !== null && mb_strlen($v) > $tamanho) {
                throw new ClienteException(ucfirst(str_replace('_', ' ', $campo)).": use no máximo {$tamanho} caracteres.");
            }
            $this->lgpd($v, $campo);
            $curtos[$campo] = $v;
        }
        $observacao = TextoLivre::normalizar((string) ($d['observacao_fixa'] ?? ''));
        $this->lgpd($observacao, 'Observação fixa');

        $inicio = $this->competencia($d['inicio_competencia'] ?? null, 'Início (1ª competência atendida)', obrigatoria: true);
        $saida = $this->competencia($d['saida_competencia'] ?? null, 'Saída (última competência atendida)');
        if ($saida !== null && $saida < $inicio) {
            throw new ClienteException('A saída não pode ser antes do início.');
        }

        $analista = $this->usuario($d['analista_id'] ?? null, $atual?->analista_id, 'Analista');
        $auditor = $this->auditor($d['auditor_id'] ?? null, $atual?->auditor_id === null ? null : (int) $atual->auditor_id);

        return [
            'codigo' => $codigo,
            'codigo_dominio' => (bool) ($d['codigo_dominio'] ?? true),
            'razao_social' => $razao,
            'documento' => $documento,
            'grupo' => $curtos['grupo'],
            'segmento' => $curtos['segmento'],
            'qtd_funcionarios' => $qtd === '' ? null : (int) $qtd,
            'tipo_folha' => $tipo,
            'analista_id' => $analista,
            'auditor_id' => $auditor,
            'terceirizado' => $curtos['terceirizado'],
            'canal_recebimento' => $curtos['canal_recebimento'],
            'canal_envio' => $curtos['canal_envio'],
            'observacao_fixa' => $observacao,
            'revisar' => $this->revisar($d['revisar'] ?? null, $atual, $tipo, $analista),
            'inicio_competencia' => $inicio,
            'saida_competencia' => $saida,
            'ativo' => (bool) ($d['ativo'] ?? true),
        ];
    }

    /**
     * LGPD: o histórico registra que o CNPJ/CPF foi informado ou alterado, nunca o número (doméstica = CPF de pessoa física).
     *
     * @param  array<string, mixed>  $valores
     * @return array<string, mixed>
     */
    private static function semDocumento(array $valores): array
    {
        if (array_key_exists('documento', $valores)) {
            $valores['documento'] = $valores['documento'] === null ? null : 'informado';
        }

        return $valores;
    }

    /** Valores atuais no mesmo formato de normalizar(). @return array<string, mixed> */
    private function comoGravado(Empresa $e): array
    {
        $v = $e->only(self::CAMPOS);
        $v['inicio_competencia'] = $e->inicio_competencia?->format('Y-m-d');
        $v['saida_competencia'] = $e->saida_competencia?->format('Y-m-d');
        $v['qtd_funcionarios'] = $e->qtd_funcionarios === null ? null : (int) $e->qtd_funcionarios;
        $v['analista_id'] = $e->analista_id === null ? null : (int) $e->analista_id;
        $v['auditor_id'] = $e->auditor_id === null ? null : (int) $e->auditor_id;

        return $v;
    }

    /**
     * Motivos de revisão: o texto do formulário, menos os motivos automáticos que o cadastro resolveu
     * (tipo de folha escolhido aqui; analista informado), mais "sem analista" quando a empresa tem folha.
     */
    private function revisar(mixed $valor, ?Empresa $atual, string $tipo, ?int $analista): ?string
    {
        $texto = TextoLivre::normalizar((string) $valor);
        $this->lgpd($texto, 'Revisar');
        $motivos = array_values(array_filter(array_map('trim', explode(';', (string) $texto))));

        // O tipo veio escolhido no formulário (a tela deixa o campo vazio enquanto houver esse motivo).
        $resolvidos = [ImportadorCarteira::MOTIVO_TIPO_VAZIO];
        if ($analista !== null || $tipo === 'sem_folha') {
            $resolvidos[] = ImportadorCarteira::MOTIVO_SEM_ANALISTA;
        }
        $motivos = array_values(array_filter($motivos, fn ($m) => ! in_array($m, $resolvidos, true)));
        if ($analista === null && $tipo !== 'sem_folha' && ! in_array(ImportadorCarteira::MOTIVO_SEM_ANALISTA, $motivos, true)) {
            $motivos[] = ImportadorCarteira::MOTIVO_SEM_ANALISTA;
        }
        $final = implode('; ', array_unique($motivos));
        if (mb_strlen($final) > TextoLivre::TAMANHO_MAXIMO) {
            throw new ClienteException('Revisar: use no máximo '.TextoLivre::TAMANHO_MAXIMO.' caracteres.');
        }

        return $final === '' ? null : $final;
    }

    private function competencia(mixed $valor, string $rotulo, bool $obrigatoria = false): ?string
    {
        $v = trim((string) $valor);
        if ($v === '') {
            if ($obrigatoria) {
                throw new ClienteException("{$rotulo}: informe o mês.");
            }

            return null;
        }
        if (! preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/', $v, $m) || ! checkdate((int) $m[2], 1, (int) $m[1]) || (int) $m[1] < 2000) {
            throw new ClienteException("{$rotulo}: mês inválido.");
        }

        return "{$m[1]}-{$m[2]}-01";
    }

    /** Analista/responsável: usuário ativo que pode editar. O valor já gravado é aceito mesmo se o usuário saiu. */
    private function usuario(mixed $valor, ?int $atual, string $rotulo): ?int
    {
        $id = (int) $valor;
        if ($id <= 0) {
            return null;
        }
        if ($id === $atual) {
            return $id;
        }
        $ok = User::query()->whereKey($id)->where('ativo', true)
            ->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])->exists();
        if (! $ok) {
            throw new ClienteException("{$rotulo}: escolha um usuário ativo da equipe.");
        }

        return $id;
    }

    /** Auditor (08/12/2026): usuário ativo com o cargo auditor. O já gravado continua aceito. */
    private function auditor(mixed $valor, ?int $atual): ?int
    {
        $id = (int) $valor;
        if ($id <= 0) {
            return null;
        }
        if ($id === $atual) {
            return $id;
        }
        if (! User::query()->whereKey($id)->where('ativo', true)->where('papel', User::PAPEL_AUDITOR)->exists()) {
            throw new ClienteException('Auditor: escolha um usuário ativo com o cargo auditor.');
        }

        return $id;
    }

    private function lgpd(?string $texto, string $campo): void
    {
        $problema = TextoLivre::problema($texto, ucfirst(str_replace('_', ' ', $campo)));
        if ($problema !== null) {
            throw new ClienteException($problema);
        }
    }

    /** §6: empresa elegível sem registros numa competência aberta ganha os registros agora. @return list<string> */
    private function gerarRegistros(Empresa $empresa, User $autor): array
    {
        $mensagens = [];
        foreach (Competencia::query()->where('status', Competencia::ABERTA)->orderBy('referencia')->get() as $c) {
            $totais = $this->gerador->gerar($c, [$empresa->id]);
            if ($totais['empresas'] > 0) {
                Historico::registrar('competencia', $c->id, 'inclusao_empresas', null, $totais + ['empresa_id' => $empresa->id], $autor->id);
                $mensagens[] = "Competência {$c->rotulo()}: {$totais['aplicaveis']} atividade(s) criada(s) para o cliente.";
            }
        }

        return $mensagens;
    }

    /**
     * Repassa ao novo analista o que estava com o anterior (competências abertas): atividades e
     * solicitações em aberto de todos os tipos, inclusive rescisões.
     *
     * @return list<string>
     */
    private function repassar(Empresa $antes, Empresa $depois, User $autor): array
    {
        $nomes = User::query()->whereIn('id', array_filter([$antes->analista_id, $depois->analista_id]))->pluck('nome', 'id');
        $nome = fn (?int $id) => $id === null ? null : $nomes[$id] ?? null;
        $mensagens = [];

        // Atividades (registros): seguem o analista.
        if ($antes->analista_id !== $depois->analista_id) {
            $abertas = Competencia::query()->where('status', Competencia::ABERTA)->pluck('id');
            $ids = DB::table('registros')
                ->whereIn('competencia_id', $abertas)
                ->where('empresa_id', $depois->id)
                ->whereNotIn('status', ['concluida', 'nao_aplicavel'])
                ->when($antes->analista_id === null, fn ($q) => $q->whereNull('responsavel_id'), fn ($q) => $q->where('responsavel_id', $antes->analista_id))
                ->lockForUpdate()
                ->orderBy('id')
                ->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('registros')->whereIn('id', $ids)->update([
                    'responsavel_id' => $depois->analista_id,
                    'atualizado_por' => $autor->id,
                    'updated_at' => DB::raw('clock_timestamp()'),
                ]);
                foreach ($ids as $id) {
                    Historico::registrar('registro', $id, 'responsavel',
                        ['responsavel_id' => $antes->analista_id, 'nome' => $nome($antes->analista_id)],
                        ['responsavel_id' => $depois->analista_id, 'nome' => $nome($depois->analista_id), 'origem' => 'cadastro do cliente'],
                        $autor->id);
                }
                $mensagens[] = "{$ids->count()} atividade(s) em aberto passada(s) para ".($nome($depois->analista_id) ?? 'ninguém (sem responsável)').'.';
            }
        }

        // Solicitações em aberto: seguem o responsável padrão (o analista, para todos os tipos — §5).
        $solicitacoes = DB::table('solicitacoes')->where('empresa_id', $depois->id)
            ->whereNotIn('status', ['concluida', 'suspensa'])->lockForUpdate()->orderBy('id')->get(['id', 'tipo', 'responsavel_id']);
        $repassadas = 0;
        foreach ($solicitacoes as $s) {
            $de = RegrasSolicitacao::responsavelPadrao($s->tipo, $antes);
            $para = RegrasSolicitacao::responsavelPadrao($s->tipo, $depois);
            $atual = $s->responsavel_id === null ? null : (int) $s->responsavel_id;
            if ($de === $para || $atual !== $de) {
                continue;
            }
            DB::table('solicitacoes')->where('id', $s->id)->update(['responsavel_id' => $para, 'updated_at' => DB::raw('clock_timestamp()')]);
            Historico::registrar('solicitacao', $s->id, 'responsavel',
                ['responsavel_id' => $de, 'nome' => $nome($de)],
                ['responsavel_id' => $para, 'nome' => $nome($para), 'origem' => 'cadastro do cliente'],
                $autor->id);
            $repassadas++;
        }
        if ($repassadas > 0) {
            $mensagens[] = "{$repassadas} solicitação(ões) em aberto passada(s) ao novo responsável.";
        }

        return $mensagens;
    }

    /**
     * @param  array<string, mixed>  $alterados
     * @return list<string>
     */
    private function avisos(Empresa $empresa, array $alterados, bool $tipoAgora): array
    {
        $avisos = [];
        $abertas = AplicarTipoFolhaNasAbertas::competenciasAlcancadas($empresa->id);

        if (! $tipoAgora && array_key_exists('tipo_folha', $alterados) && $abertas->isNotEmpty()) {
            $avisos[] = 'Atenção: o novo tipo de folha vale a partir da próxima competência. Na(s) competência(s) já aberta(s) ('
                .$abertas->map->rotulo()->implode(', ').') as atividades mantêm o tipo e os prazos da abertura.';
        }

        $fora = $abertas->filter(function (Competencia $c) use ($empresa) {
            $ref = CarbonImmutable::parse($c->referencia);

            return ! $empresa->ativo || $empresa->inicio_competencia->greaterThan($ref)
                || ($empresa->saida_competencia !== null && $empresa->saida_competencia->lessThan($ref));
        });
        if ($fora->isNotEmpty()) {
            $avisos[] = 'Atenção: o cliente não é mais atendido em '.$fora->map->rotulo()->implode(', ')
                .', mas já tem atividades lá (o histórico nunca é apagado). Se não se aplicam, marque-as como “não aplicável” em Rotinas.';
        }

        return $avisos;
    }
}
