<?php

namespace App\Domain\Acessorias;

use App\Domain\Prazos\Situacao;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

/**
 * Uma linha da conferência: empresa × serviço × competência, com o lado DP, o lado Acessórias e a situação.
 * Somente leitura: nada aqui altera o registro do DP.
 */
final readonly class LinhaConferencia
{
    public function __construct(
        // Empresa (cadastro atual)
        public int $empresaId,
        public string $codigo,
        public string $razaoSocial,
        /** CNPJ/CPF só dígitos; a tela oculta para o visualizador (§6b). */
        public ?string $documento,
        public string $tipoFolha,
        public ?int $analistaId,
        public ?string $analistaNome,
        /** sem_documento | documento_repetido | null */
        public ?string $problemaCadastro,
        public string $servico,
        // [DP] registro da competência (null = sem registro)
        public ?int $registroId,
        public ?string $status,
        public ?DateTimeImmutable $prazo,
        /** Calculado (§3): prazo < hoje e status não final. Nunca lido de coluna. */
        public bool $emAtraso,
        public ?DateTimeImmutable $dataConclusao,
        public ?int $responsavelId,
        public ?string $responsavelNome,
        public bool $competenciaFechada,
        // [ACS] consulta e fotografia
        /** Constante de ConsultaAcessorias (sem linha em acessorias_consultas = nao_consultada). */
        public string $consulta,
        public ?Carbon $consultadoEm,
        /** @var list<EntregaFotografia> */
        public array $entregas,
        // Cruzamento
        public ResultadoConferencia $resultado,
    ) {}

    public function situacao(): string
    {
        return $this->resultado->situacao;
    }

    /** Status do DP para exibição: "em_atraso" (calculado) ou o status gravado; null sem registro. */
    public function situacaoDp(): ?string
    {
        return $this->status === null ? null : ($this->emAtraso ? Situacao::EM_ATRASO : $this->status);
    }
}
