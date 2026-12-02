<?php

namespace App\Services\Carteira;

use App\Domain\Clientes\ClienteException;
use App\Domain\Clientes\SalvarCliente;
use App\Models\Competencia;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Documento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Cadastra empresas que faltam na carteira, como "sem folha" e sem analista (skill importar-carteira).
 *
 * Diferente do dp:importar-carteira (upsert), aqui só se CRIA: código já cadastrado (inclusive empresa
 * inativa, sem diferença de maiúsculas) é pulado e listado — nunca altera cadastro existente. CNPJ/CPF
 * repetido é aceito (produtor rural/pessoa física com vários códigos) e só aparece como informação. Cada empresa passa por SalvarCliente::criar (mesma validação da tela,
 * histórico e registros das competências abertas a partir do início, todos "não aplicável" por ser sem folha).
 *
 * LGPD: mensagens, relatório e histórico nunca trazem o CNPJ/CPF.
 */
class ImportadorEmpresasSemFolha
{
    public const COLUNAS = ['codigo', 'razao_social', 'documento'];

    public function __construct(private SalvarCliente $salvar) {}

    /**
     * Lê o arquivo e monta o plano, sem gravar nada.
     *
     * @param  string|null  $inicio  competência inicial "AAAA-MM"; null = competência aberta mais antiga
     */
    public function planejar(string $arquivo, ?string $inicio): PlanoEmpresasSemFolha
    {
        if (! is_readable($arquivo)) {
            throw new RuntimeException("Arquivo não encontrado ou sem permissão de leitura: {$arquivo}");
        }

        $plano = new PlanoEmpresasSemFolha;
        $plano->inicio = $this->inicio($inicio);
        $plano->competenciasAbertas = Competencia::query()->where('status', Competencia::ABERTA)
            ->where('referencia', '>=', $plano->inicio)->orderBy('referencia')->get()
            ->map(fn (Competencia $c) => $c->rotulo())->all();

        $linhas = $this->lerCsv($arquivo, $plano);

        $porCodigo = [];
        $porDocumento = [];
        foreach (Empresa::query()->orderBy('id')->get(['id', 'codigo', 'razao_social', 'documento', 'ativo']) as $e) {
            $porCodigo[mb_strtoupper($e->codigo)] = $e;
            if ($e->documento !== null) {
                $porDocumento[$e->documento] ??= $e;
            }
        }

        $codigosNoArquivo = [];
        $documentosNoArquivo = [];

        foreach ($linhas as $numero => $l) {
            $codigo = mb_strtoupper($l['codigo']);
            $ref = $codigo === '' ? "Linha {$numero}" : "Linha {$numero} (código {$codigo})";

            if ($codigo === '' || ! preg_match(SalvarCliente::PADRAO_CODIGO, $codigo)) {
                $plano->erros[] = "{$ref}: código inválido (até 20 letras, números, ponto, hífen ou barra).";

                continue;
            }
            if (isset($codigosNoArquivo[$codigo])) {
                $plano->erros[] = "{$ref}: código repetido no arquivo (já na linha {$codigosNoArquivo[$codigo]}).";

                continue;
            }
            $codigosNoArquivo[$codigo] = $numero;

            if (isset($porCodigo[$codigo])) {
                $e = $porCodigo[$codigo];
                $plano->puladasCodigo[] = "Linha {$numero}: código {$e->codigo} já cadastrado — {$e->razao_social}".($e->ativo ? '' : ' (inativa)');

                continue;
            }

            $razao = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $l['razao_social'])));
            if ($razao === '' || mb_strlen($razao) > 200) {
                $plano->erros[] = "{$ref}: razão social obrigatória, até 200 caracteres.";

                continue;
            }

            $documento = Documento::normalizar($l['documento']);
            if ($documento !== null && ! Documento::valido($documento)) {
                // Sem repetir o número (LGPD).
                $plano->erros[] = "{$ref}: CNPJ/CPF inválido (confira os dígitos).";

                continue;
            }
            // CNPJ/CPF repetido é aceito (produtor rural/pessoa física com vários códigos): só informa.
            if ($documento !== null && isset($porDocumento[$documento])) {
                $plano->compartilhamDocumento[] = "Linha {$numero}: código {$codigo} — {$razao}: mesmo CNPJ/CPF da empresa {$porDocumento[$documento]->codigo}";
            } elseif ($documento !== null && isset($documentosNoArquivo[$documento])) {
                $plano->compartilhamDocumento[] = "Linha {$numero}: código {$codigo} — {$razao}: mesmo CNPJ/CPF da linha {$documentosNoArquivo[$documento]} do arquivo";
            }
            if ($documento !== null) {
                $documentosNoArquivo[$documento] ??= $numero;
            } else {
                $plano->semDocumento++;
            }

            $plano->novas[] = [
                'linha' => $numero,
                'codigo' => $codigo,
                'razao_social' => $razao,
                'documento' => $documento,
                // Domésticas (D01..Dnn) não têm código na Domínio.
                'codigo_dominio' => ! preg_match('/^D\d+$/', $codigo),
            ];
        }

        return $plano;
    }

    /**
     * Grava o plano numa única transação: qualquer erro desfaz tudo.
     *
     * @return array{empresas: int, registros: int}
     */
    public function aplicar(PlanoEmpresasSemFolha $plano, User $autor): array
    {
        if ($plano->erros !== []) {
            throw new RuntimeException('O arquivo tem erros; nada foi gravado.');
        }
        Gate::forUser($autor)->authorize('gerenciar');

        return DB::transaction(function () use ($plano, $autor) {
            $ids = [];
            foreach ($plano->novas as $n) {
                try {
                    $this->salvar->criar([
                        'codigo' => $n['codigo'],
                        'codigo_dominio' => $n['codigo_dominio'],
                        'razao_social' => $n['razao_social'],
                        'documento' => $n['documento'],
                        'tipo_folha' => 'sem_folha',
                        'analista_id' => null,
                        'inicio_competencia' => substr($plano->inicio, 0, 7),
                        'ativo' => true,
                    ], $autor);
                } catch (ClienteException $e) {
                    throw new RuntimeException("Linha {$n['linha']} (código {$n['codigo']}): {$e->getMessage()}", previous: $e);
                }
                $ids[] = (int) Empresa::query()->where('codigo', $n['codigo'])->value('id');
            }

            // Sem folha não tem obrigação: todo registro gerado precisa ser "não aplicável".
            $registros = DB::table('registros')->whereIn('empresa_id', $ids);
            if ((clone $registros)->where('status', '<>', 'nao_aplicavel')->exists()) {
                throw new RuntimeException('Registros aplicáveis gerados para empresa sem folha; nada foi gravado. Confira o catálogo de serviços.');
            }

            return ['empresas' => count($ids), 'registros' => $registros->count()];
        });
    }

    private function inicio(?string $inicio): string
    {
        $v = trim((string) $inicio);
        if ($v === '') {
            $maisAntiga = Competencia::query()->where('status', Competencia::ABERTA)->min('referencia');
            if ($maisAntiga === null) {
                throw new RuntimeException('Nenhuma competência aberta: informe --inicio=AAAA-MM.');
            }

            return substr((string) $maisAntiga, 0, 10);
        }
        if (! preg_match('/^(\d{4})-(\d{2})$/', $v, $m) || ! checkdate((int) $m[2], 1, (int) $m[1]) || (int) $m[1] < 2000) {
            throw new RuntimeException('--inicio inválido: use AAAA-MM (ex.: 2026-11).');
        }

        return "{$m[1]}-{$m[2]}-01";
    }

    /**
     * @return array<int, array{codigo: string, razao_social: string, documento: string}> número da linha → valores
     */
    private function lerCsv(string $arquivo, PlanoEmpresasSemFolha $plano): array
    {
        $h = fopen($arquivo, 'r');
        $cabecalho = fgetcsv($h, null, ';', '"', '');
        if ($cabecalho === false || $cabecalho === [null]) {
            fclose($h);
            throw new RuntimeException('Arquivo vazio.');
        }
        $cabecalho = array_map(fn ($c) => mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), $cabecalho);

        $faltando = array_diff(self::COLUNAS, $cabecalho);
        if ($faltando !== []) {
            fclose($h);
            throw new RuntimeException('Colunas obrigatórias ausentes: '.implode(', ', $faltando).' (cabeçalho esperado: codigo;razao_social;documento).');
        }
        foreach (array_diff($cabecalho, self::COLUNAS) as $extra) {
            $plano->avisos[] = "Coluna \"{$extra}\" não faz parte do layout e foi ignorada.";
        }

        $linhas = [];
        $numero = 1;
        while (($valores = fgetcsv($h, null, ';', '"', '')) !== false) {
            $numero++;
            if ($valores === [null] || implode('', array_map('trim', array_map('strval', $valores))) === '') {
                continue;
            }
            $valores = array_pad($valores, count($cabecalho), '');
            $linha = array_combine($cabecalho, array_slice($valores, 0, count($cabecalho)));
            $linhas[$numero] = array_map(fn ($v) => trim((string) $v), array_intersect_key($linha, array_flip(self::COLUNAS)));
        }
        fclose($h);

        return $linhas;
    }
}
