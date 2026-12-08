{{-- Indicação discreta de revisão interna revisada (02/12/2026) e auditada (08/12/2026), na lista/quadro.
     Parâmetros: $texto; $auditado (opcional). --}}
@php $dicaMarca = ! empty($auditado) ? 'Revisão interna — revisado e auditado' : 'Revisão interna — revisado'; @endphp
<span class="marca-revisado" role="img" title="{{ $dicaMarca }}" aria-label="{{ $dicaMarca }}">{{ $texto }}</span>
