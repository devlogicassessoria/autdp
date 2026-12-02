<?php

namespace App\Domain\Onvio;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Avisos do Onvio "não vistos" por usuário (número do sino e pop-up de alerta).
 *
 * - Visto é pessoal (usuarios.onvio_visto_em) e não tem relação com a conferência (lida/"Conferido").
 * - Não visto = aviso com ultimo_evento_em depois do visto do usuário.
 * - Marcar como visto guarda o evento mais novo já registrado (e não o relógio): o n8n lê a caixa a cada minuto e
 *   grava a data do e-mail, então um aviso recebido antes do clique e registrado depois continua aparecendo.
 * - Usuário sem valor (criado depois da coluna): começa em dia no primeiro acesso.
 */
class NotificacoesOnvio
{
    /** Rótulo do último evento (onvio_solicitacoes.ultimo_evento) para o pop-up. */
    public const EVENTOS = [
        'cadastrada' => 'Cadastrada',
        'tramite' => 'Nova movimentação',
        'concluida' => 'Concluída',
        'outro' => 'Verificar',
    ];

    public static function rotuloEvento(?string $evento): string
    {
        return self::EVENTOS[$evento] ?? 'Verificar';
    }

    /** Instante (texto do Postgres) até o qual o usuário já viu os avisos. */
    public function vistoEm(User $usuario): string
    {
        $visto = DB::table('usuarios')->where('id', $usuario->id)->value('onvio_visto_em');
        if ($visto === null) {
            DB::table('usuarios')->where('id', $usuario->id)->whereNull('onvio_visto_em')->update(['onvio_visto_em' => now()]);
            $visto = DB::table('usuarios')->where('id', $usuario->id)->value('onvio_visto_em');
        }

        return (string) $visto;
    }

    /**
     * Avisos com evento depois do visto do usuário. Quem já leu o visto no request (vistoEm) passa o valor para não
     * repetir o SELECT (o sino lê uma vez por render).
     */
    public function naoVistos(User $usuario, ?string $vistoEm = null): Builder
    {
        return DB::table('onvio_solicitacoes')->where('ultimo_evento_em', '>', $vistoEm ?? $this->vistoEm($usuario));
    }

    public function contarNaoVistos(User $usuario, ?string $vistoEm = null): int
    {
        return $this->naoVistos($usuario, $vistoEm)->count();
    }

    /**
     * Zera o número do sino só deste usuário: visto = evento mais novo registrado. Nunca volta para trás
     * (greatest ignora null); sem nenhum aviso registrado não há o que ver e o visto fica como está.
     */
    public function marcarVisto(User $usuario): void
    {
        DB::update(
            'UPDATE usuarios SET onvio_visto_em = greatest(onvio_visto_em, (SELECT max(ultimo_evento_em) FROM onvio_solicitacoes)) WHERE id = ?',
            [$usuario->id],
        );
    }
}
