<?php

namespace App\Domain\Acessorias;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Throwable;

/**
 * Lê os comentários crus de uma entrega do Acessórias (comments) e devolve eventos normalizados
 * (docs/regras-negocio.md §6c, "Visualização e linha do tempo" e "LGPD").
 *
 * Classe pura: sem banco, sem config, sem log. O texto cru só existe em memória aqui dentro.
 * LGPD: nada de nome, e-mail, telefone/WhatsApp, IP, nome de arquivo ou texto livre sai daqui —
 * nem em exceção (interpretar() nunca lança). Só datas, tipo, situações conhecidas, canal e "tem anexo".
 *
 * Formatos reconhecidos (cada comentário pode ter um cabeçalho e várias linhas "•"):
 *   Mudou o Status: de Pendente para Ent. antecipada. Anexo: x.pdf (IP: …) (e-Contínuo)
 *   Anexo: x.pdf (IP: …)
 *   • dd/mm/aaaa hh:mm:ss Guia enviada (via agendamento) para …
 *   • Guia enviada para … (E-mail: … / WhatsApp: …)          ← sem data: vale o Data do comentário
 *   • dd/mm/aaaa hh:mm:ss … acessou o arquivo (via link do e-mail) através do IP: …
 * Qualquer outra coisa vira "outro", só com a data. Evento sem data válida (nem na linha nem no comentário) é descartado.
 */
final class InterpretadorHistorico
{
    public const FUSO = 'America/Sao_Paulo';

    private const MARCADOR_LINHA = '•';

    /** @param mixed $comentarios lista "Comentarios" da entrega (cada item com Data e Texto) */
    public function interpretar(mixed $comentarios): HistoricoInterpretado
    {
        if (! is_array($comentarios)) {
            return new HistoricoInterpretado;
        }
        // Um único comentário pode vir como objeto (array associativo) em vez de lista: envolve em lista.
        if ($comentarios !== [] && ! array_is_list($comentarios)) {
            $comentarios = [$comentarios];
        }

        $eventos = [];
        foreach ($comentarios as $comentario) {
            try {
                foreach ($this->eventosDoComentario($comentario) as $evento) {
                    $eventos[] = $evento;
                }
            } catch (Throwable) {
                // Nunca repassa a exceção (poderia carregar o texto cru): o comentário é ignorado.
                continue;
            }
        }

        // usort é estável: eventos no mesmo instante mantêm a ordem do histórico.
        usort($eventos, fn (EventoHistorico $a, EventoHistorico $b) => $a->ocorridoEm <=> $b->ocorridoEm);

        return HistoricoInterpretado::deEventos($eventos);
    }

    /** @return list<EventoHistorico> */
    private function eventosDoComentario(mixed $comentario): array
    {
        if (! is_array($comentario)) {
            return [];
        }

        $base = self::dataDoComentario($comentario['Data'] ?? null);
        $texto = $comentario['Texto'] ?? null;
        if (! is_string($texto) || trim($texto) === '') {
            return [];
        }
        $texto = mb_scrub($texto, 'UTF-8');

        $eventos = [];
        foreach (explode(self::MARCADOR_LINHA, $texto) as $segmento) {
            $segmento = trim($segmento);
            if ($segmento === '') {
                continue;
            }
            [$data, $conteudo] = self::separarData($segmento);
            $quando = $data ?? $base;
            if ($quando === null) {
                continue;
            }
            $eventos[] = $this->classificar($quando, $conteudo);
        }

        return $eventos;
    }

    private function classificar(DateTimeImmutable $quando, string $texto): EventoHistorico
    {
        $comAnexo = preg_match('/\bAnexo\s*:/iu', $texto) === 1;

        if (preg_match('/Mudou\s+o\s+Status\s*:/iu', $texto) === 1) {
            [$de, $para] = self::statusDePara($texto);

            return new EventoHistorico($quando, EventoHistorico::STATUS, $de, $para, null, $comAnexo);
        }

        if (preg_match('/acessou\s+o\s+arquivo/iu', $texto) === 1) {
            $canal = preg_match('/via\s+link\s+do\s+e-?mail/iu', $texto) === 1 ? EventoHistorico::CANAL_LINK_EMAIL : null;

            return new EventoHistorico($quando, EventoHistorico::VISUALIZACAO, canal: $canal);
        }

        if (preg_match('/\bGuia\s+enviada\b/iu', $texto) === 1) {
            return new EventoHistorico($quando, EventoHistorico::ENVIO, canal: self::canalEnvio($texto));
        }

        if ($comAnexo) {
            return new EventoHistorico($quando, EventoHistorico::ANEXO, comAnexo: true);
        }

        return new EventoHistorico($quando, EventoHistorico::OUTRO);
    }

    private static function canalEnvio(string $texto): ?string
    {
        if (preg_match('/via\s+agendamento/iu', $texto) === 1) {
            return EventoHistorico::CANAL_AGENDAMENTO;
        }
        $email = preg_match('/\bE-?mail\s*:/iu', $texto) === 1;
        $whatsapp = preg_match('/\bWhats\s*App\s*:/iu', $texto) === 1;

        return match (true) {
            $email && $whatsapp => EventoHistorico::CANAL_EMAIL_WHATSAPP,
            $email => EventoHistorico::CANAL_EMAIL,
            $whatsapp => EventoHistorico::CANAL_WHATSAPP,
            default => null,
        };
    }

    /**
     * Situações de → para, só se forem valores conhecidos (StatusAcessorias::GRUPOS); senão null (nada de texto livre).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function statusDePara(string $texto): array
    {
        $conhecidos = array_keys(StatusAcessorias::GRUPOS);
        usort($conhecidos, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        $alternativas = implode('|', array_map(fn (string $s) => preg_quote($s, '/'), $conhecidos));

        if (preg_match('/Mudou\s+o\s+Status\s*:\s*de\s+('.$alternativas.')\s+para\s+('.$alternativas.')(?![\p{L}\p{N}])/iu', $texto, $m) !== 1) {
            return [null, null];
        }

        return [self::canonico($m[1], $conhecidos), self::canonico($m[2], $conhecidos)];
    }

    /** @param list<string> $conhecidos */
    private static function canonico(string $valor, array $conhecidos): ?string
    {
        foreach ($conhecidos as $status) {
            if (mb_strtolower($status) === mb_strtolower($valor)) {
                return $status;
            }
        }

        return null;
    }

    /**
     * Data dd/mm/aaaa hh:mm:ss no início da linha. Data no formato mas inválida (ex. 31/02) = sem data.
     *
     * @return array{0: ?DateTimeImmutable, 1: string} [data, resto do texto]
     */
    private static function separarData(string $segmento): array
    {
        if (preg_match('/^(\d{2}\/\d{2}\/\d{4}\s+\d{2}:\d{2}:\d{2})\b\s*(.*)$/su', $segmento, $m) !== 1) {
            return [null, $segmento];
        }

        return [self::criar('d/m/Y H:i:s', (string) preg_replace('/\s+/', ' ', $m[1])), $m[2]];
    }

    /** Data do comentário: 'YYYY-MM-DD HH:MM:SS' em São Paulo. */
    private static function dataDoComentario(mixed $valor): ?DateTimeImmutable
    {
        return is_string($valor) ? self::criar('Y-m-d H:i:s', trim($valor)) : null;
    }

    private static function criar(string $formato, string $valor): ?DateTimeImmutable
    {
        if ($valor === '' || str_starts_with($valor, '0000') || str_contains($valor, '/0000 ')) {
            return null;
        }
        try {
            $data = CarbonImmutable::createFromFormat('!'.$formato, $valor, self::FUSO);
        } catch (Throwable) {
            return null;
        }

        // Rejeita datas "corrigidas" pelo PHP (ex.: 31/02 → 03/03).
        return $data instanceof DateTimeImmutable && $data->format($formato) === $valor ? $data : null;
    }
}
