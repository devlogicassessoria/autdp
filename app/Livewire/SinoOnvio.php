<?php

namespace App\Livewire;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Sino de notificações (topo): avisos do Onvio não conferidos e os últimos eventos. Atualiza a cada minuto.
 */
class SinoOnvio extends Component
{
    public function mount(): void
    {
        Gate::authorize('visualizar');
    }

    public function render()
    {
        Gate::authorize('visualizar');
        $naoConferidos = DB::table('integracao.onvio_solicitacoes')->where('lida', false);

        return view('livewire.sino-onvio', [
            'total' => (clone $naoConferidos)->count(),
            'ultimos' => $naoConferidos->orderByDesc('ultimo_evento_em')->limit(8)
                ->get(['onvio_id', 'tipo', 'cliente_onvio', 'status', 'ultimo_evento_em']),
        ]);
    }
}
