    <div class="row">
        <div class="col-lg-4">
            <div class="card card-outline card-primary">
                <div class="card-header">
                    <h2 class="card-title">Nueva nota</h2>
                </div>
                <form method="POST" action="{{ route('crud.users.notes.store', $client) }}" @if($embedded) data-note-form @endif>
                    @csrf
                    <div class="card-body">
                        <p class="text-muted">Las notas son internas y se guardan con tu nombre y la fecha.</p>
                        <label for="client-note">Contenido de la nota</label>
                        <textarea id="client-note" name="note" rows="8"
                                  class="form-control @error('note') is-invalid @enderror"
                                  maxlength="{{ \App\Models\ClientNote::MAX_LENGTH }}"
                                  placeholder="Escribe una nota sobre este representado..." required>{{ old('note') }}</textarea>
                        @error('note')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="card-footer text-right">
                        <button type="submit" class="btn btn-primary">Guardar nota</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-lg-8">
            <h2 class="h5 mb-3">Notas del representado <span class="badge badge-secondary">{{ $notes->total() }}</span></h2>
            @forelse($notes as $note)
                <article class="card">
                    <div class="card-header d-flex justify-content-between flex-wrap">
                        <strong>{{ $note->author?->name ?? 'Usuario eliminado' }}</strong>
                        <time datetime="{{ $note->created_at->toIso8601String() }}" class="text-muted ml-2">
                            {{ $note->created_at->format('d/m/Y H:i') }}
                        </time>
                        @can('client-notes.delete')
                            <form method="POST" action="{{ route('crud.users.notes.destroy', [$client, $note]) }}" class="ml-auto"
                                  @if($embedded) data-note-form data-note-delete @else onsubmit="return confirm('¿Eliminar esta nota del representado?')" @endif>
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="Eliminar nota {{ $note->id }}">
                                    <i class="fas fa-trash-alt mr-1" aria-hidden="true"></i>Eliminar
                                </button>
                            </form>
                        @endcan
                    </div>
                    <div class="card-body" style="white-space:pre-wrap; overflow-wrap:anywhere;">{{ $note->note }}</div>
                </article>
            @empty
                <div class="card">
                    <div class="card-body text-muted">Aún no hay notas para este representado.</div>
                </div>
            @endforelse

            <div data-notes-pagination>{{ $notes->links() }}</div>
        </div>
    </div>
