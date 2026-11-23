<?php

namespace App\Services\Exportacao;

use App\Domain\Prazos\Situacao;
use App\Models\Competencia;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Planilha da competência. Usada no download (telas) e como cópia de segurança no fechamento.
 *
 * Abas: "Resumo" (empresa × obrigação, com a situação), uma aba por obrigação (só aplicáveis)
 * e "Todas as atividades" (uma linha por registro, inclusive não aplicáveis — a cópia completa).
 * Não inclui CNPJ/CPF (LGPD: minimização).
 */
class ExportadorCompetencia
{
    public const CABECALHO = [
        'Código', 'Razão social', 'Tipo de folha', 'Serviço', 'Status', 'Situação', 'Prazo base', 'Prazo',
        'Responsável', 'Início', 'Conclusão', 'Entrega confirmada', 'Etapas (feitas/total)', 'Pendências', 'Observações',
    ];

    public const CABECALHO_SERVICO = [
        'Código', 'Razão social', 'Tipo de folha', 'Prazo', 'Situação', 'Responsável', 'Início', 'Conclusão',
        'Entrega confirmada', 'Etapas (feitas/total)', 'Etapas concluídas', 'Pendências', 'Observações',
    ];

    public const ABA_TODAS = 'Todas as atividades';

    /**
     * Salva no disco "local" (storage/app/private) e devolve o caminho relativo.
     */
    public function salvar(Competencia $competencia, string $motivo): string
    {
        $caminho = sprintf('competencias/%s/competencia-%s-%s-%s.xlsx',
            $competencia->referencia->format('Y-m'), $competencia->referencia->format('Y-m'), $motivo, now()->format('Ymd-His'));

        $disco = Storage::disk('local');
        $disco->makeDirectory(dirname($caminho));
        $this->escrever($competencia, $disco->path($caminho), now()->toDateString());

        return $caminho;
    }

    /** Nome do arquivo para download, sem acento (cabeçalho HTTP); "parcial" enquanto aberta. */
    public static function nomeArquivo(Competencia $competencia): string
    {
        return 'Competencia DP '.$competencia->referencia->format('Y-m').($competencia->isAberta() ? ' (parcial)' : ' (fechada)').'.xlsx';
    }

    public function escrever(Competencia $competencia, string $arquivo, string $hoje): void
    {
        $servicos = DB::table('dp.servicos as s')
            ->whereExists(fn ($q) => $q->from('dp.registros as r')->whereColumn('r.servico_codigo', 's.codigo')->where('r.competencia_id', $competencia->id))
            ->orderBy('s.ordem')->get(['s.codigo', 's.nome', 's.nome_curto']);
        $linhas = $this->linhas($competencia, $hoje);
        $abas = self::nomesAbas($servicos->pluck('nome_curto', 'codigo')->all());
        $negrito = (new Style)->withFontBold(true);

        $writer = new Writer;
        $writer->openToFile($arquivo);

        // Resumo: empresa × obrigação.
        $writer->getCurrentSheet()->setName('Resumo');
        $writer->addRow($this->linha(['Competência '.$competencia->rotulo().($competencia->isAberta() ? '' : ' (fechada)'), "Situação em {$this->data($hoje)}"], $negrito));
        $writer->addRow($this->linha(['Código', 'Razão social', 'Tipo de folha', ...$servicos->pluck('nome_curto')->all()], $negrito));
        foreach ($linhas->groupBy('empresa_id') as $daEmpresa) {
            $porServico = $daEmpresa->keyBy('servico_codigo');
            $e = $daEmpresa->first();
            $writer->addRow($this->linha([
                $e->codigo, $e->razao_social, $e->tipo_folha,
                ...$servicos->map(fn ($s) => isset($porServico[$s->codigo])
                    ? ($porServico[$s->codigo]->status === 'nao_aplicavel' ? '—' : Situacao::rotulo($porServico[$s->codigo]->situacao))
                    : '')->all(),
            ]));
        }

        // Uma aba por obrigação (só aplicáveis).
        foreach ($servicos as $s) {
            $writer->addNewSheetAndMakeItCurrent()->setName($abas[$s->codigo]);
            $writer->addRow($this->linha(self::CABECALHO_SERVICO, $negrito));
            foreach ($linhas->where('servico_codigo', $s->codigo)->where('status', '<>', 'nao_aplicavel') as $l) {
                $writer->addRow($this->linha([
                    $l->codigo, $l->razao_social, $l->tipo_folha, $this->data($l->prazo), Situacao::rotulo($l->situacao),
                    $l->responsavel ?? '', $this->data($l->data_inicio), $this->data($l->data_conclusao),
                    $l->entrega_confirmada ? 'Sim' : 'Não', $l->etapas_total > 0 ? "{$l->etapas_ok}/{$l->etapas_total}" : '',
                    $l->etapas_nomes ?? '', $l->pendencias ?? '', $l->observacoes ?? '',
                ]));
            }
        }

        // Cópia completa (formato do backup de fechamento).
        $writer->addNewSheetAndMakeItCurrent()->setName(self::ABA_TODAS);
        $writer->addRow($this->linha(self::CABECALHO, $negrito));
        foreach ($linhas as $l) {
            $writer->addRow($this->linha([
                $l->codigo, $l->razao_social, $l->tipo_folha, $l->nome_curto, $l->status, $l->situacao,
                $this->data($l->prazo_base), $this->data($l->prazo), $l->responsavel ?? '',
                $this->data($l->data_inicio), $this->data($l->data_conclusao), $l->entrega_confirmada ? 'Sim' : 'Não',
                $l->etapas_total > 0 ? "{$l->etapas_ok}/{$l->etapas_total}" : '',
                $l->pendencias ?? '', $l->observacoes ?? '',
            ]));
        }

        $writer->close();
    }

    /** @return Collection<int, object> */
    private function linhas(Competencia $competencia, string $hoje): Collection
    {
        return DB::table('dp.registros as r')
            ->join('dp.empresas as e', 'e.id', '=', 'r.empresa_id')
            ->join('dp.servicos as s', 's.codigo', '=', 'r.servico_codigo')
            ->leftJoin('dp.usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->where('r.competencia_id', $competencia->id)
            ->select('r.empresa_id', 'r.servico_codigo', 'e.codigo', 'e.razao_social', 'r.tipo_folha', 's.nome_curto', 'r.status',
                'r.prazo_base', 'r.prazo', 'u.nome as responsavel', 'r.data_inicio', 'r.data_conclusao', 'r.entrega_confirmada',
                'r.pendencias', 'r.observacoes')
            ->selectRaw('(SELECT count(*) FILTER (WHERE re.concluida) FROM dp.registro_etapas re WHERE re.registro_id = r.id) AS etapas_ok')
            ->selectRaw('(SELECT count(*) FROM dp.registro_etapas re WHERE re.registro_id = r.id) AS etapas_total')
            ->selectRaw("(SELECT string_agg(se.descricao, ', ' ORDER BY se.ordem) FROM dp.registro_etapas re
                JOIN dp.servico_etapas se ON se.id = re.etapa_id WHERE re.registro_id = r.id AND re.concluida) AS etapas_nomes")
            ->orderBy('e.razao_social')->orderBy('e.codigo')->orderBy('s.ordem')
            ->get()
            ->map(function ($l) use ($hoje) {
                $l->situacao = Situacao::de($l->prazo, $l->status, $hoje);

                return $l;
            });
    }

    /**
     * Nomes de aba válidos e únicos para as obrigações. Regras do Excel: até 31 caracteres, sem []:*?/\,
     * sem apóstrofo no início/fim, não vazio, "History" reservado e unicidade SEM diferenciar maiúsculas.
     * Um nome ruim no catálogo nunca pode impedir o fechamento (o backup é gerado na mesma transação).
     *
     * @param  array<string, string>  $nomesCurtos  código → nome curto
     * @return array<string, string> código → nome da aba
     */
    public static function nomesAbas(array $nomesCurtos): array
    {
        $usados = [mb_strtolower('Resumo') => true, mb_strtolower(self::ABA_TODAS) => true, 'history' => true];
        $abas = [];
        foreach ($nomesCurtos as $codigo => $nome) {
            $base = trim(preg_replace('/[\[\]:*?\/\\\\]/u', '', (string) $nome), " '");
            if ($base === '') {
                $base = trim(preg_replace('/[^\pL\pN _-]/u', '', (string) $codigo), " '") ?: 'Obrigação';
            }
            $base = rtrim(mb_substr($base, 0, 31), " '");
            $candidato = $base;
            for ($n = 2; isset($usados[mb_strtolower($candidato)]); $n++) {
                $sufixo = " ({$n})";
                $candidato = rtrim(mb_substr($base, 0, 31 - mb_strlen($sufixo)), " '").$sufixo;
            }
            $usados[mb_strtolower($candidato)] = true;
            $abas[$codigo] = $candidato;
        }

        return $abas;
    }

    /**
     * Linha com textos SEMPRE como texto: o OpenSpout transformaria "=..." em fórmula
     * (pendências, observações e razão social são digitadas — risco de fórmula maliciosa).
     *
     * @param  list<mixed>  $valores
     */
    private function linha(array $valores, ?Style $estilo = null): Row
    {
        return new Row(array_map(
            fn ($v) => is_string($v) && $v !== '' ? new StringCell($v, $estilo) : Cell::fromValue($v, $estilo),
            array_values($valores),
        ));
    }

    private function data(?string $d): string
    {
        return $d === null ? '' : implode('/', array_reverse(explode('-', substr($d, 0, 10))));
    }
}
