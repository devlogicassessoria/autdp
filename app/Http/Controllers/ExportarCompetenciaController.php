<?php

namespace App\Http\Controllers;

use App\Models\Competencia;
use App\Models\Historico;
use App\Services\Exportacao\ExportadorCompetencia;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Download do Excel da competência (qualquer usuário ativo, como as telas de consulta). POST com CSRF:
 * grava histórico, então não pode disparar por link/prefetch.
 * Cada exportação fica no histórico: a planilha leva pendências e observações para fora do sistema.
 */
class ExportarCompetenciaController extends Controller
{
    public function __invoke(Competencia $competencia, ExportadorCompetencia $exportador): BinaryFileResponse
    {
        Gate::authorize('viewAny', Competencia::class);

        // Dentro de storage/ (não em /tmp) e apagado se algo falhar antes do envio: a planilha tem dados pessoais.
        $pasta = storage_path('app/private/tmp');
        File::ensureDirectoryExists($pasta);
        $arquivo = tempnam($pasta, 'dp-export-');
        try {
            $exportador->escrever($competencia, $arquivo, now()->toDateString());
            Historico::registrar('competencia', $competencia->id, 'exportacao', null, ['formato' => 'xlsx'], auth()->id());
        } catch (Throwable $e) {
            @unlink($arquivo);
            throw $e;
        }

        return response()->download($arquivo, ExportadorCompetencia::nomeArquivo($competencia), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }
}
