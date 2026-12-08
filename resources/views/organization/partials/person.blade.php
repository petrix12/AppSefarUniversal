<a class="organization-person {{ $leadership ? 'organization-person-leader' : '' }} {{ $position->is_vacant ? 'organization-person-vacant' : '' }}" href="{{ route('organization.show', $position) }}">
    <strong class="organization-role">{{ $position->title }}</strong>
    <span class="organization-name">{{ $position->occupant_name }}</span>
    @if($position->secondaryManager)
        <span class="organization-shared">Reporte compartido con {{ $position->secondaryManager->occupant_name }}</span>
    @endif
    <span class="organization-account">
        @if($position->is_vacant)
            <i class="fas fa-user-clock mr-1" aria-hidden="true"></i>Cargo por cubrir
        @elseif($position->user && $position->user->isInternalUser())
            <i class="fas fa-chart-bar mr-1" aria-hidden="true"></i>Ver indicadores
        @else
            <i class="fas fa-user-plus mr-1" aria-hidden="true"></i>Cuenta pendiente · Vincular
        @endif
    </span>
</a>
