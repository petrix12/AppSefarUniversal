<?php

namespace App\Http\Controllers;

use App\Models\DeploymentHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class DeployController extends Controller
{
    public function deploy(Request $request)
    {
        // Keep the lock outside the cache: optimize:clear runs during a deployment.
        $lock = fopen(storage_path('framework/deploy.lock'), 'c');
        if ($lock === false) {
            return response()->json(['message' => 'No se pudo obtener el bloqueo de despliegue.'], 503);
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return response()->json(['message' => 'Ya hay un despliegue en curso.'], 409);
        }

        try {
            return $this->performDeployment($request);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function performDeployment(Request $request)
    {
        $projectPath = base_path();

        $beforeHead = trim(shell_exec(
            "cd " . escapeshellarg($projectPath) . " && git rev-parse HEAD 2>&1"
        ));

        $gitOut = trim(shell_exec(
            "cd " . escapeshellarg($projectPath) . " && git pull 2>&1"
        ));

        $afterHead = trim(shell_exec(
            "cd " . escapeshellarg($projectPath) . " && git rev-parse HEAD 2>&1"
        ));

        $pulledNewChanges = ($beforeHead && $afterHead && $beforeHead !== $afterHead);

        $summary   = null;
        $mailSent  = false;
        $mailError = null;
        $modelUsed = null;
        $releaseVersion = null;
        $migrateOut = null;
        $migrateExitCode = null;
        $optimizeClearOut = null;
        $optimizeClearExitCode = null;
        $historyId = null;
        $historyError = null;

        if ($pulledNewChanges) {
            $releaseVersion = $this->releaseVersion($afterHead);

            [$migrateExitCode, $migrateOut] = $this->runArtisanCommand('migrate');
            [$optimizeClearExitCode, $optimizeClearOut] = $this->runArtisanCommand('optimize:clear');

            $changes = $this->getCodeChangesSummary($projectPath, $beforeHead, $afterHead);

            try {
                [$summary, $modelUsed] = $this->callOpenRouterSummary($changes, $releaseVersion);
            } catch (\Throwable $e) {
                Log::error('Error IA', ['msg' => $e->getMessage()]);
                $summary = $this->buildFallbackSummary($changes, $releaseVersion);
            }

            // Persist the exact text before sending mail. A mail transport
            // failure, timeout, or later deploy step must never lose the
            // release notes generated for the application history.
            $deployStatus = 'success';
            $history = null;

            try {
                $history = DeploymentHistory::create([
                    'version' => $releaseVersion,
                    'status' => $deployStatus,
                    'before_commit' => $beforeHead,
                    'after_commit' => $afterHead,
                    'git_output' => $gitOut,
                    'summary' => $summary,
                    'changes' => $changes,
                    'model_used' => $modelUsed,
                    'migrate_exit_code' => $migrateExitCode,
                    'migrate_output' => $migrateOut,
                    'optimize_exit_code' => $optimizeClearExitCode,
                    'optimize_output' => $optimizeClearOut,
                    'mail_sent' => false,
                    'deployed_at' => now(),
                ]);
                $historyId = $history->id;
            } catch (\Throwable $exception) {
                $historyError = $exception->getMessage();
                Log::error('No se pudo guardar el histórico del deploy antes de enviar el correo', [
                    'version' => $releaseVersion,
                    'message' => $historyError,
                ]);
            }

            try {
                $this->sendSummaryMail($summary, $modelUsed, $releaseVersion);
                $mailSent = true;
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
                Log::error('Error Mail', ['msg' => $mailError]);
            }

            if ($history) {
                try {
                    $history->update([
                        'mail_sent' => $mailSent,
                        'mail_error' => $mailError,
                    ]);
                } catch (\Throwable $exception) {
                    $historyError = $exception->getMessage();
                    Log::error('No se pudo actualizar el resultado del correo en el histórico del deploy', [
                        'deployment_history_id' => $history->id,
                        'message' => $historyError,
                    ]);
                }
            }
        }

        return response()->json([
            'ok'               => true,
            'changes_detected' => $pulledNewChanges,
            'model_used'       => $modelUsed,
            'version'          => $releaseVersion,
            'summary'          => $summary,
            'changes'          => $pulledNewChanges ? ($changes ?? null) : null,
            'mail_sent'        => $mailSent,
            'mail_error'       => $mailError,
            'history_id'       => $historyId,
            'history_error'    => $historyError,
            'migrate_exit_code' => $migrateExitCode,
            'migrate_output'   => $migrateOut,
            'optimize_exit_code' => $optimizeClearExitCode,
            'optimize_output'  => $optimizeClearOut,
        ]);
    }

    private function runArtisanCommand(string $command): array
    {
        try {
            // This method is reached only through the authenticated, locked deploy.
            // Production migrations must not stop at an interactive prompt.
            $exitCode = Artisan::call($command, $command === 'migrate' ? ['--force' => true] : []);

            return [$exitCode, trim(Artisan::output())];
        } catch (\Throwable $exception) {
            Log::error('Error ejecutando comando de despliegue', [
                'command' => "php artisan {$command}",
                'message' => $exception->getMessage(),
            ]);

            return [1, $exception->getMessage()];
        }
    }

    // ── Solo commits, sin ruido ───────────────────────────────
    private function getCodeChangesSummary(string $projectPath, string $beforeHead, string $afterHead): string
    {
        $range = escapeshellarg($beforeHead . '..' . $afterHead);

        // Lista de archivos con estado: A, M, D
        $nameStatusCmd = "cd " . escapeshellarg($projectPath)
            . " && git diff --name-status {$range} 2>&1";

        $nameStatusOutput = trim(shell_exec($nameStatusCmd)) ?: '';

        // Diff sin contexto:
        // -U0 => 0 líneas de contexto
        // --no-color => limpio
        // --no-ext-diff => evita herramientas externas
        $diffCmd = "cd " . escapeshellarg($projectPath)
            . " && git diff --unified=0 --no-color --no-ext-diff {$range} 2>&1";

        $diffOutput = trim(shell_exec($diffCmd)) ?: '';

        if ($nameStatusOutput === '' && $diffOutput === '') {
            return 'Sin cambios detectables entre commits.';
        }

        $files = [];
        foreach (preg_split('/\r\n|\r|\n/', $nameStatusOutput) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            [$status, $file] = array_pad(preg_split('/\s+/', $line, 2), 2, null);

            if (!$status || !$file) {
                continue;
            }

            $label = match (true) {
                str_starts_with($status, 'A') => 'CREADO',
                str_starts_with($status, 'M') => 'EDITADO',
                str_starts_with($status, 'D') => 'ELIMINADO',
                str_starts_with($status, 'R') => 'RENOMBRADO',
                default => $status,
            };

            $files[] = "[{$label}] {$file}";
        }

        $filteredDiffLines = [];
        $currentFile = null;

        foreach (preg_split('/\r\n|\r|\n/', $diffOutput) as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                $currentFile = null;
                continue;
            }

            if (str_starts_with($line, 'index ')) {
                continue;
            }

            if (str_starts_with($line, '--- ')) {
                continue;
            }

            if (str_starts_with($line, '+++ ')) {
                $filePath = preg_replace('#^\+\+\+ b/#', '', $line);
                $filePath = preg_replace('#^\+\+\+ /dev/null#', '/dev/null', $filePath);
                $currentFile = $filePath;
                $filteredDiffLines[] = "";
                $filteredDiffLines[] = "Archivo: {$currentFile}";
                continue;
            }

            if (str_starts_with($line, '@@')) {
                continue;
            }

            // Solo líneas reales agregadas/eliminadas
            if (
                str_starts_with($line, '+') &&
                !str_starts_with($line, '+++')
            ) {
                $filteredDiffLines[] = $line;
                continue;
            }

            if (
                str_starts_with($line, '-') &&
                !str_starts_with($line, '---')
            ) {
                $filteredDiffLines[] = $line;
                continue;
            }
        }

        $result = "ARCHIVOS CAMBIADOS:\n"
            . (!empty($files) ? implode("\n", $files) : 'Sin archivos listados.')
            . "\n\nCAMBIOS DE CÓDIGO:\n"
            . (!empty($filteredDiffLines) ? implode("\n", $filteredDiffLines) : 'Sin líneas agregadas o eliminadas.');

        return trim($result);
    }

    // ── Version del despliegue ────────────────────────────────
    private function releaseVersion(string $afterHead): string
    {
        $configuredVersion = trim((string) config('app.version', ''));

        if ($configuredVersion !== '') {
            return $configuredVersion;
        }

        $shortCommit = preg_match('/^[a-f0-9]{7,40}$/i', $afterHead)
            ? substr($afterHead, 0, 7)
            : 'local';

        return now()->format('Y.m.d.Hi') . '-' . $shortCommit;
    }

    // ── Prompt orientado a notas de version ───────────────────
    private function buildPrompt(string $changes, string $version): string
    {
        $appName = config('app.name', 'Sefar Universal');

        return <<<PROMPT
    Eres un experto en desarrollo de software. Recibes cambios reales de una aplicacion Laravel.

    Reglas estrictas:
    - Responde solo en texto plano.
    - No uses markdown, tablas, negritas, titulos con #, bloques de codigo ni enlaces.
    - No menciones hashes, commits, diffs ni el modelo.
    - No menciones nombres de archivos, rutas internas ni detalles de implementacion salvo que sean necesarios para entender el cambio.
    - No inventes funcionalidades.
    - No recortes ni reemplaces informacion con puntos suspensivos.
    - Incluye todos los cambios relevantes que puedas identificar.
    - Agrupa los cambios por modulo o area funcional.
    - Cada bullet debe tener un titulo breve y debajo una explicacion clara de una o dos frases.

    Usa exactamente este formato:

    Hola a todos,

    Les compartimos las novedades incluidas en la versión {$version} de la aplicación {$appName}:

    ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
    📌 MODULO — Tema del cambio
    ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

    • Titulo breve del cambio.
      Explicacion concreta del cambio y de su impacto practico para el usuario o el equipo.

    • Otro titulo breve.
      Explicacion concreta del cambio.

    ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

    Un saludo,
    Alejandro — Equipo Tech

    Usa tantas secciones y bullets como sean necesarios. Si no encuentras un emoji adecuado, usa 📌.

    Cambios analizados:

    {$changes}
    PROMPT;
    }

    // ── OpenRouter con fallback entre modelos ─────────────────
    private function callOpenRouterSummary(string $changes, string $version): array
    {
        $apiKey = config('services.openrouter.key');
        $processSettings = app(\App\Services\AiProcessSettingsService::class)->get('deployment_summary');

        if (! $apiKey) {
            throw new \Exception("Falta OPENROUTER_API_KEY");
        }

        $lastException = null;

        $models = array_values(array_unique(array_merge(
            [$processSettings['model']],
            $processSettings['fallback_models'] ?? []
        )));
        foreach ($models as $model) {
            try {
                $response = Http::timeout((int) $processSettings['timeout_seconds'])
                    ->withHeaders([
                        'Authorization' => "Bearer {$apiKey}",
                        'Content-Type'  => 'application/json',
                        'HTTP-Referer'  => config('app.url'),
                        'X-Title'       => config('app.name'),
                    ])
                    ->post((string) config('services.openrouter.url'), [
                        ...config('services.openrouter.request_options', []),
                        'model'       => $model,
                        'messages'    => [
                            [
                                'role'    => 'system',
                                'content' => 'Redacta notas de version en espanol para un correo de despliegue. Usa solo texto plano y respeta exactamente el formato solicitado.',
                            ],
                            [
                                'role'    => 'user',
                                'content' => $this->buildPrompt($changes, $version),
                            ],
                        ],
                        'temperature' => 0.1,  // Muy determinista para resumenes tecnicos
                        'max_tokens' => (int) $processSettings['max_tokens'],
                    ]);

                if (! $response->successful()) {
                    throw new \Exception("Error con modelo {$model}: " . $response->body());
                }

                $content = $this->normalizeReleaseNotes(
                    trim($response->json()['choices'][0]['message']['content'] ?? ''),
                    $version
                );

                if (empty($content)) {
                    throw new \Exception("Respuesta vacía del modelo {$model}");
                }

                Log::info('Deploy IA OK', ['model' => $model]);

                // Retorna [resumen, modelo_usado]
                return [$content, $model];

            } catch (\Throwable $e) {
                Log::warning("Falló modelo {$model}, intentando siguiente...", [
                    'error' => $e->getMessage(),
                ]);
                $lastException = $e;
            }
        }

        throw new \Exception(
            "Todos los modelos fallaron. Último error: " . $lastException?->getMessage()
        );
    }

    private function normalizeReleaseNotes(string $summary, string $version): string
    {
        $summary = str_replace(["\r\n", "\r"], "\n", trim($summary));
        $summary = preg_replace('/```.*?```/s', '', $summary) ?? $summary;
        $summary = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $summary) ?? $summary;
        $summary = str_replace(['**', '__', '`'], '', $summary);
        $summary = preg_replace('/^\s*#{1,6}\s*/m', '', $summary) ?? $summary;
        $summary = preg_replace("/\n{3,}/", "\n\n", $summary) ?? $summary;
        $summary = trim($summary);

        if ($summary === '') {
            return $this->buildFallbackSummary('', $version);
        }

        if (!str_starts_with($summary, 'Hola')) {
            $summary = $this->releaseIntro($version) . "\n\n" . $summary;
        }

        if (!str_contains($summary, 'Un saludo')) {
            $summary .= "\n\n━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\nUn saludo,\nAlejandro — Equipo Tech";
        }

        return $summary;
    }

    private function buildFallbackSummary(string $changes, string $version): string
    {
        $sections = [];

        foreach (preg_split('/\r\n|\r|\n/', $changes) ?: [] as $line) {
            $line = trim($line);

            if (!preg_match('/^\[(CREADO|EDITADO|ELIMINADO|RENOMBRADO)\]\s+(.+)$/', $line, $matches)) {
                continue;
            }

            $status = $matches[1];
            $file = $matches[2];
            $module = $this->moduleLabelForFile($file);

            $sections[$module][] = match ($status) {
                'CREADO' => "• Nuevo ajuste en {$module}.\n  Se incorporaron cambios nuevos en esta area para ampliar o completar el comportamiento disponible.",
                'ELIMINADO' => "• Limpieza en {$module}.\n  Se retiraron piezas que ya no forman parte del flujo actual, dejando el despliegue mas ordenado.",
                default => "• Actualizacion en {$module}.\n  Se aplicaron ajustes recientes en esta area para mantener la aplicacion al dia.",
            };

        }

        if (empty($sections)) {
            $sections['GENERAL — Actualizacion del sistema'][] =
                "• Ajustes generales del despliegue.\n  Se actualizaron cambios internos para dejar la aplicacion al dia.";
        }

        $body = $this->releaseIntro($version);

        foreach ($sections as $module => $items) {
            $body .= "\n\n━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
            $body .= "📌 {$module}\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";
            $body .= implode("\n\n", $items);
        }

        return $body . "\n\n━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\nUn saludo,\nAlejandro — Equipo Tech";
    }

    private function releaseIntro(string $version): string
    {
        $appName = config('app.name', 'Sefar Universal');

        return "Hola a todos,\n\nLes compartimos las novedades incluidas en la versión {$version} de la aplicación {$appName}:";
    }

    private function moduleLabelForFile(string $file): string
    {
        $file = strtolower($file);

        return match (true) {
            str_contains($file, 'task') => 'TAREAS — Gestion y reasignacion',
            str_contains($file, 'list') => 'LISTAS — Importacion y contactos',
            str_contains($file, 'teamleader') => 'TEAMLEADER — Sincronizacion',
            str_contains($file, 'deploy') => 'DEPLOY — Despliegues y notificaciones',
            str_contains($file, 'hubspot') => 'HUBSPOT — Propietarios y sincronizacion',
            str_contains($file, 'user') => 'USUARIOS — Gestion de representados',
            str_contains($file, 'migration') => 'BASE DE DATOS — Estructura',
            default => 'GENERAL — Actualizacion del sistema',
        };
    }

    // ── Mail con info del modelo usado ────────────────────────
    private function sendSummaryMail(string $summary, ?string $modelUsed, string $version): void
    {
        $recipients = [
            'jladera@sefarvzla.com',
            'crisantoantonio@gmail.com',
            'automatizacion@sefarvzla.com',
            'sistemascol@sefarvzla.com',
            'sistemasccs@sefarvzla.com',
        ];

        $data = [
            'appName' => config('app.name', 'App Sefar Universal'),
            'summary' => $summary,
            'notes' => $this->formatReleaseNotesForMail($summary),
            'version' => $version,
            'modelUsed' => $modelUsed,
            'generatedAt' => now(),
        ];

        Mail::send(['html' => 'mail.deploy-summary', 'text' => 'mail.deploy-summary-text'], $data, function ($message) use ($recipients, $version) {
            $message->to($recipients)
                    ->subject("Novedades App Sefar Universal - versión {$version}");
        });
    }

    private function formatReleaseNotesForMail(string $summary): array
    {
        $intro = [];
        $sections = [];
        $closing = [];
        $currentSection = null;
        $inClosing = false;

        foreach (preg_split('/\r\n|\r|\n/', trim($summary)) ?: [] as $rawLine) {
            $line = trim($rawLine);

            if ($line === '' || $this->isReleaseSeparator($line)) {
                continue;
            }

            if ($this->isReleaseClosingLine($line)) {
                $inClosing = true;
                $closing[] = $line;
                continue;
            }

            if ($inClosing) {
                $closing[] = $line;
                continue;
            }

            if ($this->isReleaseSectionTitle($line)) {
                if ($currentSection) {
                    $sections[] = $currentSection;
                }

                $currentSection = [
                    'title' => $this->cleanReleaseSectionTitle($line),
                    'items' => [],
                ];

                continue;
            }

            if ($this->isReleaseBulletLine($line)) {
                if (! $currentSection) {
                    $currentSection = [
                        'title' => 'General',
                        'items' => [],
                    ];
                }

                $currentSection['items'][] = [
                    'title' => $this->cleanReleaseBulletTitle($line),
                    'body' => '',
                ];

                continue;
            }

            if ($currentSection && ! empty($currentSection['items'])) {
                $lastIndex = array_key_last($currentSection['items']);
                $currentSection['items'][$lastIndex]['body'] = trim(
                    $currentSection['items'][$lastIndex]['body'] . ' ' . $line
                );

                continue;
            }

            $intro[] = $line;
        }

        if ($currentSection) {
            $sections[] = $currentSection;
        }

        if (empty($sections)) {
            $sections[] = [
                'title' => 'Resumen del despliegue',
                'items' => [
                    [
                        'title' => 'Novedades de la version.',
                        'body' => $summary,
                    ],
                ],
            ];
        }

        return [
            'intro' => $intro,
            'sections' => $sections,
            'closing' => $closing,
        ];
    }

    private function isReleaseSeparator(string $line): bool
    {
        $compact = preg_replace('/\s+/', '', $line) ?? $line;

        if (strlen($compact) < 12) {
            return false;
        }

        return (bool) preg_match('/^[\-=*_\.]+$/', $compact)
            || (bool) preg_match('/^[\x{2500}-\x{257F}]+$/u', $compact)
            || str_contains($compact, 'â”');
    }

    private function isReleaseClosingLine(string $line): bool
    {
        return str_starts_with($line, 'Un saludo');
    }

    private function isReleaseSectionTitle(string $line): bool
    {
        if ($this->isReleaseBulletLine($line)) {
            return false;
        }

        $cleanLine = $this->cleanReleaseSectionTitle($line);

        return str_contains($line, '📌')
            || str_contains($line, 'ðŸ“Œ')
            || (bool) preg_match('/^[A-Z0-9ÁÉÍÓÚÜÑ\s]{3,}\s*(?:—|â€”|-)\s+\S/u', $cleanLine)
            || (bool) preg_match('/^[A-Z0-9ÁÉÍÓÚÜÑ][A-Z0-9ÁÉÍÓÚÜÑ\s]{2,}$/u', $cleanLine);
    }

    private function isReleaseBulletLine(string $line): bool
    {
        return (bool) preg_match('/^(?:\x{2022}|â€¢|\-|\*)\s*/u', $line);
    }

    private function cleanReleaseSectionTitle(string $line): string
    {
        $line = str_replace(['📌', 'ðŸ“Œ'], '', $line);
        $line = preg_replace('/^[^\p{L}\p{N}]+/u', '', $line) ?? $line;

        return trim($line);
    }

    private function cleanReleaseBulletTitle(string $line): string
    {
        return trim(preg_replace('/^(?:\x{2022}|â€¢|\-|\*)\s*/u', '', $line) ?? $line);
    }
}
