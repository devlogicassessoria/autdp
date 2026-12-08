<?php

namespace App\Services\Carteira;

use App\Domain\Competencias\GeradorRegistros;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\Historico;
use App\Models\User;
use App\Support\Documento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Importa/atualiza a carteira de empresas a partir de CSV (separador ";", UTF-8).
 * Ver skill importar-carteira. Upsert por código; nunca apaga empresa.
 */
class ImportadorCarteira
{
    public const COLUNAS = [
        'codigo', 'codigo_dominio', 'razao_social', 'documento', 'grupo', 'qtd_funcionarios',
        'tipo_folha', 'analista', 'terceirizado', 'canal_recebimento',
        'canal_envio', 'observacao_fixa', 'inicio_competencia',
    ];

    /**
     * Colunas de layouts antigos: aceitas e ignoradas (arquivos antigos continuam importando).
     * resp_rescisao: deixou de existir um responsável separado para rescisões em 24/11/2026 — o analista faz tudo.
     */
    private const COLUNAS_OBSOLETAS = [
        'resp_rescisao' => 'o analista faz todas as obrigações da empresa, inclusive rescisões',
    ];

    /** Campos comparados/atualizados em empresas já existentes. */
    private const CAMPOS_ATUALIZAVEIS = [
        'codigo_dominio', 'razao_social', 'documento', 'grupo', 'qtd_funcionarios', 'tipo_folha',
        'analista_id', 'terceirizado', 'canal_recebimento', 'canal_envio', 'observacao_fixa',
    ];

    /**
     * Segmento gravado quando a classificação da planilha é PRODUTOR RURAL (08/12/2026): o tipo de folha continua
     * "variavel"; o segmento é separado do grupo de empresas e só é preenchido se estiver vazio (nunca sobrescreve
     * o que a gerência definiu).
     */
    public const SEGMENTO_PRODUTOR_RURAL = 'Produtor rural';

    /** Classificações da planilha mensal do DP → tipo_folha. */
    private const CLASSIFICACOES = [
        'FOLHA VARIAVEL' => 'variavel',
        'PRODUTOR RURAL' => 'variavel',
        'FIXAS' => 'fixa',
        'FIXA' => 'fixa',
        'DOMESTICA' => 'domestica',
        'PRO -LABORE' => 'prolabore',
        'PRO-LABORE' => 'prolabore',
        'PRO LABORE' => 'prolabore',
        'SEM FOLHA' => 'sem_folha',
        'SEM FUNCIONARIO' => 'sem_folha',
        'SEM MOVIMENTO' => 'sem_folha',
        'FOLHA COM OUTRA CONTABILIDADE' => 'sem_folha',
    ];

    /** Valores que significam "sem analista". */
    private const SEM_RESPONSAVEL = ['', 'NÃO APLICÁVEL', 'NAO APLICAVEL', 'SEM MOVIMENTO', '-'];

    /** Colunas/observações que nunca podem entrar (senhas, logins de portais). */
    private const PADRAO_CREDENCIAL = '/senha|password|login|usu[aá]rio|gov\.br|conectividade|empregador\s*web/iu';

    /** Motivos de revisão que a própria importação cria (e retira quando o arquivo resolve). */
    public const MOTIVO_TIPO_VAZIO = 'Tipo de folha vazio na importação';

    public const MOTIVO_SEM_ANALISTA = 'Empresa com folha sem analista';

    /** Tamanho máximo das colunas de texto em empresas. */
    private const TAMANHOS = [
        'codigo' => 20, 'razao_social' => 200, 'grupo' => 80, 'terceirizado' => 80,
        'canal_recebimento' => 60, 'canal_envio' => 60,
    ];

    /** Campos de texto livre verificados contra credenciais. */
    private const CAMPOS_TEXTO_LIVRE = ['grupo', 'terceirizado', 'canal_recebimento', 'canal_envio', 'observacao_fixa'];

    /** @var array<string, array{id: int, nome: string}> chave sem acento → analista cadastrado */
    private array $analistas = [];

    public function __construct(private GeradorRegistros $gerador) {}

    /**
     * Lê o arquivo e monta o plano de importação, sem gravar nada.
     */
    public function planejar(string $arquivo): PlanoImportacao
    {
        if (! is_readable($arquivo)) {
            throw new RuntimeException("Arquivo não encontrado ou sem permissão de leitura: {$arquivo}");
        }

        $plano = new PlanoImportacao;
        $linhas = $this->lerCsv($arquivo, $plano);

        // Só usuários marcados como analista e com cargo que edita (auditor nunca é analista, 08/12/2026);
        // comparação sem acento ("JOAO" = "JOÃO").
        $this->analistas = [];
        foreach (User::query()->where('analista', true)->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])
            ->orderBy('id')->get(['id', 'nome']) as $u) {
            $this->analistas[$this->chave($u->nome)] ??= ['id' => $u->id, 'nome' => $u->nome];
        }

        $existentes = Empresa::query()->get()->keyBy('codigo');
        $vistos = [];

        foreach ($linhas as $numero => $bruta) {
            $dados = $this->normalizar($bruta, $numero, $plano);
            if ($dados === null) {
                continue;
            }

            if (isset($vistos[$dados['codigo']])) {
                $plano->erros[] = "Linha {$numero}: código {$dados['codigo']} repetido (já na linha {$vistos[$dados['codigo']]}).";

                continue;
            }
            $vistos[$dados['codigo']] = $numero;

            if ($dados['analista'] !== null) {
                $chave = $this->chave($dados['analista']);
                if (isset($this->analistas[$chave])) {
                    $dados['analista'] = $this->analistas[$chave]['nome']; // grafia do cadastro
                } else {
                    $plano->analistasNovos[$chave] ??= $dados['analista'];
                    $dados['analista'] = $plano->analistasNovos[$chave];
                }
            }

            $empresa = $existentes->get($dados['codigo']);
            if ($empresa !== null) {
                $this->compararExistente($empresa, $dados, $plano);
            } elseif ($dados['inicio_competencia'] === null) {
                $plano->erros[] = "Linha {$numero} (código {$dados['codigo']}): empresa nova sem inicio_competencia.";
            } else {
                $plano->novas[] = $dados;
            }
        }

        $plano->ausentes = $existentes->keys()
            ->diff(array_keys($vistos))
            ->filter(fn ($codigo) => $existentes[$codigo]->ativo)
            ->map(fn ($codigo) => $codigo.' — '.$existentes[$codigo]->razao_social)
            ->values()->all();

        $abertas = Competencia::query()->where('status', Competencia::ABERTA)->orderBy('referencia')->get()
            ->map(fn (Competencia $c) => $c->rotulo())->implode(', ');
        if ($abertas !== '' && $plano->novas !== []) {
            $plano->avisos[] = "Competência aberta ({$abertas}): as empresas novas elegíveis ganham seus registros na importação.";
        }
        if ($abertas !== '' && $plano->alteradas !== []) {
            $plano->avisos[] = "ATENÇÃO: competência aberta ({$abertas}). Alterações de cadastro (tipo de folha, analista) NÃO mudam "
                .'os registros já gerados — confira as Rotinas dessas empresas antes de fechar.';
        }

        return $plano;
    }

    /**
     * Grava o plano numa única transação. Não grava nada se houver erros.
     */
    public function aplicar(PlanoImportacao $plano, ?int $usuarioId = null): void
    {
        if ($plano->erros !== []) {
            throw new RuntimeException('O arquivo tem erros; nada foi gravado.');
        }

        DB::transaction(function () use ($plano, $usuarioId) {
            foreach ($plano->analistasNovos as $nome) {
                $this->criarAnalista($nome, $usuarioId);
            }

            $novasIds = [];
            foreach ($plano->novas as $dados) {
                $empresa = $novasIds[] = Empresa::create($this->atributos($dados) + [
                    'codigo' => $dados['codigo'],
                    'inicio_competencia' => $dados['inicio_competencia'],
                    'revisar' => $dados['revisar'],
                ]);
                Historico::registrar('empresa', $empresa->id, 'importacao', null, $this->paraHistorico($empresa->getAttributes()), $usuarioId);
            }
            $novasIds = array_map(fn (Empresa $e) => $e->id, $novasIds);

            // §6: empresa incluída com competência aberta ganha seus registros na hora.
            if ($novasIds !== []) {
                foreach (Competencia::query()->where('status', Competencia::ABERTA)->orderBy('referencia')->get() as $competencia) {
                    $totais = $this->gerador->gerar($competencia, $novasIds);
                    if ($totais['empresas'] > 0) {
                        Historico::registrar('competencia', $competencia->id, 'inclusao_empresas', null, $totais, $usuarioId);
                    }
                }
            }

            foreach ($plano->alteradas as $alteracao) {
                $empresa = Empresa::where('codigo', $alteracao['codigo'])->lockForUpdate()->firstOrFail();
                $anterior = [];
                $novo = [];
                foreach ($alteracao['campos'] as $campo => [$de, $para]) {
                    $anterior[$campo] = $de;
                    $novo[$campo] = $para;
                }
                $empresa->forceFill($this->resolverIds($novo))->save();
                Historico::registrar('empresa', $empresa->id, 'importacao', $anterior, $novo, $usuarioId);
            }
        });
    }

    /**
     * @return array<int, array<string, string>> número da linha → valores por coluna
     */
    private function lerCsv(string $arquivo, PlanoImportacao $plano): array
    {
        $h = fopen($arquivo, 'r');
        $cabecalho = fgetcsv($h, null, ';', '"', '');
        if ($cabecalho === false || $cabecalho === [null]) {
            fclose($h);
            throw new RuntimeException('Arquivo vazio.');
        }
        $cabecalho = array_map(fn ($c) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), $cabecalho);

        $faltando = array_diff(self::COLUNAS, $cabecalho);
        if ($faltando !== []) {
            fclose($h);
            throw new RuntimeException('Colunas obrigatórias ausentes: '.implode(', ', $faltando));
        }
        foreach (array_diff($cabecalho, self::COLUNAS) as $extra) {
            $plano->avisos[] = match (true) {
                (bool) preg_match(self::PADRAO_CREDENCIAL, $extra) => "Coluna \"{$extra}\" parece conter credenciais e foi IGNORADA. Remova-a da origem e troque as senhas expostas.",
                isset(self::COLUNAS_OBSOLETAS[$extra]) => "Coluna \"{$extra}\" não é mais usada (".self::COLUNAS_OBSOLETAS[$extra].') e foi ignorada.',
                default => "Coluna \"{$extra}\" não faz parte do layout e foi ignorada.",
            };
        }

        $linhas = [];
        $numero = 1;
        while (($valores = fgetcsv($h, null, ';', '"', '')) !== false) {
            $numero++;
            if ($valores === [null] || implode('', array_map('trim', $valores)) === '') {
                continue;
            }
            $valores = array_pad($valores, count($cabecalho), '');
            $linha = array_combine($cabecalho, array_slice($valores, 0, count($cabecalho)));
            $linhas[$numero] = array_map(fn ($v) => trim((string) $v), array_intersect_key($linha, array_flip(self::COLUNAS)));
        }
        fclose($h);

        return $linhas;
    }

    /**
     * @param  array<string, string>  $l
     * @return array<string, mixed>|null
     */
    private function normalizar(array $l, int $numero, PlanoImportacao $plano): ?array
    {
        $codigo = mb_strtoupper($l['codigo']);
        if ($codigo === '') {
            $plano->erros[] = "Linha {$numero}: código vazio.";

            return null;
        }
        $ref = "Linha {$numero} (código {$codigo})";

        if ($l['razao_social'] === '') {
            $plano->erros[] = "{$ref}: razão social vazia.";

            return null;
        }

        // Tamanhos: erro sem repetir o valor (evita dado pessoal em mensagens/logs).
        foreach (self::TAMANHOS as $campo => $max) {
            if (mb_strlen($l[$campo]) > $max) {
                $plano->erros[] = "{$ref}: {$campo} tem ".mb_strlen($l[$campo])." caracteres (máximo {$max}).";

                return null;
            }
        }
        if (strlen(preg_replace('/\D/', '', $l['documento'])) > 14) {
            $plano->erros[] = "{$ref}: documento com mais de 14 dígitos.";

            return null;
        }

        // Campos rejeitados: em empresa existente o valor cadastrado é mantido.
        $ignorar = [];
        foreach (self::CAMPOS_TEXTO_LIVRE as $campo) {
            if ($l[$campo] !== '' && preg_match(self::PADRAO_CREDENCIAL, $l[$campo])) {
                $plano->avisos[] = "{$ref}: {$campo} parece conter credenciais e NÃO foi importado.";
                $l[$campo] = '';
                $ignorar[] = $campo;
            }
        }

        $revisar = [];

        $tipo = $this->normalizarTipoFolha($l['tipo_folha']);
        if ($tipo === false) {
            $plano->erros[] = "{$ref}: tipo de folha inválido \"{$l['tipo_folha']}\".";

            return null;
        }
        if ($tipo === null) {
            $revisar[] = self::MOTIVO_TIPO_VAZIO;
        }

        $analista = $this->normalizarResponsavel($l['analista']);
        if ($analista === null && $tipo !== null && $tipo !== 'sem_folha') {
            $revisar[] = self::MOTIVO_SEM_ANALISTA;
        }

        $codigoDominio = match (mb_strtoupper($l['codigo_dominio'])) {
            'S', 'SIM' => true,
            'N', 'NAO', 'NÃO' => false,
            default => null,
        };
        if ($codigoDominio === null) {
            $plano->erros[] = "{$ref}: codigo_dominio deve ser S ou N.";

            return null;
        }
        if ($tipo === 'domestica' && $codigoDominio) {
            $plano->avisos[] = "{$ref}: doméstica com código Domínio (padrão é D01..Dnn, processo no eSocial).";
        }

        $inicio = $this->normalizarCompetencia($l['inicio_competencia']);
        if ($inicio === false) {
            $plano->erros[] = "{$ref}: inicio_competencia inválido \"{$l['inicio_competencia']}\" (use AAAA-MM-DD ou AAAA-MM).";

            return null;
        }

        $documento = $this->normalizarDocumento($l['documento']);
        if ($documento === null) {
            $plano->avisos[] = "{$ref}: sem CNPJ/CPF.";
        } elseif (! $this->documentoValido($documento)) {
            $plano->avisos[] = "{$ref}: CNPJ/CPF com dígito verificador inválido.";
        }

        $qtd = $l['qtd_funcionarios'];
        if ($qtd !== '' && ! ctype_digit($qtd)) {
            $plano->avisos[] = "{$ref}: qtd_funcionarios não numérico — ignorado.";
            $ignorar[] = 'qtd_funcionarios';
        }

        return [
            'codigo' => $codigo,
            'codigo_dominio' => $codigoDominio,
            'razao_social' => $l['razao_social'],
            'documento' => $documento,
            'grupo' => $this->vazioParaNulo(mb_strtoupper($l['grupo'])),
            'segmento' => $this->semAcento(trim($l['tipo_folha'])) === 'PRODUTOR RURAL' ? self::SEGMENTO_PRODUTOR_RURAL : null,
            'qtd_funcionarios' => ctype_digit($qtd) ? (int) $qtd : null,
            'tipo_folha' => $tipo,
            'analista' => $analista,
            'terceirizado' => $this->vazioParaNulo($l['terceirizado']),
            'canal_recebimento' => $this->normalizarCanal($l['canal_recebimento']),
            'canal_envio' => $this->normalizarCanal($l['canal_envio']),
            'observacao_fixa' => $this->vazioParaNulo($l['observacao_fixa']),
            'inicio_competencia' => $inicio,
            'revisar' => $revisar === [] ? null : implode('; ', $revisar),
            'ignorar' => $ignorar,
            'linha' => $numero,
        ];
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function compararExistente(Empresa $empresa, array $dados, PlanoImportacao $plano): void
    {
        $novo = $this->atributos($dados, comNomes: true);

        // Tipo de folha vazio no arquivo: mantém o cadastrado, só marca revisão.
        if ($novo['tipo_folha'] === null) {
            unset($novo['tipo_folha']);
        }
        // Campos rejeitados (credencial, não numérico): mantém o cadastrado.
        foreach ($dados['ignorar'] as $campo) {
            unset($novo[$campo]);
        }

        $atual = ['analista_id' => $this->nomeUsuario($empresa->analista_id)] + $empresa->only(self::CAMPOS_ATUALIZAVEIS);

        $campos = [];
        foreach ($novo as $campo => $valor) {
            if ($atual[$campo] !== $valor) {
                $campos[$campo] = [$atual[$campo], $valor];
            }
        }

        // revisar: acrescenta os motivos da importação e retira os da própria importação que o
        // arquivo resolveu. Marcação manual da gerência nunca é apagada.
        $atuais = array_values(array_filter(array_map('trim', explode(';', (string) $empresa->revisar))));
        $doArquivo = $dados['revisar'] === null ? [] : explode('; ', $dados['revisar']);
        $proprios = [self::MOTIVO_TIPO_VAZIO, self::MOTIVO_SEM_ANALISTA];
        $novos = array_values(array_unique([
            ...array_filter($atuais, fn ($m) => ! in_array($m, $proprios, true) || in_array($m, $doArquivo, true)),
            ...$doArquivo,
        ]));
        if ($novos !== $atuais) {
            $campos['revisar'] = [$empresa->revisar, $novos === [] ? null : implode('; ', $novos)];
        }

        // Segmento (08/12/2026): só preenche o vazio; nunca apaga nem troca o que a gerência definiu.
        if ($dados['segmento'] !== null && $empresa->segmento === null) {
            $campos['segmento'] = [null, $dados['segmento']];
        }

        $inicioAtual = $empresa->inicio_competencia?->format('Y-m-d');
        if ($dados['inicio_competencia'] !== null && $dados['inicio_competencia'] !== $inicioAtual) {
            $plano->avisos[] = "Código {$dados['codigo']}: inicio_competencia no arquivo ({$dados['inicio_competencia']}) difere do cadastro ({$inicioAtual}) — mantido o cadastro.";
        }

        if ($campos === []) {
            $plano->semAlteracao++;

            return;
        }

        $plano->alteradas[] = ['codigo' => $dados['codigo'], 'razao_social' => $dados['razao_social'], 'campos' => $campos];
    }

    /**
     * Atributos gravados na empresa. Com $comNomes, analistas ficam como nome (para diff e simulação).
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function atributos(array $dados, bool $comNomes = false): array
    {
        $atributos = [
            'codigo_dominio' => $dados['codigo_dominio'],
            'razao_social' => $dados['razao_social'],
            'documento' => $dados['documento'],
            'grupo' => $dados['grupo'],
            'qtd_funcionarios' => $dados['qtd_funcionarios'],
            'tipo_folha' => $dados['tipo_folha'],
            'analista_id' => $dados['analista'],
            'terceirizado' => $dados['terceirizado'],
            'canal_recebimento' => $dados['canal_recebimento'],
            'canal_envio' => $dados['canal_envio'],
            'observacao_fixa' => $dados['observacao_fixa'],
        ];

        if ($comNomes) {
            return $atributos;
        }

        // Empresa nova sem tipo de folha: entra como sem_folha (nenhum serviço gerado) e marcada para revisão.
        $atributos['tipo_folha'] ??= 'sem_folha';
        $atributos['segmento'] = $dados['segmento'];

        return $this->resolverIds($atributos);
    }

    /**
     * @param  array<string, mixed>  $atributos
     * @return array<string, mixed>
     */
    private function resolverIds(array $atributos): array
    {
        if (array_key_exists('analista_id', $atributos) && $atributos['analista_id'] !== null) {
            $atributos['analista_id'] = $this->analistas[$this->chave($atributos['analista_id'])]['id']
                ?? throw new RuntimeException("Analista {$atributos['analista_id']} não encontrado.");
        }

        return $atributos;
    }

    private function criarAnalista(string $nome, ?int $usuarioId): void
    {
        // Inativo e sem acesso real até o gerente ativar, definir e-mail e senha.
        $usuario = User::create([
            'nome' => $nome,
            'email' => Str::slug($nome, '.').'.'.Str::lower(Str::random(6)).'@pendente.invalid',
            'papel' => User::PAPEL_COLABORADOR,
            'analista' => true,
            'ativo' => false,
            'password' => Hash::make(Str::random(64)),
        ]);
        $this->analistas[$this->chave($nome)] = ['id' => $usuario->id, 'nome' => $nome];

        Historico::registrar('usuario', $usuario->id, 'importacao', null, ['nome' => $nome, 'papel' => User::PAPEL_COLABORADOR, 'ativo' => false], $usuarioId);
    }

    private function nomeUsuario(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        foreach ($this->analistas as $a) {
            if ($a['id'] === $id) {
                return $a['nome'];
            }
        }

        return User::whereKey($id)->value('nome'); // usuário que deixou de ser analista
    }

    private function chave(string $nome): string
    {
        return $this->semAcento(trim(preg_replace('/\s+/', ' ', $nome)));
    }

    private function normalizarTipoFolha(string $valor): string|false|null
    {
        $v = trim($valor);
        if ($v === '') {
            return null;
        }
        if (in_array(mb_strtolower($v), Empresa::TIPOS_FOLHA, true)) {
            return mb_strtolower($v);
        }

        return self::CLASSIFICACOES[$this->semAcento($v)] ?? false;
    }

    private function normalizarResponsavel(string $valor): ?string
    {
        $v = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $valor)));

        return in_array($v, self::SEM_RESPONSAVEL, true) || in_array($this->semAcento($v), self::SEM_RESPONSAVEL, true) ? null : $v;
    }

    private function normalizarCanal(string $valor): ?string
    {
        $v = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $valor)));
        $v = preg_replace('/ACESS+ÓRIAS/u', 'ACESSÓRIAS', $v);

        return $this->vazioParaNulo($v);
    }

    private function normalizarDocumento(string $valor): ?string
    {
        return Documento::normalizar($valor);
    }

    private function documentoValido(string $doc): bool
    {
        return Documento::valido($doc);
    }

    private function normalizarCompetencia(string $valor): string|false|null
    {
        $v = trim($valor);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/', $v, $m) && checkdate((int) $m[2], (int) ($m[3] ?? 1), (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-01";
        }
        if (preg_match('#^(\d{2})/(\d{4})$#', $v, $m) && checkdate((int) $m[1], 1, (int) $m[2])) {
            return "{$m[2]}-{$m[1]}-01";
        }

        return false;
    }

    private function vazioParaNulo(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    private function semAcento(string $v): string
    {
        return mb_strtoupper(Str::ascii($v));
    }

    /**
     * @param  array<string, mixed>  $atributos
     * @return array<string, mixed>
     */
    private function paraHistorico(array $atributos): array
    {
        return array_diff_key($atributos, array_flip(['id', 'created_at', 'updated_at']));
    }
}
