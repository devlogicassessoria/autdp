<?php

namespace App\Services\Exportacao;

use App\Domain\Prazos\Situacao;
use App\Models\Competencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Planilha da competência (empresa × serviço). Usada como cópia de segurança no fechamento.
 * Não inclui CNPJ/CPF.
 */
class ExportadorCompetencia
{
    public const CABECALHO = [
        'Código', 'Razão social', 'Tipo de folha', 'Serviço', 'Status', 'Situação', 'Prazo base', 'Prazo',
        'Responsável', 'Início', 'Conclusão', 'Entrega confirmada', 'Etapas concluídas', 'Pendências', 'Observações',
    ];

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

    public function escrever(Competencia $competencia, string $arquivo, string $hoje): void
    {
        $writer = new Writer;
        $writer->openToFile($arquivo);
        $writer->getCurrentSheet()->setName('Competência '.$competencia->referencia->format('m-Y'));
        $writer->addRow(Row::fromValues(self::CABECALHO));

        $data = fn (?string $d) => $d === null ? '' : implode('/', array_reverse(explode('-', substr($d, 0, 10))));

        DB::table('dp.registros as r')
            ->join('dp.empresas as e', 'e.id', '=', 'r.empresa_id')
            ->join('dp.servicos as s', 's.codigo', '=', 'r.servico_codigo')
            ->leftJoin('dp.usuarios as u', 'u.id', '=', 'r.responsavel_id')
            ->where('r.competencia_id', $competencia->id)
            ->select('e.codigo', 'e.razao_social', 'e.tipo_folha', 's.nome_curto', 'r.status', 'r.prazo_base', 'r.prazo',
                'u.nome as responsavel', 'r.data_inicio', 'r.data_conclusao', 'r.entrega_confirmada', 'r.pendencias', 'r.observacoes')
            ->selectRaw('(SELECT count(*) FILTER (WHERE re.concluida) FROM dp.registro_etapas re WHERE re.registro_id = r.id) AS etapas_ok')
            ->selectRaw('(SELECT count(*) FROM dp.registro_etapas re WHERE re.registro_id = r.id) AS etapas_total')
            ->orderBy('e.codigo')->orderBy('s.ordem')
            ->chunk(500, function ($linhas) use ($writer, $data, $hoje) {
                foreach ($linhas as $l) {
                    $writer->addRow(Row::fromValues([
                        $l->codigo, $l->razao_social, $l->tipo_folha, $l->nome_curto, $l->status,
                        Situacao::de($l->prazo, $l->status, $hoje),
                        $data($l->prazo_base), $data($l->prazo), $l->responsavel ?? '',
                        $data($l->data_inicio), $data($l->data_conclusao), $l->entrega_confirmada ? 'Sim' : 'Não',
                        $l->etapas_total > 0 ? "{$l->etapas_ok}/{$l->etapas_total}" : '',
                        $l->pendencias ?? '', $l->observacoes ?? '',
                    ]));
                }
            });

        $writer->close();
    }
}
