@if(($cosViewRoleId ?? $rolId ?? null) !== 5)
    <section class="card cos-client-overview mb-4" aria-labelledby="client-overview-heading">
        <div class="card-body">
            <div class="row">
                <div class="{{ !auth()->user()->hasRole('Cliente') && $user->hasRole('Cliente') ? 'col-lg-5' : 'col-12' }}">
                    <div class="small text-muted mb-2">Datos del solicitante</div>
                    <h2 class="h5 font-weight-bold mb-3" id="client-overview-heading">{{ $user->name }}</h2>
                    <div class="cos-overview-contact mb-2">
                        <i class="fas fa-envelope text-muted mr-2" aria-hidden="true"></i>
                        @if($user->email)
                            <a href="mailto:{{ $user->email }}">{{ $user->email }}</a>
                        @else
                            <span class="text-muted">Sin correo registrado</span>
                        @endif
                    </div>
                    <div class="cos-overview-contact">
                        <i class="fas fa-phone text-muted mr-2" aria-hidden="true"></i>
                        @if($user->phone)
                            <a href="tel:{{ $user->phone }}">{{ $user->phone }}</a>
                        @else
                            <span class="text-muted">Sin teléfono registrado</span>
                        @endif
                    </div>
                </div>
                @if(!auth()->user()->hasRole('Cliente') && $user->hasRole('Cliente'))
                    <div class="col-lg-7">
                        @include('crud.users.partials.client-ownership', ['embeddedInOverview' => true])
                    </div>
                @endif
            </div>
        </div>
    </section>
@endif
