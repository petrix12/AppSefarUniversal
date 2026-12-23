                    @if(!auth()->user()->hasRole('Cliente') && $user->hasRole('Cliente'))
                    <section class="{{ ($embeddedInOverview ?? false) ? 'cos-overview-owner' : 'card border-primary mb-4' }}" id="client-ownership" aria-labelledby="client-ownership-heading">
                        <div class="{{ ($embeddedInOverview ?? false) ? 'mb-2' : 'card-header bg-light' }}">
                            <h3 class="h6 font-weight-bold mb-0" id="client-ownership-heading"><i class="fas fa-user-tag text-primary mr-2"></i>Usuario asignado</h3>
                        </div>
                        <div class="{{ ($embeddedInOverview ?? false) ? '' : 'card-body' }}">
                            <div class="mb-3">
                                <strong>Actual:</strong> {{ $user->owner?->name ?? ($user->relationLoaded('hubspotOwnerRecord') ? $user->hubspotOwnerRecord?->name : null) ?? 'Sin propietario asignado' }}
                                @if($user->owner?->email)<span class="text-muted">({{ $user->owner->email }})</span>@endif
                            </div>
                            @if(app(\App\Services\ClientOwnershipService::class)->canAssign(auth()->user(), $user))
                            <form method="POST" action="{{ route('client-ownership.assign', $user) }}" class="row align-items-end">
                                @csrf
                                @method('PATCH')
                                <div class="form-group col-lg-8 mb-2">
                                    <label for="client_owner_user_id">Seleccionar propietario</label>
                                    <select name="owner_user_id" id="client_owner_user_id" class="form-control" required>
                                        <option value="">Buscar por nombre o correo...</option>
                                        @foreach($ownerOptions as $ownerOption)
                                            <option value="{{ $ownerOption->user_id }}" @selected((int) ($user->owner_id ?? 0) === (int) $ownerOption->user_id)>
                                                {{ $ownerOption->user_name }} · {{ $ownerOption->user_email }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-lg-4 mb-2">
                                    <button type="submit" class="btn btn-primary btn-block" @disabled($ownerOptions->isEmpty())><i class="fas fa-save mr-1"></i>Guardar propietario</button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('client-ownership.random', $user) }}" class="mt-2">
                                @csrf
                                <button type="submit" class="btn btn-outline-secondary btn-sm" @disabled($ownerOptions->isEmpty())><i class="fas fa-random mr-1"></i>Asignar aleatoriamente</button>
                            </form>
                            @if($ownerOptions->isEmpty())<div class="alert alert-warning mt-3 mb-0">No hay propietarios activos disponibles para asignar.</div>@endif
                            @endif
                        </div>
                    </section>
                    @endif

