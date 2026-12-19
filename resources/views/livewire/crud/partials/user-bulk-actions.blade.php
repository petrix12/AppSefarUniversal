@if($bulkCanManage)
<link rel="stylesheet" href="{{ asset('css/user-bulk-actions.css') }}">
<section class="user-bulk-toolbar" aria-label="Selección y acciones masivas">
    <div class="user-bulk-selection">
        <strong aria-live="polite">{{ count($selectedIds) }} seleccionados</strong>
        <span>Solo en esta página · {{ count($visiblePageIds) }} disponibles</span>
        <div><button type="button" class="btn btn-sm btn-outline-primary" wire:click="selectCurrentPage" @disabled(!$visiblePageIds)>Seleccionar esta página</button>
        <button type="button" class="btn btn-sm btn-link" wire:click="clearBulkSelection" @disabled(!$selectedIds)>Quitar selección</button></div>
    </div>
    <div class="user-bulk-buttons">
        @foreach($bulkActions as $key=>$label)
            @if(($entityType === 'clients' || in_array($key,['export','delete'],true)) && (!in_array($key,['block','unblock'],true) || auth()->user()->hasRole('Administrador')))
                <button type="button" class="btn btn-sm {{ $key==='delete' ? 'btn-outline-danger' : 'btn-outline-primary' }}" wire:click="openBulkAction('{{ $key }}')" wire:loading.attr="disabled" @disabled(!$selectedIds)>{{ $label }}</button>
            @endif
        @endforeach
    </div>
</section>
@error('selectedIds')<div class="alert alert-danger m-3" role="alert">{{ $message }}</div>@enderror
@if($bulkResult)
<div class="alert alert-success m-3" role="status"><strong>{{ $bulkActions[$bulkResult['action']] }}:</strong> {{ $bulkResult['changed'] }} registros actualizados de {{ $bulkResult['selected'] }} seleccionados.@if($bulkResult['unchanged']) {{ $bulkResult['unchanged'] }} ya estaban en esa situación.@endif
    <small class="d-block">Operación {{ $bulkResult['id'] }}</small></div>
@endif
@if($bulkPreview)
<div class="user-bulk-backdrop"></div>
<section class="user-bulk-dialog" role="dialog" aria-modal="true" aria-labelledby="user-bulk-title" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.closeBulkAction()" x-init="$nextTick(() => $refs.heading.focus())">
    <header><div><span class="user-bulk-eyebrow">REVISAR SELECCIÓN</span><h3 id="user-bulk-title" tabindex="-1" x-ref="heading">{{ $bulkActions[$bulkPreview['action']] }}</h3><p>{{ count($bulkPreview['ids']) }} {{ $entityType==='clients'?'contactos y representados':'cuentas internas' }}</p></div>
        <button type="button" class="btn btn-light" wire:click="closeBulkAction" aria-label="Cerrar revisión">✕</button></header>
    <form wire:submit="executeBulkAction">
        <div class="user-bulk-body">
            @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
            <details open><summary>Registros incluidos</summary><ul class="user-bulk-contacts">@foreach($bulkPreview['contacts'] as $contact)<li><strong>{{ $contact['name'] }}</strong><span>{{ $contact['email'] }} · #{{ $contact['id'] }}</span></li>@endforeach</ul></details>
            @if($bulkPreview['action']==='reassign')
                <label for="bulk-owner">Nuevo asesor comercial</label><select id="bulk-owner" wire:model="bulkOwnerId" class="form-control" required><option value="">Selecciona un asesor</option>@foreach($bulkOwners as $owner)<option value="{{ $owner->id }}">{{ $owner->name }}</option>@endforeach</select>
                <p class="user-bulk-help">Asesores internos con Owner de HubSpot activo. Se conservará esta asignación frente al reparto automático.</p>
            @elseif($bulkPreview['action']==='list')
                <label for="bulk-list">Lista de destino</label><select id="bulk-list" wire:model="bulkListId" class="form-control" required><option value="">Selecciona una lista</option>@foreach($bulkLists as $list)<option value="{{ $list->id }}">{{ $list->name }}</option>@endforeach</select>
                <p class="user-bulk-help">Los miembros existentes conservan sus notas y su historial de contacto.</p>
            @elseif($bulkPreview['action']==='block')
                <label for="bulk-reason">Motivo del bloqueo</label><select id="bulk-reason" wire:model.live="bulkReason" class="form-control" required><option value="">Selecciona un motivo</option>@foreach($clientBlockReasons as $key=>$reason)<option value="{{ $key }}">{{ $reason }}</option>@endforeach</select>
                @if($bulkReason==='other')<label for="bulk-explanation">Explica el motivo</label><textarea id="bulk-explanation" wire:model="bulkExplanation" class="form-control" rows="3" maxlength="2000" required></textarea>@endif
                <p class="user-bulk-help">Se restringe el acceso a sus expedientes. Las marcas de las plataformas externas quedan pendientes de sincronización.</p>
            @elseif($bulkPreview['action']==='unblock')
                <label for="bulk-explanation">¿Cómo se resolvió la situación?</label><textarea id="bulk-explanation" wire:model="bulkExplanation" class="form-control" rows="3" minlength="10" maxlength="2000" required></textarea>
                <p class="user-bulk-help">Los bloqueos originados en HubSpot se comprueban antes de restaurar el acceso.</p>
            @elseif($bulkPreview['action']==='delete')
                <div class="alert alert-danger"><strong>Eliminación permanente.</strong> Se eliminarán estas cuentas y los registros asociados que dependan de ellas. Esta acción no tiene deshacer.</div>
                <label for="bulk-delete-confirmation">Escribe ELIMINAR {{ count($bulkPreview['ids']) }} para confirmar</label><input id="bulk-delete-confirmation" wire:model="bulkDeleteConfirmation" class="form-control" autocomplete="off" required>
            @else
                <p>Se descargará un archivo CSV con los registros seleccionados y sus datos de contacto.</p>
            @endif
            <label class="user-bulk-confirm"><input type="checkbox" wire:model.live="bulkConfirmed"> He revisado estos {{ count($bulkPreview['ids']) }} registros y confirmo la acción.</label>
        </div>
        <footer><button type="button" class="btn btn-outline-secondary" wire:click="closeBulkAction" wire:loading.attr="disabled">Cancelar</button>
            <button type="submit" class="btn {{ $bulkPreview['action']==='delete'?'btn-danger':'btn-primary' }}" wire:loading.attr="disabled" wire:target="executeBulkAction" @disabled(!$bulkConfirmed)>
                <span wire:loading.remove wire:target="executeBulkAction">{{ $bulkPreview['action']==='export'?'Descargar CSV':'Confirmar acción' }}</span><span wire:loading wire:target="executeBulkAction">Procesando…</span></button></footer>
    </form>
</section>
@endif
@endif
