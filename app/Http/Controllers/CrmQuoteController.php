<?php

namespace App\Http\Controllers;

use App\Models\CrmQuote;
use App\Models\CrmQuoteBatchRecipient;
use App\Models\CrmQuoteItem;
use App\Models\Lead;
use App\Models\User;
use App\Models\{CrmQuoteTemplate, Servicio};
use App\Services\{CrmQuoteTemplates, CrmQuoteDeliveryService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CrmQuoteController extends Controller
{
    public function dashboard(Request $request,\App\Services\CrmQuoteDashboard $dashboard)
    {
        $filters=$request->validate(['from'=>['nullable','date'],'to'=>['nullable','date',...($request->filled('from')?['after_or_equal:from']:[])],
            'currency'=>['nullable',Rule::in(['EUR','USD','GBP'])],'servicio_id'=>['nullable','integer','exists:servicios,id'],
            'q'=>['nullable','string','max:255'],'focus'=>['nullable',Rule::in(array_keys($dashboard::FOCUSES))]]);
        return response()->view('crm.quotes.dashboard',['dashboard'=>$dashboard->build($filters),'filters'=>$filters,
            'services'=>Servicio::orderBy('nombre')->get(['id','nombre']),'focuses'=>$dashboard::FOCUSES,'statuses'=>CrmQuote::STATUSES])
            ->header('Cache-Control','private, no-store');
    }
    public function listing(Request $request)
    {
        $status = (string) $request->query('status', '');
        $query = CrmQuote::query()->with(['lead:id,nombre', 'client:id,name', 'createdBy:id,name','servicio','profile','paymentOrder','deliveries.mailLog'])->withCount('items');
        $query->when(isset(CrmQuote::STATUSES[$status]), fn ($q) => $q->where('status', $status));
        $query->when($request->filled('q'), function ($q) use ($request): void {
            $term = '%' . trim($request->query('q')) . '%';
            $q->where(fn ($matches) => $matches->where('quote_number', 'like', $term)->orWhere('title', 'like', $term));
        });

        return view('crm.quotes.index', [
            'quotes' => $query->latest()->paginate(25)->withQueryString(),
            'status' => $status, 'statuses' => CrmQuote::STATUSES,
        ]);
    }

    public function create(Request $request)
    {
        $lead = $request->filled('lead_id') ? Lead::find($request->integer('lead_id')) : null;
        $client = $request->filled('client_id') ? User::clients()->find($request->integer('client_id')) : null;
        abort_if($lead && $client, 422, 'Selecciona un único contacto.');
        return view('crm.quotes.form', [
            'quote' => new CrmQuote(['currency' => 'EUR', 'status' => 'draft', 'lead_id' => $lead?->id, 'client_id' => $client?->id]),
            'items' => [['description' => '', 'quantity' => 1, 'unit_price' => 0]],
            'contactLabel' => $lead ? trim($lead->nombre . ' · ' . ($lead->email ?: '')) . ' (Lead)' : ($client ? trim($client->name . ' · ' . ($client->email ?: '')) . ' (Representado)' : ''),
            'action' => route('crm.quotes.store'), 'method' => 'POST',
            'statuses' => CrmQuote::STATUSES,
            ...$this->editorData(),
        ]);
    }

    public function edit(CrmQuote $quote)
    {
        $quote->load(['lead:id,nombre,email', 'client:id,name,email', 'items','profile','servicio','paymentOrder']);
        abort_if($quote->currency !== 'EUR', 409, 'Esta cotización conserva su moneda original y no se puede volver a emitir en otra moneda. Cree una nueva cotización en EUR.');
        abort_if($quote->status === 'paid' || $quote->paymentOrder, 409, 'Este presupuesto tiene un pago iniciado y conserva sus condiciones.');
        app(CrmQuoteTemplates::class)->profile($quote);
        return view('crm.quotes.form', [
            'quote' => $quote,
            'items' => $quote->items->map(fn (CrmQuoteItem $item) => $item->only(['description', 'quantity', 'unit_price']))->all(),
            'contactLabel' => $quote->lead
                ? trim($quote->lead->nombre . ' · ' . ($quote->lead->email ?: '')) . ' (Lead)'
                : ($quote->client ? trim($quote->client->name . ' · ' . ($quote->client->email ?: '')) . ' (Representado)' : ''),
            'action' => route('crm.quotes.update', $quote), 'method' => 'PUT',
            'statuses' => CrmQuote::STATUSES,
            ...$this->editorData(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        [$data['lead_id'], $data['client_id']] = $this->contactIds($request);
        $quote = $this->persist($data, $request->user()->id);

        return redirect()->route('crm.quotes.show', $quote)->with('success', 'Presupuesto guardado. Revísalo y envíalo cuando esté listo.');
    }

    public function update(Request $request, CrmQuote $quote)
    {
        $data = $this->validated($request);
        [$data['lead_id'], $data['client_id']] = $this->contactIds($request);
        DB::transaction(function () use ($data, $quote): void {
            $quote = CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            abort_if($quote->currency !== 'EUR', 409, 'Esta cotización conserva su moneda original. Cree una nueva cotización en EUR para emitir una propuesta en euros.');
            abort_if($quote->status === 'paid' || $quote->paymentOrder()->exists(), 409, 'Este presupuesto tiene un pago iniciado. Conservamos sus condiciones e importe para evitar cobros inconsistentes.');
            abort_if($quote->deliveries()->where('status','reserved')->exists(),409,'Espere a que termine el envío antes de editar el presupuesto.');
            $this->updateQuote($quote, $data);
        });

        return redirect()->route('crm.quotes.show', $quote)->with('success', 'Nueva versión guardada. Los correos anteriores conservan la propuesta que se envió.');
    }

    private function validated(Request $request): array
    {
        $data=$request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', Rule::in(['EUR'])],
            'tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'status' => ['nullable', Rule::in(['draft','rejected','expired'])],
            'servicio_id' => ['required','integer','exists:servicios,id'],
            'template_id' => ['nullable','integer','exists:crm_quote_templates,id'],
            'content' => ['nullable','array'], 'followups_enabled' => ['sometimes','boolean'],
            'valid_until' => ['nullable', 'date'],
            'items' => ['nullable', 'array', 'min:1', 'max:100'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'client_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        $service=Servicio::findOrFail($data['servicio_id']);
        $preset=app(CrmQuoteTemplates::class)->forService($service);
        $provided=$data['content']??[];
        if (empty($provided['headline']) && empty($provided['introduction']) && empty($provided['email_body'])) $provided=[];
        $data['content']=array_replace($preset['content'],$provided);
        $data['template_id']=$data['template_id']??$preset['template_id'];
        $data['title']=($data['title']??null) ?: $data['content']['headline'];
        $data['currency']=$data['currency']??'EUR';
        if ($data['currency']!=='EUR') throw ValidationException::withMessages(['currency'=>'Solo se emiten cotizaciones en EUR.']);
        $data['status']=$data['status']??'draft';
        $data['description']=null;
        $data['items']=$data['items']??[['quantity'=>1,'unit_price'=>$data['content']['unit_price']]];
        foreach ($data['items'] as &$item) $item['description']=mb_substr($data['content']['item_description'] ?: $service->nombre,0,255);
        unset($item);
        return $data;
    }

    private function contactIds(Request $request): array
    {
        $leadId = $request->integer('lead_id') ?: null;
        $clientId = $request->integer('client_id') ?: null;
        if ((bool) $leadId === (bool) $clientId) {
            throw ValidationException::withMessages(['contact_search' => 'Selecciona exactamente un lead o un representado de la lista.']);
        }
        if ($clientId) {
            if (! User::clients()->whereKey($clientId)->exists()) {
                throw ValidationException::withMessages(['contact_search' => 'El contacto seleccionado ya no está disponible.']);
            }
        }
        if ($leadId) {
            if (! Lead::whereKey($leadId)->exists()) {
                throw ValidationException::withMessages(['contact_search' => 'El lead seleccionado ya no existe.']);
            }
        }
        return [$leadId, $clientId];
    }

    private function persist(array $data, int $actorId): CrmQuote
    {
        return DB::transaction(function () use ($data, $actorId): CrmQuote {
            $items = $data['items'];
            $taxPercent = (float) ($data['tax_percent'] ?? 0);
            $profile = $this->profileData($data);
            unset($data['items'], $data['tax_percent'], $data['content'], $data['template_id'], $data['followups_enabled']);
            $data['status'] = 'draft';
            $data['currency'] = strtoupper($data['currency']);
            $data['created_by_user_id'] = $actorId;
            $quote = CrmQuote::create([
                ...$data,
                'quote_number' => 'TMP-' . Str::random(24),
                'subtotal' => 0, 'tax_amount' => 0, 'total' => 0,
            ]);
            $quote->quote_number = sprintf('COT-%s-%06d', now()->format('Y'), $quote->id);
            $this->replaceItemsAndTotals($quote, $items, $taxPercent);
            $quote->profile()->create($profile);

            return $quote;
        });
    }

    private function updateQuote(CrmQuote $quote, array $data): void
    {
        $items = $data['items'];
        $taxPercent = (float) ($data['tax_percent'] ?? 0);
        $profileData = $this->profileData($data);
        unset($data['items'], $data['tax_percent'], $data['content'], $data['template_id'], $data['followups_enabled']);
        $profile = app(CrmQuoteTemplates::class)->profile($quote);
        // A revision needs explicit delivery; it never silently replaces an emailed proposal.
        $profile->update($profileData + ['revision'=>$profile->revision+1,'next_followup_at'=>null]);
        $data['currency'] = strtoupper($data['currency']);
        $quote->update($data);
        $quote->items()->delete();
        $this->replaceItemsAndTotals($quote, $items, $taxPercent);
    }

    private function replaceItemsAndTotals(CrmQuote $quote, array $items, float $taxPercent): void
    {
        $subtotal = 0.0;
        $rows = [];
        foreach (array_values($items) as $position => $item) {
            $quantity = round((float) $item['quantity'], 2);
            $unitPrice = round((float) $item['unit_price'], 2);
            $amount = round($quantity * $unitPrice, 2);
            if ($amount > 999999.99) throw ValidationException::withMessages(['items'=>'El importe de cada concepto no puede superar 999.999,99.']);
            $rows[] = [
                'description' => $item['description'], 'quantity' => $quantity,
                'unit_price' => $unitPrice, 'amount' => $amount, 'position' => $position,
            ];
            $subtotal += $amount;
        }
        $subtotal = round($subtotal, 2);
        $taxAmount = round($subtotal * $taxPercent / 100, 2);
        if ($subtotal + $taxAmount < 1 || $subtotal + $taxAmount > 999999.99) {
            throw ValidationException::withMessages(['items' => 'El total debe estar entre 1 y 999.999,99 para pagar desde la app.']);
        }
        $quote->items()->createMany($rows);
        $quote->update(['subtotal' => $subtotal, 'tax_amount' => $taxAmount, 'total' => round($subtotal + $taxAmount, 2)]);
    }

    private function profileData(array $data): array
    {
        if (!empty($data['template_id'])) {
            $template = CrmQuoteTemplate::findOrFail($data['template_id']);
            if ($template->servicio_id && (int)$template->servicio_id !== (int)$data['servicio_id'])
                throw ValidationException::withMessages(['template_id'=>'La plantilla debe corresponder al servicio seleccionado.']);
        }
        $content=app(CrmQuoteTemplates::class)->validate($data['content']);
        $content['validity_from_send']=empty($data['valid_until']) && (int)($content['validity_days']??0)>0;
        return ['template_id'=>$data['template_id']??null, 'content'=>$content,
            'followups_enabled'=>(bool)($data['followups_enabled']??false)];
    }

    private function editorData(): array
    {
        $services = Servicio::orderBy('nombre')->get();
        $templates = CrmQuoteTemplate::whereNotNull('servicio_id')->get()->keyBy('servicio_id');
        return ['services'=>$services, 'serviceTemplates'=>$services->mapWithKeys(fn ($s)=>[$s->id=>[
            'template_id'=>$templates->get($s->id)?->id,
            'name'=>$templates->get($s->id)?->content['service_name']??$s->nombre,'currency'=>'EUR',
            'content'=>$templates->get($s->id)?->content ?: app(CrmQuoteTemplates::class)->defaults($s),
        ]]),
            'contentFields'=>CrmQuoteTemplates::FIELDS];
    }

    public function show(CrmQuote $quote)
    {
        $quote->load('servicio','client','lead','items','profile','deliveries.mailLog','paymentOrder','activePaymentOrder','paymentOrders.recordedBy','paymentOrders.purchase');
        $balanceFollowup=\Illuminate\Support\Facades\Schema::hasTable('crm_quote_balance_followups') ? $quote->balanceFollowup : null;
        return view('crm.quotes.show',['quote'=>$quote,'progress'=>app(\App\Services\CrmQuoteCheckout::class)->progress($quote),'balanceFollowup'=>$balanceFollowup]);
    }

    public function externalPayment(Request $request, CrmQuote $quote, \App\Services\CrmQuoteExternalPayment $payments)
    {
        abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('crm_quote_payment_orders','external_identity'), 503, 'La actualización de pagos externos aún no está instalada.');
        $data = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/D'],
            'method' => ['required', Rule::in(array_keys(\App\Services\CrmQuoteExternalPayment::METHODS))],
            'reference' => ['required', 'string', 'max:160'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Caracas')->toDateString()],
            'confirmed' => ['accepted'],
        ]);
        $payments->record($quote, $request->user(), $data);
        return redirect()->route('crm.quotes.show', $quote)->with('success', 'Abono externo registrado. El saldo quedó actualizado y el comprobante está disponible.');
    }

    public function stopBalanceFollowups(CrmQuote $quote, \App\Services\CrmQuoteBalanceFollowups $followups)
    {
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('crm_quote_balance_followups'), 503);
        $followups->stop($quote);
        return back()->with('success','Recordatorios de saldo detenidos.');
    }

    public function destroy(Request $request, CrmQuote $quote)
    {
        abort_unless($request->user()?->isSuperadmin(), 403);

        DB::transaction(function () use ($request, $quote): void {
            $locked = CrmQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();

            abort_if($locked->paymentOrders()->exists(), 409,
                'No se puede borrar un presupuesto con intentos de pago o pagos registrados; sus comprobantes e historial financiero deben seguir disponibles.');
            abort_if(in_array($locked->status, ['paid', 'partially_paid'], true), 409,
                'No se puede borrar un presupuesto cobrado o abonado; conserve su historial financiero y comprobantes.');
            abort_if($locked->deliveries()->whereIn('status', ['reserved', 'uncertain'])->exists(), 409,
                'El envío está en curso o pendiente de revisión. Resuelva ese estado antes de borrar el presupuesto.');

            $batchCanRetryQuote = CrmQuoteBatchRecipient::query()
                ->where('crm_quote_id', $locked->id)
                ->whereIn('status', ['pending', 'processing', 'uncertain'])
                ->whereHas('batch', fn ($batch) => $batch->where('status', 'sending'))
                ->exists();
            abort_if($batchCanRetryQuote, 409,
                'Un lote de presupuestos todavía puede enviar o reintentar esta fila. Espere a que finalice.');

            $profile = $locked->profile()->lockForUpdate()->first();
            if ($profile) {
                $profile->forceFill(['followups_enabled' => false, 'next_followup_at' => null]);
                if (! $profile->stopped_at) {
                    $profile->stopped_at = now();
                    $profile->stop_reason = 'manual';
                }
                $profile->save();
            }

            $locked->deleted_by = $request->user()->id;
            $locked->save();
            $locked->delete();
        });

        return redirect()->route('crm.quotes.index')->with('success', 'Presupuesto archivado. Su historial y sus relaciones se conservaron.');
    }

    public function receipt(Request $request,CrmQuote $quote)
    {
        $id=$request->validate(['payment'=>['nullable','integer','min:1']])['payment']??null;
        $order=$quote->paymentOrders()->where('status','paid')->when($id,fn ($q)=>$q->whereKey($id))->latest('id')->firstOrFail();
        return response(app(\App\Services\CrmQuotePdf::class)->receipt($order))
            ->header('Content-Type','application/pdf')->header('Content-Disposition','attachment; filename="Comprobante-'.$quote->quote_number.'-'.$order->id.'.pdf"')
            ->header('Cache-Control','private, no-store');
    }

    public function preview(CrmQuote $quote)
    {
        return response()->view('crm.quotes.document',['snapshot'=>app(CrmQuoteTemplates::class)->snapshot($quote),
            'payUrl'=>null,'pdf'=>false])->header('Cache-Control','private, no-store');
    }

    public function emailPreview(CrmQuote $quote)
    {
        $snapshot=app(CrmQuoteTemplates::class)->snapshot($quote);
        $sent=$quote->latestSentDelivery;
        $current=$sent && $sent->revision===$quote->profile->revision;
        $data=app(\App\Services\CrmQuoteEmail::class)->data($snapshot)+[
            'url'=>$current?route('quotes.public.show',$sent->token):route('crm.quotes.preview',$quote),
            'payUrl'=>$current?route('quotes.public.pay',$sent->token):'#pagar','trackingUrl'=>null,'unsubscribeUrl'=>'#preferencias-de-correo'];
        $html=view('mail.crm-quote',$data)->render();
        $html=(new \TijsVerkoyen\CssToInlineStyles\CssToInlineStyles)->convert($html,app(\App\Services\AppEmailTheme::class)->css());
        return response($html)->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')
            ->header('X-Robots-Tag','noindex, nofollow');
    }

    public function pdf(CrmQuote $quote)
    {
        $snapshot=app(CrmQuoteTemplates::class)->snapshot($quote);
        $delivery=$quote->latestSentDelivery;
        $payUrl=$delivery && $delivery->revision===$quote->profile->revision?route('quotes.public.pay',$delivery->token):'';
        return response(app(\App\Services\CrmQuotePdf::class)->render($snapshot,$payUrl))
            ->header('Content-Type','application/pdf')->header('Content-Disposition','attachment; filename="'.$quote->quote_number.'.pdf"')->header('Cache-Control','private, no-store');
    }

    public function send(CrmQuote $quote, CrmQuoteDeliveryService $delivery)
    {
        $sent=$delivery->send($quote);
        return back()->with($sent?'success':'error',$sent?'Presupuesto enviado con PDF y botón Pagar ahora.':'No se confirmó el envío. Revisa su historial antes de volver a enviar.');
    }

    public function response(Request $request, CrmQuote $quote, CrmQuoteDeliveryService $delivery)
    {
        $data=$request->validate(['kind'=>['required',Rule::in(['interested','question','accepted','rejected','unsubscribed','responded'])],
            'message'=>['nullable','string','max:3000']]);
        $delivery->response($quote,$data['kind'],$data['message']??null);
        return back()->with('success','Respuesta registrada. Seguimiento automático detenido.');
    }

    public function stop(CrmQuote $quote, CrmQuoteDeliveryService $delivery)
    {
        $delivery->stop(app(CrmQuoteTemplates::class)->profile($quote),'manual');
        return back()->with('success','Seguimiento detenido.');
    }
}
