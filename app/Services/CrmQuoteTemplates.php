<?php
namespace App\Services;

use App\Models\{CrmQuote, CrmQuoteProfile, CrmQuoteTemplate, Servicio};
use Illuminate\Support\Facades\Validator;

class CrmQuoteTemplates
{
    public const FIELDS = ['service_name'=>'Nombre del servicio en el presupuesto','layout'=>'Diseño del presupuesto','validity_days'=>'Vigencia desde el envío (días)', 'headline' => 'Título principal', 'subtitle' => 'Fase o subtítulo', 'intro_title' => 'Encabezado de introducción',
        'introduction' => 'Introducción y explicación del servicio', 'benefits_title' => 'Título de beneficios', 'benefits' => 'Beneficios (uno por línea)',
        'scope' => 'Alcance de los honorarios', 'conditions' => 'Condiciones y exclusiones', 'authority' => 'Autoridad profesional (una idea por línea)',
        'closing' => 'Cierre y firma', 'email_subject' => 'Asunto del correo', 'email_body' => 'Mensaje del correo',
        'item_description' => 'Concepto sugerido', 'unit_price' => 'Precio sugerido'];

    public function defaults(Servicio $service): array
    {
        return ['service_name'=>$service->nombre,'layout'=>'strategy_spain','validity_days'=>'','headline' => $service->nombre, 'subtitle' => 'Propuesta de servicios · Sefar Universal',
            'intro_title' => 'Su siguiente paso con Sefar Universal',
            'introduction' => strip_tags($service->descripcion_publica ?: 'Le presentamos nuestra propuesta para '.$service->nombre.'. Nuestro equipo le acompañará con una atención especializada y cercana.'),
            'benefits_title' => 'Servicio presupuestado', 'benefits' => 'Atención especializada para '.$service->nombre.'.',
            'scope' => 'Los honorarios corresponden a los conceptos detallados en este presupuesto.',
            'conditions' => 'El alcance y las condiciones aplicables se detallan en esta propuesta. Consulte cualquier duda con Atención al Representado.',
            'authority' => 'Especialistas en Derecho Genealogista', 'closing' => 'Sefar Universal · Atención al Representado',
            'email_subject' => 'Su presupuesto de {{servicio}} · {{numero}}',
            'email_body' => 'Respetado/a {{nombre}}, le presentamos su presupuesto de {{servicio}} por {{total}}. Puede revisarlo y pagar desde la app. Si tiene dudas, contacte con Atención al Representado.',
            'item_description' => $service->nombre, 'unit_price' => number_format($service->currentPrice(), 2, '.', '')];
    }

    public function forService(Servicio $service): array
    {
        $template = CrmQuoteTemplate::where('servicio_id', $service->id)->first();
        return ['template_id' => $template?->id, 'content' => $template?->content ?: $this->defaults($service)];
    }

    public function validate(array $content): array
    {
        $rules = [];
        foreach (self::FIELDS as $key => $label) $rules[$key] = ['nullable', 'string', 'max:'.(in_array($key, ['introduction','benefits','conditions','authority','closing','email_body']) ? 12000 : 1200)];
        $rules['layout']=['nullable',\Illuminate\Validation\Rule::in(['strategy_spain','audit_portugal',CrmQuoteSefardiOffer::LAYOUT,CrmQuoteSefardiOffer::GENERAL_LAYOUT])];
        $rules['validity_days']=['nullable','integer','min:1','max:3650'];
        foreach (['headline','introduction','email_subject','email_body','item_description'] as $key) $rules[$key][0] = 'required';
        $rules['unit_price'] = ['required', 'numeric', 'min:0', 'max:9999999'];
        $validated = Validator::make($content, $rules, [], self::FIELDS)->validate();
        return array_map(fn ($value) => \App\Support\RepresentedLanguage::label(trim(strip_tags((string) $value))), $validated);
    }

    public function profile(CrmQuote $quote): CrmQuoteProfile
    {
        if ($quote->profile) return $quote->profile;
        $service = $quote->servicio ?: new Servicio(['nombre' => $quote->title, 'precio' => 0]);
        $data = $service->exists ? $this->forService($service) : ['template_id' => null, 'content' => $this->defaults($service)];
        $profile = $quote->profile()->firstOrCreate([], $data);
        $quote->setRelation('profile', $profile);
        return $profile;
    }

    public function snapshot(CrmQuote $quote): array
    {
        $quote->loadMissing('items', 'servicio', 'client', 'lead', 'profile');
        $profile = $this->profile($quote);
        return ['number' => $quote->quote_number, 'title' => $quote->title, 'service_id' => $quote->servicio_id,
            'payment_service_name' => $quote->servicio?->nombre ?: $quote->title,
            'service_name' => $profile->content['service_name']??$quote->servicio?->nombre ?: $quote->title, 'recipient' => $quote->client?->name ?: $quote->lead?->nombre ?: 'Representado',
            'recipient_email' => mb_strtolower(trim($quote->client?->email ?: $quote->lead?->email ?: '')),
            'valid_until' => $quote->valid_until?->format('Y-m-d'), 'issued_on' => now('America/Caracas')->format('d/m/Y'),
            'description' => $quote->description, 'items' => $quote->items->map->only(['description','quantity','unit_price','amount'])->all(),
            'subtotal' => $quote->subtotal, 'tax_amount' => $quote->tax_amount, 'total' => $quote->total,
            'currency' => $quote->currency, 'content' => $profile->content, 'revision' => $profile->revision];
    }

    public function personalize(string $text, array $snapshot): string
    {
        return strtr($text, ['{{nombre}}' => $snapshot['recipient'], '{{servicio}}' => $snapshot['service_name'],
            '{{numero}}' => $snapshot['number'], '{{total}}' => format_money((float) $snapshot['total'], 2, ',', '.').' '.$snapshot['currency']]);
    }
}
