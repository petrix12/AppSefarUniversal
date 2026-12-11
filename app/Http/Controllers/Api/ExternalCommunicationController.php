<?php

namespace App\Http\Controllers\Api;

use App\Models\{CrmQuote, Lead, User};
use App\Services\{CommunicationAccess, ExternalCommunicationRecorder};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class ExternalCommunicationController
{
    public function __invoke(Request $request, CommunicationAccess $access, ExternalCommunicationRecorder $recorder): JsonResponse
    {
        $actor=$request->user();
        if (!$actor || !$access->allowed($actor)) return $this->json(['message'=>'No tienes acceso a registrar comunicaciones.'],403);
        if (!Schema::hasTable('communication_threads') || !Schema::hasTable('communication_messages')
            || !Schema::hasColumn('communication_threads','external_source')) {
            return $this->json(['message'=>'El registro de comunicaciones aún no está disponible.'],503);
        }
        if ($request->filled('quote_id') && !Schema::hasTable('crm_quotes')) {
            return $this->json(['message'=>'El registro de presupuestos aún no está disponible.'],503);
        }
        $allowedFields=['client_id','lead_id','source_slug','external_event_id','conversation_id','external_message_id',
            'channel','direction','body','subject','occurred_at','quote_id'];
        $unexpected=array_diff($request->keys(),$allowedFields);
        if ($unexpected) return $this->json(['message'=>'La solicitud contiene campos no admitidos.'],422);

        $validator=Validator::make($request->all(),[
            'client_id'=>['nullable','integer','exists:users,id'],
            'lead_id'=>['nullable','integer','exists:leads,id'],
            'source_slug'=>['required','string','max:40','regex:/\A[a-z0-9_-]+\z/D'],
            'external_event_id'=>['required','string','max:100'],
            'conversation_id'=>['required','string','max:100'],
            'external_message_id'=>['nullable','string','max:100'],
            'channel'=>['required',Rule::in(['email','whatsapp','instagram','facebook','telegram'])],
            'direction'=>['required',Rule::in(['in','out'])],
            'body'=>['required','string','max:20000'],
            'subject'=>['nullable','string','max:180'],
            'occurred_at'=>['required','date','before_or_equal:'.now()->addMinutes(5)->toIso8601String()],
            'quote_id'=>['nullable','integer','exists:crm_quotes,id'],
        ]);
        if ($validator->fails()) return $this->json(['message'=>'Los datos de la comunicación no son válidos.','errors'=>$validator->errors()],422);
        if ($request->filled('client_id')===$request->filled('lead_id')) {
            return $this->json(['message'=>'Indica exactamente un cliente o un lead, nunca ambos.'],422);
        }
        $data=$validator->validated();

        $client=null; $lead=null;
        if (isset($data['client_id'])) {
            $client=User::find($data['client_id']);
            if (!$client || !$client->hasRole('Cliente')) return $this->json(['message'=>'El contacto indicado no es un representado.'],422);
            if (!$access->administrator($actor) && (int)$client->owner_id!==(int)$actor->id) return $this->json(['message'=>'No tienes acceso a ese representado.'],403);
        } else {
            $lead=Lead::find($data['lead_id']);
            if (!$lead) return $this->json(['message'=>'El lead indicado no existe.'],422);
            if (!$access->administrator($actor) && (int)$lead->user_id!==(int)$actor->id) return $this->json(['message'=>'No tienes acceso a ese lead.'],403);
        }

        if (!empty($data['quote_id'])) {
            $quote=CrmQuote::find($data['quote_id']);
            if (!$quote) return $this->json(['message'=>'El presupuesto indicado no existe.'],422);
            $matchesClient=$client && (int)$quote->client_id===(int)$client->id;
            $matchesLead=$lead && (int)$quote->lead_id===(int)$lead->id;
            if (!$matchesClient && !$matchesLead) return $this->json(['message'=>'El presupuesto no corresponde al contacto indicado.'],403);
        }

        try {
            $result=$recorder->record($actor,$data);
        } catch (\RuntimeException $exception) {
            if ($exception->getCode()!==409) throw $exception;
            return $this->json(['message'=>$exception->getMessage()],409);
        }

        return $this->json(['id'=>$result['message']->id,'duplicate'=>$result['duplicate']],$result['duplicate']?200:201);
    }

    private function json(array $data,int $status=200): JsonResponse
    {
        return response()->json($data,$status)->header('Cache-Control','no-store, private');
    }
}
