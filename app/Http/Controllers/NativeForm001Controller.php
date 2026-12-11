<?php

namespace App\Http\Controllers;

use App\Http\Requests\NativeForm001Request;
use App\Models\Form001Submission;
use App\Models\User;
use App\Services\CommunicationAccess;
use App\Services\NativeForm001SchemaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class NativeForm001Controller extends Controller
{
    public function __construct(private NativeForm001SchemaService $schemas) {}

    public function show(Request $request)
    {
        abort_unless($request->user()?->hasRole('Cliente'), 403);
        $this->ensureStorageReady();
        $forms = $this->schemas->formsFor($request->user());
        $formId = (string) $request->query('form_id', $forms[0]['form_id'] ?? '');
        $form = collect($forms)->firstWhere('form_id', $formId);
        abort_if(! $form, 404);
        $existing = Form001Submission::where('user_id', $request->user()->id)->where('form_id', $form['form_id'])->latest('id')->first();
        return response()->view('clientes.form001-native', compact('form', 'forms', 'existing'))->header('Cache-Control', 'private, no-store, no-cache, must-revalidate')->header('Pragma', 'no-cache');
    }

    public function store(NativeForm001Request $request)
    {
        $this->ensureStorageReady();
        $user = $request->user();
        $forms = $this->schemas->formsFor($user);
        $form = collect($forms)->firstWhere('form_id', $request->validated('form_id'));
        abort_if(! $form, 404);
        abort_unless(hash_equals($form['schema_hash'], $request->validated('schema_hash')), 409, 'El formulario cambió. Recarga la página antes de enviarlo.');
        $uploads = $request->file('uploads', []);
        try {
            $responses = $this->schemas->validateValues($form['fields'], $request->input('responses', []), $uploads,$form['fixed_values']??[]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['responses' => $exception->getMessage()]);
        }

        $payloadHash = $this->payloadHash($form, $responses, $uploads);
        $existing = Form001Submission::where('user_id', $user->id)->where('idempotency_key', $request->validated('idempotency_key'))->first();
        if ($existing) return $this->existingSubmissionResponse($existing, $payloadHash);

        $storedPaths = [];
        try {
            $fileDetails = [];
            foreach ($uploads as $field => $file) {
                abort_unless(in_array($file->getMimeType(), ['application/pdf', 'image/jpeg', 'image/png'], true), 422, 'Tipo de archivo no permitido.');
                $path = $file->store('form001/'.$user->id, 'local');
                $storedPaths[] = $path;
                $fileDetails[$field] = [
                    'path' => $path,
                    'name' => basename($file->getClientOriginalName()),
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ];
            }
            $submission = DB::transaction(fn () => Form001Submission::create([
                'user_id' => $user->id,
                'form_id' => $form['form_id'],
                'schema_hash' => $form['schema_hash'],
                'schema_snapshot' => $form['schema'],
                'payload_hash' => $payloadHash,
                'idempotency_key' => $request->validated('idempotency_key'),
                'responses' => $responses,
                'files' => $fileDetails,
                'status' => 'received_pending_validation',
            ]));
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) Storage::disk('local')->delete($path);
            if ($exception instanceof \Illuminate\Database\QueryException) {
                $existing = Form001Submission::where('user_id', $user->id)->where('idempotency_key', $request->validated('idempotency_key'))->first();
                if ($existing) return $this->existingSubmissionResponse($existing, $payloadHash);
            }
            throw $exception;
        }

        return redirect()->route('clientes.form001-native', ['form_id' => $submission->form_id])->with('success', 'Formulario recibido en App. Está pendiente de validación; tu registro todavía no se ha completado.');
    }

    public function download(Request $request, int $submission, string $field)
    {
        $this->ensureStorageReady();
        $submission = Form001Submission::findOrFail($submission);
        $actor = $request->user();
        abort_unless($actor && ((int) $actor->id === (int) $submission->user_id || app(CommunicationAccess::class)->administrator($actor)), 403);
        $file = $submission->files[$field] ?? null;
        abort_unless(is_array($file) && isset($file['path']) && Storage::disk('local')->exists($file['path']), 404);
        $response = Storage::disk('local')->download($file['path'], $file['name'] ?? 'documento');
        $response->headers->add(['Cache-Control' => 'private, no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache']);
        return $response;
    }

    private function ensureStorageReady(): void
    {
        abort_unless(Schema::hasTable('form001_submissions'), 503, 'El formulario todavía no está disponible.');
    }

    private function payloadHash(array $form, array $responses, array $uploads): string
    {
        $fileHashes = [];
        foreach ($uploads as $name => $file) $fileHashes[$name] = hash_file('sha256', $file->getRealPath());
        ksort($fileHashes);
        ksort($responses);
        return hash('sha256', json_encode(['form_id' => $form['form_id'], 'schema_hash' => $form['schema_hash'], 'responses' => $responses, 'files' => $fileHashes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function existingSubmissionResponse(Form001Submission $existing, string $payloadHash)
    {
        abort_unless(hash_equals((string) $existing->payload_hash, $payloadHash), 409, 'La clave de envío ya se usó con otros datos.');
        return redirect()->route('clientes.form001-native', ['form_id' => $existing->form_id])->with('success', 'Tu formulario ya fue recibido en App. Está pendiente de validación.');
    }

    public function review(Request $request, User $user)
    {
        abort_unless($request->user() && app(CommunicationAccess::class)->administrator($request->user()), 403);
        $this->ensureStorageReady();
        abort_unless($user->hasRole('Cliente'), 404);
        $submissions = Form001Submission::where('user_id', $user->id)->latest()->get();
        return response()->view('clientes.form001-native-review', compact('user', 'submissions'))->header('Cache-Control', 'private, no-store, no-cache, must-revalidate')->header('Pragma', 'no-cache');
    }
}
