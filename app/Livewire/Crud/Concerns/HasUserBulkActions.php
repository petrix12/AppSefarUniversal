<?php

namespace App\Livewire\Crud\Concerns;

use App\Services\UserBulkActions;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait HasUserBulkActions
{
    public array $selectedIds = [];
    #[Locked] public array $visiblePageIds = [];
    #[Locked] public array $bulkPreview = [];
    #[Locked] public array $bulkResult = [];
    public string $bulkOwnerId = '';
    public string $bulkListId = '';
    public string $bulkReason = '';
    public string $bulkExplanation = '';
    public string $bulkDeleteConfirmation = '';
    public bool $bulkConfirmed = false;

    public function updating($name): void
    {
        if ($name === 'search' || $name === 'perPage' || $name === 'entityType' || str_starts_with($name, 'filter') || str_starts_with($name, 'paginators.')) {
            $this->clearBulkSelection();
        }
    }

    public function updatingPaginators($page, $pageName): void { $this->clearBulkSelection(); }

    public function updatedSelectedIds(): void
    {
        if ($this->selectedIds) $this->validateBulkSelection();
        $this->closeBulkAction();
    }

    public function selectCurrentPage(): void
    {
        app(UserBulkActions::class)->authorize(auth()->user(), $this->entityType);
        $this->closeBulkAction();
        $this->selectedIds = $this->visiblePageIds;
    }

    public function clearBulkSelection(): void
    {
        $this->selectedIds = [];
        $this->closeBulkAction();
    }

    public function closeBulkAction(): void
    {
        $this->bulkPreview = [];
        $this->reset('bulkOwnerId', 'bulkListId', 'bulkReason', 'bulkExplanation', 'bulkDeleteConfirmation', 'bulkConfirmed');
        $this->resetValidation();
    }

    public function openBulkAction(string $action): void
    {
        $service = app(UserBulkActions::class);
        $service->authorize(auth()->user(), $this->entityType, $action);
        $ids = $this->validateBulkSelection();
        $targets = $service->targets(auth()->user(), $this->entityType, $ids);
        $this->closeBulkAction();
        $this->bulkPreview = ['id' => (string) Str::uuid(), 'action' => $action, 'entity' => $this->entityType, 'ids' => $ids,
            'contacts' => $targets->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])->all()];
    }

    public function executeBulkAction()
    {
        $service = app(UserBulkActions::class);
        $ids = $this->validateBulkSelection();
        $preview = $this->bulkPreview;
        abort_unless($preview && $preview['entity'] === $this->entityType && $preview['ids'] === $ids, 409, 'Prepara de nuevo la acción para esta selección.');
        $service->authorize(auth()->user(), $this->entityType, $preview['action']);
        if (!$this->bulkConfirmed) throw ValidationException::withMessages(['bulkConfirmed' => 'Revisa los destinatarios y confirma la acción.']);
        if ($preview['action'] === 'export') {
            $csv = $service->csv(auth()->user(), $this->entityType, $ids);
            $this->closeBulkAction();
            return response()->streamDownload(fn () => print($csv), 'seleccion-'.now()->format('Y-m-d-His').'.csv',
                ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
        }
        $this->bulkResult = $service->execute(auth()->user(), $this->entityType, $preview['action'], $ids, [
            'owner_id' => $this->bulkOwnerId, 'list_id' => $this->bulkListId, 'reason' => $this->bulkReason,
            'explanation' => $this->bulkExplanation, 'confirmation' => $this->bulkDeleteConfirmation, 'confirmed' => $this->bulkConfirmed,
        ], $preview['id']);
        $this->clearBulkSelection();
    }

    private function validateBulkSelection(): array
    {
        app(UserBulkActions::class)->authorize(auth()->user(), $this->entityType);
        Validator::make(['selectedIds' => $this->selectedIds], ['selectedIds' => 'required|array|min:1|max:'.UserBulkActions::MAX,
            'selectedIds.*' => 'required|integer|min:1|distinct'])->validate();
        $ids = array_map('intval', $this->selectedIds); sort($ids);
        if (array_diff($ids, $this->visiblePageIds)) throw ValidationException::withMessages(['selectedIds' => 'Solo puedes seleccionar registros de la página visible.']);
        return $ids;
    }

    private function refreshBulkSelection($users): bool
    {
        $service = app(UserBulkActions::class); $actor = auth()->user();
        $allowed = $service->allowed($actor, $this->entityType);
        $this->visiblePageIds = $allowed ? $users->filter(fn ($user) => $service->selectable($user, $actor))->pluck('id')->map(fn ($id) => (int) $id)->values()->all() : [];
        $selection = array_values(array_intersect($this->selectedIds, $this->visiblePageIds));
        if ($selection !== $this->selectedIds) {
            $errors = clone $this->getErrorBag();
            $this->selectedIds = $selection; $this->closeBulkAction();
            $this->setErrorBag($errors);
        }
        return $allowed;
    }
}
