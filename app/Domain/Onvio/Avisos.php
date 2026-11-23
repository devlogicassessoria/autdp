<?php

namespace App\Domain\Onvio;

use App\Domain\Prazos\CalendarioUtil;
use App\Models\Empresa;
use App\Models\Feriado;
use App\Models\Historico;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Ações do DP sobre os avisos do Onvio (integracao.onvio_solicitacoes, gravada pelo n8n via função).
 * - Conferir: grava lida/lida_por/lida_em (o aviso de trâmite não diz quem respondeu).
 * - Confirmar cliente: grava o vínculo com a empresa; a função do n8n nunca o sobrescreve depois.
 * Gerente e colaborador; visualizador só consulta.
 */
class Avisos
{
    public const STATUS_CONCLUIDA = 'Concluída';

    /** Tipo do Onvio (como gravado pelo n8n) → tipo de solicitação do DP. */
    public const TIPOS_DP = [
        'Férias' => 'ferias',
        'Rescisão' => 'rescisao',
        'Admissão / Cadastro' => 'admissao',
        'Afastamento' => 'afastamento',
        'Lançamento de rubricas' => 'rubricas',
    ];

    public static function tipoDp(string $tipoOnvio): string
    {
        return self::TIPOS_DP[$tipoOnvio] ?? 'outra';
    }

    /** Passou do 1º dia útil após o último evento sem conclusão no Onvio (destaque da tela). */
    public static function atrasado(string $ultimoEventoEm, string $status, string $hoje, CalendarioUtil $calendario): bool
    {
        if ($status === self::STATUS_CONCLUIDA) {
            return false;
        }
        $limite = $calendario->proximoDiaUtil((new DateTimeImmutable($ultimoEventoEm))->setTimezone(new \DateTimeZone(config('app.timezone')))->format('Y-m-d'));

        return $limite->format('Y-m-d') < $hoje;
    }

    public static function calendario(): CalendarioUtil
    {
        return new CalendarioUtil(Feriado::datas());
    }

    /** @return bool false se já estava conferido */
    public function conferir(string $onvioId, User $usuario): bool
    {
        Gate::forUser($usuario)->authorize('editar');

        $n = DB::table('integracao.onvio_solicitacoes')
            ->where('onvio_id', $onvioId)->where('lida', false)
            ->update(['lida' => true, 'lida_por' => $usuario->id, 'lida_em' => now()]);
        if ($n === 0 && ! DB::table('integracao.onvio_solicitacoes')->where('onvio_id', $onvioId)->exists()) {
            throw new OnvioException('Aviso do Onvio não encontrado.');
        }

        return $n > 0;
    }

    /**
     * Vincula o aviso a uma empresa da carteira. Trocar um vínculo já confirmado: só gerente.
     */
    public function confirmarCliente(string $onvioId, int $empresaId, User $usuario): void
    {
        Gate::forUser($usuario)->authorize('editar');

        DB::transaction(function () use ($onvioId, $empresaId, $usuario) {
            $aviso = DB::table('integracao.onvio_solicitacoes')->where('onvio_id', $onvioId)->lockForUpdate()->first();
            if ($aviso === null) {
                throw new OnvioException('Aviso do Onvio não encontrado.');
            }
            $empresa = Empresa::query()->whereKey($empresaId)->where('ativo', true)->first();
            if ($empresa === null) {
                throw new OnvioException('Escolha uma empresa ativa da carteira.');
            }
            if ($aviso->cliente_ok && $aviso->cod_cliente !== $empresa->codigo && ! $usuario->isGerente()) {
                throw new OnvioException('Este aviso já tem cliente confirmado: só a gerência troca o vínculo.');
            }

            $responsavelId = $aviso->tipo === 'Rescisão' ? ($empresa->resp_rescisao_id ?? $empresa->analista_id) : $empresa->analista_id;
            DB::table('integracao.onvio_solicitacoes')->where('onvio_id', $onvioId)->update([
                'cod_cliente' => $empresa->codigo,
                'cliente_ok' => true,
                'responsavel' => $responsavelId ? User::query()->find($responsavelId)?->nome : null,
                'updated_at' => now(),
            ]);
            Historico::registrar('empresa', $empresa->id, 'vinculo_onvio',
                ['cod_cliente' => $aviso->cod_cliente, 'cliente_ok' => (bool) $aviso->cliente_ok],
                ['onvio_id' => $onvioId], $usuario->id);
        });
    }
}
