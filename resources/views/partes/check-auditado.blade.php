{{-- Check "Auditado" e devolução pela auditoria (08/12/2026), no painel das Rotinas e das Solicitações.
     Só em empresa com auditor e com o status gravado em revisão interna.
     Parâmetros: $item (registro ou solicitação, com revisado_em, auditado_em, auditadoPor e empresa.auditor),
     $podeAuditar (auditor da empresa ou gerência), $rodada (contador #[Locked] incrementado a cada clique).
     wire:key com o estado e a rodada, como no "Revisado". --}}
@php
    $marcado = $item->auditado_em !== null;
    $revisado = $item->revisado_em !== null;
    $nomeAuditor = $item->empresa?->auditor?->nome ?? '—';
    // Por que a caixa está bloqueada (estado do item, não legenda): mostrado no passar do mouse.
    $bloqueio = ! $revisado ? 'Aguardando “Revisado”' : (! $podeAuditar ? "Só {$nomeAuditor} (auditor) ou a gerência marca" : null);
@endphp
<h2>Auditoria <small class="gravando-aviso" wire:loading wire:target="marcarAuditado,devolverAuditoria">gravando…</small></h2>
<div class="revisado" wire:key="auditado-{{ $item->id }}-{{ $marcado ? 1 : 0 }}-{{ $rodada }}" wire:loading.class="gravando" wire:target="marcarAuditado">
    <label class="opcao">
        <input type="checkbox" @checked($marcado) @disabled($bloqueio !== null) @if ($bloqueio) title="{{ $bloqueio }}" @endif
            wire:change="marcarAuditado($event.target.checked)"
            wire:loading.attr="disabled" wire:target="marcarAuditado">
        Auditado
    </label>
    @if ($marcado)
        <small class="suave">Auditado por {{ $item->auditadoPor?->nome ?? '—' }} em {{ $item->auditado_em->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</small>
    @elseif (! $revisado)
        <small class="suave">Aguardando “Revisado” · auditor: {{ $nomeAuditor }}</small>
    @else
        <small class="suave">Aguardando auditoria · auditor: {{ $nomeAuditor }}</small>
    @endif
</div>
@if ($podeAuditar)
    <div class="bloco">
        <label for="motivoDevolucao">Motivo da devolução</label>
        <input id="motivoDevolucao" type="text" wire:model="motivoDevolucao" maxlength="2000">
        <button type="button" class="secundario" wire:click="devolverAuditoria" wire:loading.attr="disabled" wire:target="devolverAuditoria"
            wire:confirm="Devolver para “em andamento”? “Revisado” e “Auditado” serão desmarcados.">Devolver</button>
    </div>
@endif
