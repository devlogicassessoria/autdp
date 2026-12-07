<?php

namespace App\Domain\Equipe;

use App\Domain\Rotinas\Visibilidade;
use App\Models\Historico;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Visibilidade por usuário × serviço nas Rotinas (decisão de 07/12/2026, regras §3). Só a gerência altera;
 * o gerente não pode ser restringido. "padrao" apaga a configuração (volta ao padrão do papel).
 * Toda alteração gera linha em historico (entidade "usuario", ação "visibilidade") com o antes e o depois.
 */
class ConfigurarVisibilidade
{
    public const PADRAO = 'padrao';

    /**
     * @param  array<string, string>  $escolhas  servico_codigo → padrao|todas|carteira|nenhuma
     * @return int quantidade de serviços alterados
     */
    public function salvar(User $usuario, array $escolhas, User $autor): int
    {
        if (! $autor->ativo || ! $autor->isGerente()) {
            throw new DomainException('Só a gerência altera a visibilidade.');
        }
        if ($usuario->isGerente()) {
            throw new DomainException('O gerente vê sempre todas as rotinas.');
        }
        $servicos = DB::table('servicos')->pluck('codigo')->all();
        foreach ($escolhas as $servico => $escopo) {
            if (! in_array($servico, $servicos, true)) {
                throw new DomainException("Serviço desconhecido: {$servico}.");
            }
            if ($escopo !== self::PADRAO && ! in_array($escopo, Visibilidade::ESCOPOS, true)) {
                throw new DomainException('Escolha uma opção válida para cada serviço.');
            }
        }

        $alterados = DB::transaction(function () use ($usuario, $escolhas, $autor) {
            DB::table('usuarios')->where('id', $usuario->id)->lockForUpdate()->first();
            $atuais = DB::table('usuario_visibilidade')->where('usuario_id', $usuario->id)->pluck('escopo', 'servico_codigo')->all();
            $anterior = [];
            $novo = [];
            foreach ($escolhas as $servico => $escopo) {
                $antes = $atuais[$servico] ?? self::PADRAO;
                if ($antes === $escopo) {
                    continue;
                }
                $anterior[$servico] = $antes;
                $novo[$servico] = $escopo;
                if ($escopo === self::PADRAO) {
                    DB::table('usuario_visibilidade')->where('usuario_id', $usuario->id)->where('servico_codigo', $servico)->delete();
                } else {
                    DB::table('usuario_visibilidade')->upsert(
                        [['usuario_id' => $usuario->id, 'servico_codigo' => $servico, 'escopo' => $escopo, 'atualizado_em' => now()]],
                        ['usuario_id', 'servico_codigo'], ['escopo', 'atualizado_em'],
                    );
                }
            }
            if ($novo !== []) {
                Historico::registrar('usuario', $usuario->id, 'visibilidade', $anterior, $novo, $autor->id);
            }

            return count($novo);
        });

        Visibilidade::esquecer();

        return $alterados;
    }
}
