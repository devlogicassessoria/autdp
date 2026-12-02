<?php

namespace App\Livewire;

use App\Domain\Onvio\NotificacoesOnvio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Sino de notificações (topo, todas as telas com o layout).
 * - Número: avisos do Onvio com evento novo desde a última vez que ESTE usuário visualizou (clicar no sino ou abrir
 *   a tela do Onvio). A lista do menu continua sendo a dos não conferidos (a conferência fica na tela do Onvio).
 * - Pop-up de alerta: aviso novo detectado na atualização automática (a cada 30s) ou, na primeira tela da sessão,
 *   se houver não vistos. Não repete os mesmos avisos: a sessão guarda o evento mais novo já alertado.
 * - Atualiza também na hora em que a própria tela confere um aviso (evento "onvio-atualizado").
 */
class SinoOnvio extends Component
{
    public const INTERVALO_POLL = 30;

    /** Chave da sessão com o ultimo_evento_em mais novo já mostrado em pop-up. */
    public const SESSAO_ALERTA = 'onvio_alerta_em';

    private const ITENS_ALERTA = 3;

    #[Locked]
    public bool $alertaAberto = false;

    /** O pop-up aberto mostra os não vistos com evento depois disto (null = todos os não vistos). */
    #[Locked]
    public ?string $alertaDesde = null;

    /** Sino dentro da tela Pendências do Onvio: quem está olhando a lista já está vendo os avisos. */
    #[Locked]
    public bool $naTelaOnvio = false;

    public function mount(?bool $naTelaOnvio = null): void
    {
        Gate::authorize('visualizar');
        $this->naTelaOnvio = $naTelaOnvio ?? request()->routeIs('onvio');
    }

    /** Outro componente da página conferiu/vinculou um aviso: só re-renderiza com a contagem nova. */
    #[On('onvio-atualizado')]
    public function atualizar(): void {}

    /** Clique no sino: conta como visualizado (só para este usuário) e fecha o pop-up. */
    public function marcarVisto(NotificacoesOnvio $notificacoes): void
    {
        Gate::authorize('visualizar');
        $notificacoes->marcarVisto(auth()->user());
        $this->fecharAlerta();
    }

    public function fecharAlerta(): void
    {
        $this->alertaAberto = false;
        $this->alertaDesde = null;
    }

    /** Abre o pop-up se houver não visto ainda não alertado nesta sessão; com ele aberto, acrescenta os que chegarem. */
    private function verificarAlerta(NotificacoesOnvio $notificacoes, string $vistoEm): void
    {
        $sessao = session();
        $marca = $sessao->get(self::SESSAO_ALERTA);   // null = primeira tela da sessão
        $novos = $notificacoes->naoVistos(auth()->user(), $vistoEm)
            ->when($marca !== null, fn ($q) => $q->where('ultimo_evento_em', '>', $marca));
        $maisNovo = $novos->max('ultimo_evento_em');

        if ($maisNovo === null) {
            if ($marca === null) {
                $sessao->put(self::SESSAO_ALERTA, $vistoEm);
            }

            return;
        }

        if (! $this->alertaAberto) {
            $this->alertaAberto = true;
            $this->alertaDesde = $marca;
        }
        $sessao->put(self::SESSAO_ALERTA, (string) $maisNovo);
    }

    public function render(NotificacoesOnvio $notificacoes)
    {
        Gate::authorize('visualizar');
        $usuario = auth()->user();
        if ($this->naTelaOnvio) {
            // A tela do Onvio também marca a cada atualização; aqui evita o pop-up se o sino atualizar antes dela.
            $notificacoes->marcarVisto($usuario);
        }
        $vistoEm = $notificacoes->vistoEm($usuario);   // um SELECT por render
        $this->verificarAlerta($notificacoes, $vistoEm);

        $alerta = null;
        if ($this->alertaAberto) {
            $avisos = $notificacoes->naoVistos($usuario, $vistoEm)
                ->when($this->alertaDesde !== null, fn ($q) => $q->where('ultimo_evento_em', '>', $this->alertaDesde));
            $total = (clone $avisos)->count();
            if ($total === 0) {
                $this->fecharAlerta();   // visualizado em outra aba
            } else {
                $itens = $avisos->orderByDesc('ultimo_evento_em')->limit(self::ITENS_ALERTA)
                    ->get(['onvio_id', 'tipo', 'cliente_onvio', 'ultimo_evento', 'ultimo_evento_em']);   // sem título: pode ter nome de empregado
                $alerta = [
                    'total' => $total,
                    'itens' => $itens,
                    'chave' => (string) $itens->first()->ultimo_evento_em,
                    'link' => $total === 1 ? route('onvio', ['onvio' => $itens->first()->onvio_id]) : route('onvio', ['situacao' => 'nao_conferidas']),
                ];
            }
        }

        $naoConferidos = DB::table('onvio_solicitacoes')->where('lida', false);

        return view('livewire.sino-onvio', [
            'naoVistos' => $notificacoes->contarNaoVistos($usuario, $vistoEm),
            'naoConferidos' => (clone $naoConferidos)->count(),
            'ultimos' => $naoConferidos->orderByDesc('ultimo_evento_em')->limit(8)
                ->get(['onvio_id', 'tipo', 'cliente_onvio', 'status', 'ultimo_evento_em']),
            'alerta' => $alerta,
        ]);
    }
}
