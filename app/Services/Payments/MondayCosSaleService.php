<?php

namespace App\Services\Payments;

use App\Models\{Compras, Factura, QuickPayment, QuickPaymentAllocation};
use App\Services\{MondayApiClient, QuickPaymentCheckout, TeamleaderPhasePaymentService};
use Illuminate\Support\Facades\{DB, Http, Log, Schema};
use Illuminate\Support\Str;

/** Records confirmed receipts for reconciliation. Never charges or reconciles money. */
class MondayCosSaleService
{
    public function __construct(private MondayApiClient $monday) {}

    public function context(Factura $invoice): array
    {
        $quickReceipts = Compras::where('hash_factura', $invoice->hash_factura)->where('source', 'quick_payment')->get();
        if ($quickReceipts->isNotEmpty()) return $this->quickPaymentContext($invoice, $quickReceipts);
        if (Schema::hasTable('quick_payment_allocations')) {
            $declared = $invoice->met === 'stripe' && filled($invoice->idcharge)
                ? QuickPayment::where('payment_intent_id', $invoice->idcharge)->first() : null;
            if (data_get($declared?->payment_details, 'beneficiary_type') === 'group'
                || QuickPaymentAllocation::where('factura_id', $invoice->id)->exists()) {
                throw new PaymentSyncReviewException('Falta el recibo de la asignación grupal.');
            }
        }
        if (blank($invoice->hash_factura) || !in_array($invoice->met, ['stripe', 'paypal'], true) || blank($invoice->idcharge)
            || Factura::where('met', $invoice->met)->where('idcharge', $invoice->idcharge)->count() !== 1) {
            throw new PaymentSyncReviewException('Falta una transacción única de Stripe o PayPal para este comprobante.');
        }
        if (Factura::where('hash_factura', $invoice->hash_factura)->count() !== 1) {
            throw new PaymentSyncReviewException('El comprobante no tiene una referencia local única.');
        }
        $purchases = Compras::where('hash_factura', $invoice->hash_factura)->orderBy('id')->get()
            ->reject(fn ($p) => in_array($p->source, [TeamleaderPhasePaymentService::PURCHASE_SOURCE, TeamleaderPhasePaymentService::HISTORY_SOURCE], true));
        if ($purchases->isEmpty() || $purchases->contains(fn ($p) => !$p->pagado || $p->id_user != $invoice->id_cliente || $p->monto <= 0
            || !in_array($p->source, [null, 'legacy', TeamleaderPhasePaymentService::INSTALLMENT_SOURCE], true)
            || strtoupper((string) data_get($p->metadata, 'display_currency', data_get($p->metadata, 'pricing.currency', 'EUR'))) !== 'EUR'
            || (filled(data_get($p->metadata, 'gateway_reference')) && data_get($p->metadata, 'gateway_reference') !== $invoice->idcharge))) {
            throw new PaymentSyncReviewException('Revise titularidad, moneda, importes y confirmación de las compras del comprobante.');
        }
        $user = $invoice->user;
        if (!$user) throw new PaymentSyncReviewException('El comprobante no tiene un representado disponible.');
        $amount = round($purchases->sum('monto'), 2);
        $services = $purchases->map(fn ($p) => $p->descripcion ?: $p->servicio_hs_id ?: 'Pago COS')->unique()->implode(', ');
        $labels = $purchases->map(function ($p) {
            if ($p->source === TeamleaderPhasePaymentService::INSTALLMENT_SOURCE) {
                return match ((int) data_get($p->metadata, 'phase', $p->phasenum)) {
                    98 => 'Carta De Naturaleza', 99 => 'Certificado FCJE', default => null,
                };
            }
            return match ($p->servicio_hs_id) {
                'Auditoría de Expedientes' => 'Auditoría de Expedientes',
                'Española Sefardi' => 'Carta de Naturaleza Sefardí',
                'Portuguesa Sefardi' => 'Sefardí Portugal',
                'Italiana' => 'Nacionalidad Italiana',
                default => null,
            };
        })->filter()->unique()->values()->all();
        $columns = [
            'text_mkqswz4p' => $user->name, 'text_mkzaptd3' => $user->passport ?: 'N/A',
            'date' => ($purchases->first()->paid_at ?: $invoice->created_at)->copy()->timezone('America/Caracas')->toDateString(),
            'text_mkrd13sa' => $invoice->met === 'stripe' ? 'Stripe' : 'PayPal',
            'numeric_mkqsn730' => $amount, 'text_mkzawh2z' => 'EUR',
            'text_mkzc4b4h' => (string) $invoice->id,
            'text_mkza4s9z' => 'ID Pago: '.$invoice->idcharge.' | Comprobante App: '.$invoice->id.' | Servicios: '.$services,
        ];
        if ($labels) $columns['dropdown_mkt4dwyq'] = ['labels' => $labels];
        $board = (string) config('services.monday.sales_board_id', '18393840903');
        $group = (string) config('services.monday.sales_group_id', 'group_mkzadajd');
        if (!ctype_digit($board) || blank($group)) throw new PaymentSyncReviewException('Falta el destino de conciliación de Monday.');
        return ['invoice' => $invoice, 'anchor' => $purchases->first(), 'purchases' => $purchases,
            'board_id' => $board, 'group_id' => $group, 'columns' => $columns,
            'name' => Str::limit($services.' · '.$user->name, 250, ''),
            'reference' => (string) $invoice->idcharge, 'amount' => $amount, 'currency' => 'EUR'];
    }

    private function quickPaymentContext(Factura $invoice, $receipts): array
    {
        if (blank($invoice->hash_factura) || $invoice->met !== 'stripe' || blank($invoice->idcharge)
            || Factura::where('hash_factura', $invoice->hash_factura)->count() !== 1
            || $receipts->count() !== 1) {
            throw new PaymentSyncReviewException('El pago rápido no tiene un comprobante y recibo únicos.');
        }
        $receipt = $receipts->first();
        $rows = Compras::where('hash_factura', $invoice->hash_factura)->get();
        if ($rows->count() !== 1 || (int) $receipt->pagado !== 1 || (int) $receipt->id_user !== (int) $invoice->id_cliente
            || round((float) $receipt->monto, 2) <= 0) {
            throw new PaymentSyncReviewException('El recibo de pago rápido no coincide con el titular o es ambiguo.');
        }
        $paymentId = data_get($receipt->metadata, 'quick_payment_id');
        $validPaymentId = is_int($paymentId) || (is_string($paymentId) && ctype_digit($paymentId));
        $payment = $validPaymentId ? QuickPayment::find($paymentId) : null;
        if (!$payment || $payment->status !== 'paid' || $payment->stripe_mode !== 'live'
            || app(QuickPaymentCheckout::class)->mode() !== 'live' || $payment->currency !== 'EUR'
            || !preg_match('/^pi_[A-Za-z0-9]+$/D', (string) $payment->payment_intent_id)
            || $payment->payment_intent_id !== $invoice->idcharge
            || (int) $payment->amount_minor <= 0
            || data_get($receipt->metadata, 'gateway_reference') !== $payment->payment_intent_id
            || strtoupper((string) data_get($receipt->metadata, 'display_currency')) !== 'EUR') {
            throw new PaymentSyncReviewException('No se pudo confirmar de forma segura el pago rápido live y su importe.');
        }
        $details = $payment->payment_details ?? [];
        $allocation = null;
        $reference = $payment->payment_intent_id;
        $amountMinor = $payment->amount_minor;
        if (($details['beneficiary_type'] ?? null) === 'group') {
            $allocation = app(QuickPaymentAllocationService::class)->verifiedInvoiceAllocation($payment, $invoice);
            $reference .= ' | Asignación: '.$allocation->id;
            $amountMinor = $allocation->amount_minor;
        } elseif (data_get($receipt->metadata, 'quick_payment_allocation_id') !== null
            || (int) $payment->factura_id !== (int) $invoice->id || (int) $payment->matched_client_id !== (int) $invoice->id_cliente
            || Factura::where('met', 'stripe')->where('idcharge', $invoice->idcharge)->count() !== 1) {
            throw new PaymentSyncReviewException('El comprobante no coincide con el pago rápido.');
        }
        if ((int) round($receipt->monto * 100) !== $amountMinor) {
            throw new PaymentSyncReviewException('El importe del recibo no coincide con el pago rápido.');
        }
        $amount = round($amountMinor / 100, 2);
        $user = $invoice->user;
        if (!$user) throw new PaymentSyncReviewException('El comprobante no tiene un representado disponible.');
        $services = (string) ($receipt->descripcion ?: $receipt->servicio_hs_id ?: 'Pago COS');
        $labels = match (data_get($details, 'service_label')) {
            'Auditoría de Expedientes' => ['Auditoría de Expedientes'],
            'Española Sefardi' => ['Carta de Naturaleza Sefardí'],
            'Portuguesa Sefardi' => ['Sefardí Portugal'],
            'Italiana' => ['Nacionalidad Italiana'],
            default => [],
        };
        $note = 'ID Pago: '.$reference.' | Comprobante App: '.$invoice->id.' | Servicios: '.$services;
        if ($allocation) $note .= ' | Beneficiario: '.$user->name.' | Importe asignado: '.number_format($amount, 2, ',', '.').' EUR';
        if (in_array(data_get($details, 'beneficiary_type'), ['other', 'group'], true) && filled($payment->payer_name)) $note .= ' | Pagador: '.$payment->payer_name;
        if (filled(data_get($details, 'quote_reference'))) $note .= ' | Referencia de cotización: '.data_get($details, 'quote_reference');
        $columns = [
            'text_mkqswz4p' => $user->name, 'text_mkzaptd3' => $user->passport ?: 'N/A',
            'date' => ($receipt->paid_at ?: $invoice->created_at)->copy()->timezone('America/Caracas')->toDateString(),
            'text_mkrd13sa' => 'Stripe', 'numeric_mkqsn730' => $amount,
            'text_mkzawh2z' => 'EUR', 'text_mkzc4b4h' => (string) $invoice->id, 'text_mkza4s9z' => $note,
        ];
        if ($labels) $columns['dropdown_mkt4dwyq'] = ['labels' => $labels];
        $board = (string) config('services.monday.sales_board_id', '18393840903');
        $group = (string) config('services.monday.sales_group_id', 'group_mkzadajd');
        if (!ctype_digit($board) || blank($group)) throw new PaymentSyncReviewException('Falta el destino de conciliación de Monday.');
        return ['invoice' => $invoice, 'anchor' => $receipt, 'purchases' => $receipts, 'quick_payment' => $payment,
            'board_id' => $board, 'group_id' => $group, 'columns' => $columns, 'name' => Str::limit($services.' · '.$user->name, 250, ''),
            'reference' => $reference, 'amount' => $amount, 'currency' => 'EUR'];
    }

    public function queue(Factura $invoice): void
    {
        $context = $this->context($invoice);
        DB::transaction(function () use ($context) {
            $anchor = Compras::whereKey($context['anchor']->id)->lockForUpdate()->firstOrFail();
            $metadata = $anchor->metadata ?? [];
            if (data_get($metadata, 'crm_payment_sync.providers.monday')) return;
            data_set($metadata, 'crm_payment_sync.providers.monday', [
                'status' => 'pending', 'attempts' => 0, 'queued_at' => now()->toIso8601String(),
                'invoice_id' => $context['invoice']->id,
            ]);
            $anchor->forceFill(['metadata' => $metadata])->save();
        });
    }

    public function findExisting(array $context): ?string
    {
        $this->assertQuickPaymentClientStillEligible($context);
        $data = $this->monday->query(<<<'GRAPHQL'
            query FindCosSale($board: [ID!]!, $filters: ItemsQuery!) {
              boards(ids: $board) {
                items_page(limit: 100, query_params: $filters) {
                  cursor
                  items { id column_values(ids: ["text_mkza4s9z", "numeric_mkqsn730", "text_mkrd13sa", "text_mkzawh2z"]) { id text } }
                }
              }
            }
            GRAPHQL, ['board' => [$context['board_id']], 'filters' => ['rules' => [[
                'column_id' => 'text_mkza4s9z', 'operator' => 'contains_text', 'compare_value' => [$context['reference']],
            ]]]]);
        $page = data_get($data, 'boards.0.items_page');
        if (!is_array($page) || !isset($page['items']) || !empty($page['cursor'])) {
            throw new PaymentSyncReviewException('Monday no permitió completar la búsqueda de la transacción.');
        }
        $matches = collect($page['items'])->filter(function ($item) use ($context) {
            $reference = collect($item['column_values'] ?? [])->firstWhere('id', 'text_mkza4s9z')['text'] ?? '';
            return preg_match('/(?<![A-Za-z0-9_])'.preg_quote($context['reference'], '/').'(?![A-Za-z0-9_])/', $reference);
        });
        if ($matches->count() > 1) throw new PaymentSyncReviewException('La transacción ya tiene varios registros en Monday; requiere conciliación.');
        if ($item = $matches->first()) {
            $values = collect($item['column_values'])->pluck('text', 'id');
            if (!is_numeric($values->get('numeric_mkqsn730')) || abs((float) $values->get('numeric_mkqsn730') - $context['amount']) > .001
                || strcasecmp(trim($values->get('text_mkrd13sa', '')), $context['columns']['text_mkrd13sa']) !== 0
                || (filled($values->get('text_mkzawh2z')) && strtoupper(trim($values->get('text_mkzawh2z'))) !== 'EUR')) {
                throw new PaymentSyncReviewException('El registro existente en Monday tiene otro importe, moneda o método de pago.');
            }
            return (string) $item['id'];
        }
        return null;
    }

    public function process(Factura $invoice, bool $explicit = false): string
    {
        if (!config('services.monday.cos_sales_enabled', true)) return 'disabled';
        $context = $this->context($invoice);
        $lease = (string) Str::uuid();
        $claimed = DB::transaction(function () use ($context, $lease, $explicit) {
            $anchor = Compras::whereKey($context['anchor']->id)->lockForUpdate()->firstOrFail();
            $metadata = $anchor->metadata ?? []; $state = data_get($metadata, 'crm_payment_sync.providers.monday', []);
            if (($state['status'] ?? '') === 'synced' || (!$explicit && ($state['status'] ?? '') === 'review')
                || (!empty($state['lease_until']) && \Carbon\Carbon::parse($state['lease_until'])->isFuture())
                || (!$explicit && !empty($state['next_attempt_at']) && \Carbon\Carbon::parse($state['next_attempt_at'])->isFuture())) return false;
            data_set($metadata, 'crm_payment_sync.providers.monday', array_merge($state, [
                'status' => 'processing', 'lease' => $lease, 'lease_until' => now()->addMinutes(10)->toIso8601String(),
                'attempts' => ($state['attempts'] ?? 0) + 1, 'invoice_id' => $context['invoice']->id,
            ]));
            $anchor->forceFill(['metadata' => $metadata])->save(); return true;
        });
        if (!$claimed) return (string) data_get($context['anchor']->fresh()->metadata, 'crm_payment_sync.providers.monday.status', 'pending');
        $state = new CrmPaymentSyncState($context['anchor']->id, 'monday', $lease);
        try {
            $fingerprint = hash('sha256', json_encode([$context['invoice']->id, $context['board_id'], $context['group_id'], $context['columns'], $context['name']], JSON_THROW_ON_ERROR));
            if ($state->get('fingerprint') && $state->get('fingerprint') !== $fingerprint) {
                throw new PaymentSyncReviewException('Cambió el comprobante o su destino de Monday; requiere revisión.');
            }
            $state->save(['fingerprint' => $fingerprint, 'reference' => $context['reference'], 'board_id' => $context['board_id'], 'group_id' => $context['group_id']]);
            $state->createOnce('monday_item', fn () => $this->findExisting($context), fn () => $this->create($context, $state));
            $state->save(['status' => 'synced', 'synced_at' => now()->toIso8601String(), 'last_error' => null, 'lease_until' => null, 'next_attempt_at' => null]);
            return 'synced';
        } catch (\Throwable $exception) {
            $review = $exception instanceof PaymentSyncReviewException || (int) $state->get('attempts') >= 8;
            $status = $review ? 'review' : 'retry';
            $state->save(['status' => $status, 'lease_until' => null, 'next_attempt_at' => now()->addMinutes(5 * min(8, (int) $state->get('attempts')))->toIso8601String(),
                'last_error' => $exception instanceof PaymentSyncReviewException ? $exception->getMessage() : 'Monday no confirmó el registro; se conservaron sus referencias para revisar sin duplicar.',
                'exception_type' => get_class($exception)]);
            Log::warning('COS: venta pendiente de registrar en Monday.', ['invoice_id' => $invoice->id, 'status' => $status, 'exception_type' => get_class($exception)]);
            return $status;
        }
    }

    private function create(array $context, CrmPaymentSyncState $state): string
    {
        $this->assertQuickPaymentClientStillEligible($context);
        $response = Http::withHeaders(['Authorization' => (string) config('services.monday.token'),
            'API-Version' => (string) config('services.monday.api_version', '2026-10'),
            'Idempotency-Key' => 'cos-sale-'.hash('sha256', $context['board_id'].'|'.$context['invoice']->met.'|'.$context['reference'])])
            ->connectTimeout(10)->timeout(30)->post('https://api.monday.com/v2', [
                'query' => 'mutation CreateCosSale($board: ID!, $group: String!, $name: String!, $columns: JSON!) { create_item(board_id: $board, group_id: $group, item_name: $name, column_values: $columns) { id } }',
                'variables' => ['board' => $context['board_id'], 'group' => $context['group_id'], 'name' => $context['name'], 'columns' => json_encode($context['columns'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            ]);
        $id = $response->json('data.create_item.id');
        if ($response->successful() && is_scalar($id) && ctype_digit((string) $id)) return (string) $id;
        if (in_array($response->status(), [400, 401, 403, 404, 422, 429], true)
            || ($response->successful() && $response->json('errors') && array_key_exists('create_item', $response->json('data') ?? []) && $id === null)) {
            $state->save(['monday_item_create_started' => false, 'http_status' => $response->status()]);
        }
        throw new \RuntimeException('Monday no confirmó la creación del registro.');
    }

    /** Recheck client access immediately before each Monday request, including queue delays. */
    private function assertQuickPaymentClientStillEligible(array $context): void
    {
        if (empty($context['quick_payment'])) return;
        $user = $context['invoice']->user()->first();
        if (!$user || !$user->getRoleNames()->contains('Cliente')
            || $user->getRoleNames()->contains(fn (string $role): bool => $role !== 'Cliente')
            || $user->hasIndividualClientBlock()) {
            throw new PaymentSyncReviewException('El representado ya no cumple las condiciones de acceso para conciliar el pago rápido.');
        }
    }
}
