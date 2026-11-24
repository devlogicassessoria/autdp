<?php

namespace App\Domain\Solicitacoes;

use App\Domain\Prazos\CalendarioUtil;
use App\Domain\Prazos\Data;
use App\Domain\Prazos\PrazoSolicitacao;
use App\Models\Empresa;
use App\Models\Feriado;
use App\Models\User;
use App\Support\TextoLivre;
use InvalidArgumentException;

/**
 * Validações comuns à criação e à edição de solicitações (regras §5 e decisões de 23/11/2026).
 */
final class Regras
{
    public const TAMANHO_FUNCIONARIO = 150;

    public const TAMANHO_TITULO = 250;

    /** Prazo: 1º dia útil após o recebimento, ou após a documentação completa; null enquanto incompleta. */
    public static function prazo(string $recebidaEm, bool $completa, ?string $completaEm): ?string
    {
        return (new PrazoSolicitacao(new CalendarioUtil(Feriado::datas())))
            ->prazo($recebidaEm, $completa, $completaEm)?->format('Y-m-d');
    }

    public static function data(?string $valor, string $rotulo, string $hoje, ?string $minimo = null, ?string $rotuloMinimo = null): string
    {
        if ($valor === null || trim($valor) === '') {
            throw new SolicitacaoException("Informe {$rotulo}.");
        }
        try {
            $d = Data::de($valor);
        } catch (InvalidArgumentException) {
            throw new SolicitacaoException(ucfirst($rotulo).' inválida.');
        }
        if ($d > Data::de($hoje)) {
            throw new SolicitacaoException(ucfirst($rotulo).' não pode ser futura.');
        }
        if ($minimo !== null && $d < Data::de($minimo)) {
            throw new SolicitacaoException(ucfirst($rotulo)." não pode ser anterior {$rotuloMinimo}.");
        }

        return $d->format('Y-m-d');
    }

    public static function empresa(?int $id): Empresa
    {
        $empresa = $id === null ? null : Empresa::query()->whereKey($id)->where('ativo', true)->first();
        if ($empresa === null) {
            throw new SolicitacaoException('Escolha uma empresa ativa da carteira.');
        }

        return $empresa;
    }

    /**
     * Responsável padrão (§5): o analista da empresa, para todos os tipos, inclusive rescisão
     * (24/11/2026: deixou de existir o responsável separado para rescisões). O tipo fica na assinatura
     * para o caso de a regra voltar a variar por tipo.
     */
    public static function responsavelPadrao(string $tipo, Empresa $empresa): ?int
    {
        return $empresa->analista_id;
    }

    /** Responsável escolhido à mão: usuário ativo que pode editar. */
    public static function responsavelEscolhido(int $id): User
    {
        $u = User::query()->whereKey($id)->where('ativo', true)
            ->whereIn('papel', [User::PAPEL_GERENTE, User::PAPEL_COLABORADOR])->first();
        if ($u === null) {
            throw new SolicitacaoException('Responsável inválido: escolha um usuário ativo que possa editar.');
        }

        return $u;
    }

    /** Texto obrigatório ou opcional, com tamanho e filtro LGPD (senhas, logins, CID). */
    public static function texto(?string $valor, string $rotulo, ?int $tamanho = null, bool $obrigatorio = false): ?string
    {
        $valor = TextoLivre::normalizar($valor);
        if ($valor === null) {
            if ($obrigatorio) {
                throw new SolicitacaoException("Informe {$rotulo}.");
            }

            return null;
        }
        if ($tamanho !== null && mb_strlen($valor) > $tamanho) {
            throw new SolicitacaoException(ucfirst($rotulo).": use no máximo {$tamanho} caracteres.");
        }
        $problema = TextoLivre::problema($valor, ucfirst($rotulo));
        if ($problema !== null) {
            throw new SolicitacaoException($problema);
        }

        return $valor;
    }

    public static function canal(string $canal): string
    {
        if (! array_key_exists($canal, Catalogo::CANAIS)) {
            throw new SolicitacaoException('Canal inválido.');
        }

        return $canal;
    }

    public static function hoje(?string $hoje): string
    {
        return $hoje ?? now()->toDateString();
    }
}
