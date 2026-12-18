<?php

namespace App\Http\Controllers;

use App\Exceptions\HubspotContactUpdateException;
use App\Models\User;
use App\Models\ClientChatMessage;
use App\Models\Task;
use App\Models\Servicio;
use App\Models\HsReferido;
use App\Models\Compras;
use App\Models\Factura;
use App\Models\CosVisit;
use App\Models\Negocio;
use App\Models\TlContact;
use App\Models\TlDeal;
use App\Models\TlDocument;
use App\Models\TlInvoice;
use App\Models\TlProject;
use Illuminate\Support\Facades\Http;
use App\Models\File;
use App\Models\AssocTlHs;
use Monday;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Models\Agcliente;
use App\Models\UserGenealogyTreeLink;
use App\Models\UserChangeAudit;
use App\Models\CustomFieldValue;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Illuminate\Database\UniqueConstraintViolationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;
use RealRashid\SweetAlert\Facades\Alert;
use HubSpot;
use HubSpot\Client\Crm\Deals\Model\AssociationSpec;
use HubSpot\Client\Crm\Associations\ApiException;
use HubSpot\Client\Crm\Associations\Model\BatchInputPublicObjectId;
use HubSpot\Client\Crm\Associations\Model\PublicObjectId;
use Illuminate\Support\Facades\Input;
use App\Services\TeamleaderService;
use App\Services\HubspotService;
use App\Services\CosService;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Storage;
use App\Models\MondayData;
use App\Models\MondayFormBuilder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use GuzzleHttp\Client;
use GuzzleHttp\Promise;
use Carbon\Carbon;
use App\Models\DocumentRequest;
use App\Services\CustomerOrderStatusService;
use App\Services\TeamleaderProjectPaymentAnalyzer;
use App\Services\TeamleaderPhasePaymentService;
use App\Services\TeamleaderHistoricalExchangeRateService;
use Illuminate\Support\Facades\Cache;  // ← AGREGAR ESTE
use App\Services\UserSyncService;      // ← AGREGAR ESTE
use App\Services\GenealogyService;     // ← AGREGAR ESTE
use App\Services\GenealogyTreeResolver;
use App\Services\GenealogyTreeIdMigrationService;
use App\Services\UnifiedClientProfileService;
use App\Jobs\SyncUserDealsJob;         // ← AGREGAR ESTE
use App\Jobs\UpdateHubspotContactJob;  // ← AGREGAR ESTE
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    protected $teamleaderService;
    protected $hubspotService;

    public function __construct(TeamleaderService $teamleaderService, HubspotService $hubspotService)
    {
        $this->teamleaderService = $teamleaderService;
        $this->hubspotService = $hubspotService;
    }
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        return view('crud.users.index', ['entityType' => 'clients']);
    }

    public function internalIndex()
    {
        abort_unless(auth()->user()?->isSuperadmin(), 403);

        return view('crud.users.index', ['entityType' => 'internal']);
    }

    private function authorizeInternalUserManagement(User $user): void
    {
        abort_unless($user->isCliente() || auth()->user()?->isSuperadmin(), 403);
    }

    /**
     * Internal client profile. Its composition intentionally mirrors the
     * Teamleader contact detail screen while keeping COS editing separate.
     */
    public function information(User $user)
    {
        abort_if(auth()->user()?->hasRole('Cliente'), 403);
        $this->authorizeInternalUserManagement($user);

        $purchases = $user->compras()
            ->with('servicio:id,nombre')
            ->latest()
            ->get();
        $negocios = Negocio::query()
            ->where('user_id', $user->id)
            ->latest()
            ->get();
        $facturas = Factura::query()
            ->with('compras')
            ->where('id_cliente', $user->id)
            ->latest()
            ->get();
        $documents = File::query()
            ->where('IDCliente', $user->passport)
            ->latest()
            ->get();
        $changeAudits = $user->changeAudits()
            ->with('changedBy:id,name,email')
            ->latest()
            ->limit(100)
            ->get();

        return view('crud.users.show', compact(
            'user',
            'purchases',
            'negocios',
            'facturas',
            'documents',
            'changeAudits',
        ));
    }

    public function checkEmail(Request $request)
    {
        // Validar que el email venga en la petición
        $request->validate([
            'email' => 'required|email'
        ]);

        // Verificar si el email existe
        $exists = User::where('email', $request->email)->exists();

        return response()->json([
            'success' => true,
            'exists' => $exists,
            'email' => $request->email
        ]);
    }

    public function updateOwner(Request $request, User $user)
    {
        if (auth()->user()?->hasRole('Cliente')) {
            abort(403, 'No tienes acceso para cambiar el owner de un contacto.');
        }

        if (! $user->hasRole('Cliente')) {
            return back()->with('owner_error', 'Solo puedes cambiar el responsable de un representado.');
        }

        $data = $request->validate([
            'owner_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $owner = $this->activeHubspotOwnerForUser((int) $data['owner_user_id']);

        if (! $owner) {
            return back()->with('owner_error', 'El owner seleccionado no esta activo o no tiene Owner de HubSpot asociado.');
        }

        $user->forceFill($this->appOwnerUpdateAttributes(
            (int) $owner->user_id,
            (string) $owner->hubspot_owner_id
        ))->save();

        if (Schema::hasColumn('negocios', 'hubspot_owner_id')) {
            Negocio::where('user_id', $user->id)->update([
                'hubspot_owner_id' => (string) $owner->hubspot_owner_id,
            ]);
        }

        Log::info('Owner de contacto actualizado desde COS', [
            'client_id' => $user->id,
            'new_owner_user_id' => (int) $owner->user_id,
            'new_hubspot_owner_id' => (string) $owner->hubspot_owner_id,
            'changed_by_user_id' => auth()->id(),
        ]);

        return back()->with('owner_success', "Owner actualizado a {$owner->user_name} en la app.");
    }

    /**
     * Keeps a residual phase balance visible to staff while removing it from
     * the solicitante COS and its payment flow. No amount is changed and no
     * external project data is written by this administrative decision.
     */
    public function updatePhasePaymentVisibility(Request $request, User $user)
    {
        if (auth()->user()?->hasRole('Cliente')) {
            abort(403, 'No tienes acceso para cambiar la visibilidad de pagos.');
        }

        if (! $user->hasRole('Cliente')) {
            return back()->with('phase_visibility_error', 'Solo se puede cambiar la visibilidad de fases de solicitantes.');
        }

        $data = $request->validate([
            'project_id' => ['required', 'string', 'max:255'],
            'phase' => ['required', 'integer', 'in:1,2,3,98,99'],
            'hidden' => ['required', 'boolean'],
        ]);

        $purchase = Compras::query()
            ->where('id_user', $user->id)
            ->where('source', TeamleaderPhasePaymentService::PURCHASE_SOURCE)
            ->where('pagado', 0)
            ->get()
            ->first(fn (Compras $item) => (string) data_get($item->metadata, 'teamleader_project_id') === $data['project_id']
                && (int) data_get($item->metadata, 'phase', $item->phasenum) === (int) $data['phase']);

        if (! $purchase) {
            return back()->with('phase_visibility_error', 'No se encontró una fase pendiente para actualizar.');
        }

        $hidden = $request->boolean('hidden');
        $metadata = $purchase->metadata ?? [];
        if ($hidden) {
            $metadata['hidden_from_client'] = true;
            $metadata['hidden_from_client_at'] = now()->toIso8601String();
            $metadata['hidden_from_client_by'] = auth()->id();
        } else {
            unset(
                $metadata['hidden_from_client'],
                $metadata['hidden_from_client_at'],
                $metadata['hidden_from_client_by']
            );
        }

        $purchase->forceFill(['metadata' => $metadata])->save();

        Log::info('Visibilidad de fase actualizada desde COS interno', [
            'solicitante_id' => $user->id,
            'project_id' => $data['project_id'],
            'phase' => (int) $data['phase'],
            'hidden_from_client' => $hidden,
            'changed_by_user_id' => auth()->id(),
        ]);

        return back()->with(
            'phase_visibility_success',
            $hidden
                ? 'La fase ya no se muestra al solicitante. El saldo se conserva para revisión interna.'
                : 'La fase vuelve a mostrarse al solicitante como saldo pendiente.'
        );
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        return view('crud.users.create');
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:254'],
            'passport' => ['nullable', 'string', 'max:170', Rule::unique('users', 'passport')],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
        ]);

        $user = DB::transaction(function () use ($data): User {
            $user = User::create([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'passport' => $data['passport'] ?? null,
                'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(64)),
                'email_verified_at' => now(),
            ]);
            $user->syncRoles(['Cliente']);
            app(\App\Services\LeadConversionService::class)->convertFor($user);

            return $user;
        });

        try {
            $status = \Illuminate\Support\Facades\Password::broker()->sendResetLink(['email' => $user->email]);
        } catch (\Throwable $exception) {
            Log::warning('CRM: no se pudo enviar el enlace inicial a un representado creado por administración', [
                'user_id' => $user->id,
                'exception_type' => $exception::class,
            ]);
            $status = \Illuminate\Support\Facades\Password::RESET_THROTTLED;
        }

        return redirect()->route('crud.users.index')->with(
            $status === \Illuminate\Support\Facades\Password::RESET_LINK_SENT ? 'success' : 'warning',
            $status === \Illuminate\Support\Facades\Password::RESET_LINK_SENT
                ? 'Contacto/representado creado. Enviamos un enlace para que establezca su contraseña.'
                : 'El contacto/representado se creó, pero no se pudo enviar el enlace. Puede solicitarlo desde «Olvidé mi contraseña».'
        );
    }

    public function mypassword(Request $request)
    {
        // Validación de datos
        $validatedData = $request->validate([
            'password' => 'required|min:8', // Laravel busca automáticamente un campo `password_confirmation`
        ]);

        // Actualiza la contraseña del usuario
        $user = Auth::user(); // Obtiene al usuario autenticado
        $user->password = bcrypt($request->password);
        $user->password_md5 = md5($request->password);
        $user->save();

        // Retorna una respuesta JSON
        return response()->json(['success' => true, 'message' => 'Contraseña actualizada correctamente']);
    }

    public function adminchangepassword(Request $request)
    {
        // Valida los datos del formulario
        $validatedData = $request->validate([
            'id' => 'required|exists:users,id',
            'password' => 'required|min:8',
        ], [
            'id.required' => 'El ID del usuario es obligatorio.',
            'id.exists' => 'El usuario especificado no existe.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos :min caracteres.',
        ]);

        // Encuentra al usuario
        $user = User::findOrFail($request->id);
        if ($user->isInternalUser()) {
            abort_unless(auth()->user()?->isSuperadmin(), 403);
        } else {
            $this->authorizeAdminOnly();
        }
        $this->authorizeInternalUserManagement($user);
        $this->protectSuperadminAccount($user);

        // Actualiza la contraseña
        $user->password = bcrypt($request->password);
        $user->password_md5 = md5($request->password);
        $user->save();

        // Retorna una respuesta JSON
        return response()->json(['success' => true, 'message' => 'Contraseña actualizada correctamente']);
    }


    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(User $user)
    {
        $this->authorizeInternalUserManagement($user);

        // Teamleader
        if (is_null($user->tl_id)) {
            $TLcontactByEmail = $this->teamleaderService->searchContactByEmail($user->email);

            if (is_null($TLcontactByEmail)) {
                $newContact = $this->teamleaderService->createContact($user);
                $user->tl_id = $newContact['id'];
            } else {
                $user->tl_id = $TLcontactByEmail['id'];
            }

            $user->save();
        }

        $TLcontact = $this->teamleaderService->getContactById($user->tl_id);
        $TLdeals = $this->teamleaderService->getDealsByContactId($user->tl_id);

        // HubSpot
        if (is_null($user->hs_id)) {
            $HScontactByEmail = $this->hubspotService->searchContactByEmail($user->email);
            $user->hs_id = $HScontactByEmail['id'];
            $user->save();
        }

        $HScontact = $this->hubspotService->getContactById($user->hs_id);
        $HSdeals = $this->hubspotService->getDealsByContactId($user->hs_id);

        // Monday
        if ($user->monday_id) {
            $query = "
                items(ids: [{$user->monday_id}]) {
                    id
                    name
                    column_values {
                        id
                        text
                    }
                }
            ";

            $result = json_decode(json_encode(Monday::customQuery($query)), true);
            $mondayUserDetails = $result['items'][0] ?? null;
        } else {
            $mondayUserDetails = $this->searchUserInMonday($user->passport, $user);
        }

        return view('crud.users.status', compact('TLcontact', 'TLdeals', 'HScontact', 'HSdeals', 'mondayUserDetails'));
    }

    public function getuserstatus_ventas(Agcliente $agcliente)
    {
        $userpre = User::where('passport', '=', $agcliente->IDCliente)->get();

        $user = $userpre[0];
    }

    public function my_status()
    {
        $user = Auth::user();

        /*INFO DE MONDAY*/


        //Tablas que NO voy a llamar
        $preventmondayids = [
            "3016568563",
            "3016439235",
            "3016427689",
            "3016425138",
            "2922023945",
            "2921955649",
            "2840594467",
            "2369283634",
            "2267403210",
            "2178303858",
            "2135021222",
            "1721146413",
            "1708668268",
            "1708668252",
            "1531350971",
            "1078272587",
            "1078272574",
            "1078272554",
            "1029708419",
            "867510225",
        ];

        //me traigo todas las tablas de monday
        $mondayboards_temp = json_decode(json_encode(Monday::customQuery("boards (limit: 500) { id name }")),true);

        $mondayboards = $mondayboards_temp["boards"];

        $usuario_mdy = [];

        $vartest = 0;

        //proceso la informacion

        foreach ($mondayboards as $key => $value) {
            if (!str_contains($value["name"], 'Subelementos de ')) {
                if( !in_array($value["id"], $preventmondayids) ){

                    //me traigo toda la informacion de una tabla en especifico

                    $mondayboards_temp = json_decode(json_encode(Monday::customQuery("boards (ids: " . $value["id"] . ")  { id name items { name column_values { title text id } } }")),true);

                    //proceso la informacion

                    foreach ($mondayboards_temp["boards"][0]["items"] as $key => $item) {
                        foreach ($item["column_values"] as $keycv => $cv) {
                            if ($cv["id"]=="enlace"){
                                if ($cv["text"]="https://app.sefaruniversal.com/tree/". $user->passport){
                                    $vartest = 1;
                                    $usuario_mdy = $item;
                                    $usuario_mdy["tabla_nombre"] = $mondayboards_temp["boards"][0]["name"];
                                }
                                break;
                            }
                        }
                        if($vartest==1){
                            break;
                        }
                    };
                }

            }

            if($vartest==1){
                break;
            }

        }

        /*

                Traigo la información necesaria desde la base de datos

        */
        $servicioHS = Servicio::all();
        $referidosHS = HsReferido::all();
        $familiaresR = Agcliente::where('IDCliente', '=', $user->passport)->get();

        // Llamo a la Api Key de Hubspot
        $hubspot = HubSpot\Factory::createWithAccessToken(config('services.hubspot.key'));

        /*

            Clientes

        */

        //Llamo a la libreria de Clientes de Hubspot y establezco los parametros que voy a usar para la busqueda. En este caso, solo basta el EMAIL del cliente

        $filter = new \HubSpot\Client\Crm\Contacts\Model\Filter();
        $filter
            ->setOperator('EQ')
            ->setPropertyName('email')
            ->setValue($user->email);

        $filterGroup = new \HubSpot\Client\Crm\Contacts\Model\FilterGroup();
        $filterGroup->setFilters([$filter]);

        $searchRequest = new \HubSpot\Client\Crm\Contacts\Model\PublicObjectSearchRequest();
        $searchRequest->setFilterGroups([$filterGroup]);

        //Llamo a todas las propiedades de Hubspot (Si el dia de mañana hay que añadir algo nuevo, la ventaja que tenemos es que ya me estoy trayendo todos los elementos del arreglo)

        $searchRequest->setProperties([
            "aacs_madre",
            "aacs_padre",
            "acta_de_divorcio",
            "activo",
            "aircall_last_call_at",
            "anos_en_residencia_actual",
            "antecedentes_penales_apostillada",
            "apellido_de_casada",
            "apellido_jotform",
            "apellidos___nombre",
            "apellidos_miembro_de_familia_1",
            "apellidos_miembro_de_familia_2",
            "apellidos_miembro_de_familia_3",
            "apellidos_miembro_de_familia_4",
            "apellidos_miembro_de_familia_5",
            "aplicar_cupon",
            "apto_otros_procesos",
            "arbol_genealogico",
            "atribucion_a_marketing",
            "autorizacion_memoramdum_administrativo",
            "autorizacion_para_certificado_cil",
            "autorizacion_para_subsanacion",
            "autorizacion_recurso_de_alzada",
            "bic___swift",
            "calle",
            "captador",
            "carta_motivada",
            "carta_motivada__pendiente_por_revision_",
            "carta_motivada__sin_corregir_",
            "caso_especial",
            "categoria_segun_la_edad",
            "ccse",
            "ccse_archivado_espana",
            "ccse_resultado",
            "certificado_cil",
            "certificado_de_estudio_simple",
            "cif",
            "ciudad_de_nacimiento",
            "ciudad_destino",
            "ciudad_origen",
            "cliente",
            "clientes_formalizados_notificados",
            "clientes_formalizados_sin_notificacion",
            "cm___quemado",
            "cnat___declaracion_sust__de_docs_",
            "codigo_consulta_ministerio",
            "codigo_de_referencia",
            "company_size",
            "constancia_de_residencia",
            "conyuge_interesado_en_proceso",
            "coordinador",
            "coordinador__historico_",
            "cualificacion_profesional",
            "cuantos_hijos_tiene_",
            "cuenta_con_un_patrocinador_que_lo_espere_en_estados_unidos_",
            "cuestionario_recurso_de_alzada",
            "cumbre_5_septiembre",
            "cumpleanos",
            "cupon",
            "date_of_birth",
            "days_to_close",
            "declaracion_cil",
            "declaracion_de_emolumentos",
            "declaracion_jurada_de_residencia",
            "degree",
            "dele",
            "departamento_sefar_universal",
            "detalle_de_la_solicitud",
            "df_active_subscriptions",
            "df_all_payments",
            "df_billing_contact",
            "df_billing_profile",
            "df_canceled_subscriptions",
            "df_discount",
            "df_last_paid_amount",
            "df_last_payment_result_text",
            "df_last_product_purchased",
            "df_next_payment_date",
            "df_outstanding_amount",
            "df_payment_status",
            "df_reference_number",
            "df_remaining_balance",
            "df_stripe_account_id",
            "df_stripe_customer_id",
            "df_tax_amount",
            "df_total_payments_2020",
            "df_total_payments_2021",
            "df_transaction_date",
            "direccion_en_el_pais_de_origen",
            "direccion_jotform",
            "doc__entregados_a_rafaela_almeida",
            "documentos",
            "edad_ninos",
            "edo_civil",
            "el_solicitante_es_el_responsable_del_pago_",
            "email_2",
            "email_alternativo",
            "email_del_responsable_de_pago",
            "enlace_evento",
            "envento_zoom___ultimo",
            "estado_de_datos_y_documentos_de_los_antepasados",
            "etapa_de_ciclo_de_vida_sefar",
            "etiquetas",
            "evento_horarios",
            "evento_imagen__enlace_completo_",
            "fase_actual",
            "fcje",
            "fcje_familiar",
            "fcje_madre",
            "fcje_padre",
            "fecha",
            "fecha_caducidad_pasaporte",
            "fecha_de_caducidad_del_pasaporte",
            "fecha_de_confirmacion_del_cliente_como_recibido__juramentacion_",
            "fecha_de_creacion_teamleader",
            "fecha_de_firma",
            "fecha_de_notificacion_al_cliente_por_email__juramentacion_",
            "fecha_de_retorno_mg_tours",
            "fecha_de_salida_mg_tours",
            "fecha_formalizacion__sistemas___no_tocar_",
            "fecha_nac",
            "field_of_study",
            "first_conversion_date",
            "first_conversion_event_name",
            "first_deal_created_date",
            "flexibilidad_mg_tours",
            "fuente_sefar",
            "gender",
            "genero",
            "gestoria_sefar__documentos_",
            "graduation_date",
            "grupo_familiar",
            "hora_evento__espana_",
            "horario_de_llamada",
            "horario_de_preferencia_para_contactarlo",
            "hs_additional_emails",
            "hs_all_assigned_business_unit_ids",
            "hs_all_contact_vids",
            "hs_analytics_first_touch_converting_campaign",
            "hs_analytics_last_touch_converting_campaign",
            "hs_avatar_filemanager_key",
            "hs_buying_role",
            "hs_calculated_form_submissions",
            "hs_calculated_merged_vids",
            "hs_calculated_mobile_number",
            "hs_calculated_phone_number",
            "hs_calculated_phone_number_area_code",
            "hs_calculated_phone_number_country_code",
            "hs_calculated_phone_number_region_code",
            "hs_clicked_linkedin_ad",
            "hs_content_membership_email",
            "hs_content_membership_email_confirmed",
            "hs_content_membership_follow_up_enqueued_at",
            "hs_content_membership_notes",
            "hs_content_membership_registered_at",
            "hs_content_membership_registration_domain_sent_to",
            "hs_content_membership_registration_email_sent_at",
            "hs_content_membership_status",
            "hs_conversations_visitor_email",
            "hs_count_is_unworked",
            "hs_count_is_worked",
            "hs_created_by_conversations",
            "hs_created_by_user_id",
            "hs_createdate",
            "hs_date_entered_customer",
            "hs_date_entered_evangelist",
            "hs_date_entered_lead",
            "hs_date_entered_marketingqualifiedlead",
            "hs_date_entered_opportunity",
            "hs_date_entered_other",
            "hs_date_entered_salesqualifiedlead",
            "hs_date_entered_subscriber",
            "hs_date_exited_customer",
            "hs_date_exited_evangelist",
            "hs_date_exited_lead",
            "hs_date_exited_marketingqualifiedlead",
            "hs_date_exited_opportunity",
            "hs_date_exited_other",
            "hs_date_exited_salesqualifiedlead",
            "hs_date_exited_subscriber",
            "hs_document_last_revisited",
            "hs_email_bad_address",
            "hs_email_customer_quarantined_reason",
            "hs_email_domain",
            "hs_email_hard_bounce_reason",
            "hs_email_hard_bounce_reason_enum",
            "hs_email_quarantined",
            "hs_email_quarantined_reason",
            "hs_email_recipient_fatigue_recovery_time",
            "hs_email_sends_since_last_engagement",
            "hs_emailconfirmationstatus",
            "hs_facebook_ad_clicked",
            "hs_facebook_click_id",
            "hs_facebookid",
            "hs_feedback_last_nps_follow_up",
            "hs_feedback_last_nps_rating",
            "hs_feedback_last_survey_date",
            "hs_feedback_show_nps_web_survey",
            "hs_first_engagement_object_id",
            "hs_first_subscription_create_date",
            "hs_google_click_id",
            "hs_googleplusid",
            "hs_has_active_subscription",
            "hs_ip_timezone",
            "hs_is_contact",
            "hs_is_unworked",
            "hs_last_sales_activity_date",
            "hs_last_sales_activity_timestamp",
            "hs_last_sales_activity_type",
            "hs_lastmodifieddate",
            "hs_latest_sequence_ended_date",
            "hs_latest_sequence_enrolled",
            "hs_latest_sequence_enrolled_date",
            "hs_latest_sequence_finished_date",
            "hs_latest_sequence_unenrolled_date",
            "hs_latest_source_timestamp",
            "hs_latest_subscription_create_date",
            "hs_lead_status",
            "hs_legal_basis",
            "hs_linkedin_ad_clicked",
            "hs_linkedinid",
            "hs_marketable_reason_id",
            "hs_marketable_reason_type",
            "hs_marketable_status",
            "hs_marketable_until_renewal",
            "hs_merged_object_ids",
            "hs_object_id",
            "hs_pinned_engagement_id",
            "hs_pipeline",
            "hs_predictivecontactscore_v2",
            "hs_predictivescoringtier",
            "hs_read_only",
            "hs_sa_first_engagement_date",
            "hs_sa_first_engagement_descr",
            "hs_sa_first_engagement_object_type",
            "hs_sales_email_last_clicked",
            "hs_sales_email_last_opened",
            "hs_searchable_calculated_international_mobile_number",
            "hs_searchable_calculated_international_phone_number",
            "hs_searchable_calculated_mobile_number",
            "hs_searchable_calculated_phone_number",
            "hs_sequences_actively_enrolled_count",
            "hs_sequences_enrolled_count",
            "hs_sequences_is_enrolled",
            "hs_testpurge",
            "hs_testrollback",
            "hs_time_between_contact_creation_and_deal_close",
            "hs_time_between_contact_creation_and_deal_creation",
            "hs_time_in_customer",
            "hs_time_in_evangelist",
            "hs_time_in_lead",
            "hs_time_in_marketingqualifiedlead",
            "hs_time_in_opportunity",
            "hs_time_in_other",
            "hs_time_in_salesqualifiedlead",
            "hs_time_in_subscriber",
            "hs_time_to_first_engagement",
            "hs_time_to_move_from_lead_to_customer",
            "hs_time_to_move_from_marketingqualifiedlead_to_customer",
            "hs_time_to_move_from_opportunity_to_customer",
            "hs_time_to_move_from_salesqualifiedlead_to_customer",
            "hs_time_to_move_from_subscriber_to_customer",
            "hs_timezone",
            "hs_twitterid",
            "hs_unique_creation_key",
            "hs_updated_by_user_id",
            "hs_user_ids_of_all_notification_followers",
            "hs_user_ids_of_all_notification_unfollowers",
            "hs_user_ids_of_all_owners",
            "hs_whatsapp_phone_number",
            "hubspot_owner_assigneddate",
            "id_app",
            "id_de_jotform",
            "id_monday",
            "identificacion_contable_del_cliente",
            "ingresar_numero_de_cupon",
            "institucion_hijo_1",
            "institucion_hijo_2",
            "institucion_hijo_3",
            "institucion_hijo_4",
            "institucion_hijo_5",
            "ip_city",
            "ip_country",
            "ip_country_code",
            "ip_latlon",
            "ip_state",
            "ip_state_code",
            "ip_zipcode",
            "it_email",
            "job_function",
            "justificante_consignacion_fcje_r__de_alzada",
            "justificante_memorandum_administrativo",
            "justificante_ministerio_justicia__intencion_de_subsanar_",
            "justificante_ministerio_justicia__subsanado_",
            "justificante_recurso_de_alzada",
            "justificante_resguardo_de_presentacion",
            "justificante_subsanacion_de_vinculaciones",
            "justificante_subsanacion_por_consanguinidad",
            "last_aircall_call_outcome",
            "last_used_aircall_phone_number",
            "last_used_aircall_tags",
            "lastmodifieddate",
            "linaje",
            "linea_de_venezuela",
            "literal_de_nacimiento_conyuge_espanol",
            "marital_status",
            "mensaje_chat_bot",
            "military_status",
            "n000__referido_por__clonado_",
            "n1__aacs_introducido_asociacion",
            "n1__acta_notarial",
            "n1__f__peticion_por_genealogia",
            "n1__f__solicitado_por_genealogia",
            "n2__aacs_notificacion_aprobado",
            "n2__aiv_notificacion_aprobado",
            "n2__f__de_solicitud_al_cliente",
            "n2__f_solicitud_mayor_info",
            "n2__fecha_aacs_notificacion_aprobado",
            "n3__estatus_de_nacionalidad",
            "n3__f___recordatorio_filiacion",
            "n3__fcje_registro",
            "n3__fecha_de_recordatorio",
            "n4__aacs_retirado_asociacion",
            "n4__f__entregado_genealogia",
            "n4__f__enviada_a_genealogia",
            "n4__fcje_certifi__descargado",
            "n4__otros_nombres",
            "n5__fecha_de_registro",
            "n6__aacs_recibido_en_espana",
            "n6__aiv_recibido_en_espana",
            "nacionalidad_solicitada",
            "no_de_iban",
            "no_de_identificacion_nacional__nif_",
            "nombre_completo_del_conyuge",
            "nombre_completo_del_tutor_o_representante_legal",
            "nombre_en_pasaporte",
            "nombre_evento",
            "nombre_hijo_1",
            "nombre_hijo_2",
            "nombre_hijo_3",
            "nombre_hijo_4",
            "nombre_hijo_5",
            "nombre_jotform",
            "nombre_miembro_de_familia_1",
            "nombre_miembro_de_familia_2",
            "nombre_miembro_de_familia_3",
            "nombre_miembro_de_familia_4",
            "nombre_miembro_de_familia_5",
            "nombre_responsable__pago",
            "nombres_y_apellidos_de_madre",
            "nombres_y_apellidos_del_padre",
            "num_associated_deals",
            "num_conversion_events",
            "num_unique_conversion_events",
            "numero",
            "numero_de_adultos",
            "numero_de_expediente",
            "numero_de_ninos",
            "numero_de_pasaporte",
            "numero_de_pasaporte_del_tutor_o_representante_legal",
            "numero_pasaporte_responsable_pago",
            "opt_in_emails_de_marketing",
            "otros_servicios___mg_tours",
            "pagos_completos",
            "pagos_incompletos",
            "pais_de_expedicion_del_pasaporte",
            "pais_de_nacimiento",
            "pais_de_residencia",
            "pais_destino",
            "pais_origen",
            "pais_ubicacion_mg_tours",
            "paises_donde_ha_residido_en_los_ultimos_5_anos",
            "partida_de_matrimonio_apostillada",
            "partida_de_matrimonio_compulsada",
            "partida_de_matrimonio_de_padres",
            "partida_de_matrimonio_espana",
            "partida_de_matrimonio_simple",
            "partida_de_matrimonio_simple__",
            "partida_de_nacimiento_apostillada",
            "partida_de_nacimiento_compulsada",
            "partida_de_nacimiento_en_formato_digital",
            "partida_de_nacimiento_hijos_menores",
            "partida_de_nacimiento_madre_apostillada",
            "partida_de_nacimiento_padre_apostillada",
            "partida_de_nacimiento_simple",
            "partida_de_nacimiento_simple__",
            "partida_nacimiento_en_espana",
            "pasaporte__documento_",
            "pasaporte_apostillado",
            "pasaporte_completo",
            "pasaporte_compulsado",
            "pasaporte_habla_no_hispana",
            "pasaporte_nacionalidad",
            "pasaporte_simple",
            "pasaporte_simple_o_cedula",
            "persona_encargada_de_la_toma_de_decisiones",
            "plantilla_interna_carta_de_naturaleza",
            "plantilla_interna_del_ministerio",
            "poder_apostillado",
            "poder_compulsado",
            "poder_entre_tutores",
            "poder_general_para_pleitos",
            "poder_notariado_consulado",
            "poder_notariado_espana",
            "posee_otra_nacionalidad_ademas_de_la_venezolana_",
            "print_screen",
            "prioridad",
            "profesion",
            "provincia",
            "recent_conversion_date",
            "recent_conversion_event_name",
            "recent_deal_amount",
            "recent_deal_close_date",
            "recurso_alzada__notificacion_1_",
            "recurso_alzada__notificacion_2_",
            "referido_por",
            "referido_por_",
            "referidopor",
            "registro_cupon",
            "registro_de_nacimiento",
            "registro_pago",
            "relationship_status",
            "requerimientos_de_viaje",
            "requiere_tutor_o_representante_legal_",
            "resguardo_ccse",
            "resguardo_dele",
            "resolucion_denegatoria",
            "retirado",
            "school",
            "sefar_score",
            "seniority",
            "servicio_solicitado",
            "servicio_solicitado___gestion_documental",
            "servicio_solicitado__contacto_",
            "servicio_solicitado__otros_",
            "servicio_traduccion_ap__sefar_",
            "si_no",
            "sin_cita_ccse",
            "start_date",
            "stripe_form__transaction_id",
            "subsanacion__notificacion_1_",
            "subsanacion__notificacion_2_",
            "subsanacion__notificacion_3_",
            "sugerencias_mg_tours",
            "supervisor_de_ventas",
            "teamleader_id",
            "test_hs_monto",
            "tiene_algun_familiar_con_certificado_de_la_fcje_",
            "tiene_algun_familiar_que_este_o_haya_realizado_algun_proceso_con_nosotros_",
            "tiene_alguno_de_estos_familiares_con_nacionalidad_espanola_o_de_un_pais_de_la_ue_",
            "tiene_antepasados_espanoles",
            "tiene_antepasados_italianos",
            "tiene_hijos_",
            "tiene_residencia_permanente_en_algun_otro_pais_",
            "tienes_hijos_menores_de_18_anos_",
            "tipo_de_pasajero",
            "tipo_de_servicio_mg_tours",
            "tipo_de_visa_a_solicitar",
            "total_a_facturar",
            "total_revenue",
            "transaction_id",
            "utm_campaign",
            "utm_medium",
            "utm_source",
            "veces_casado",
            "vinculacion_1",
            "vinculacion_2",
            "vinculacion_3",
            "vinculo_antepasados",
            "vinculo_miembro_de_familia_1",
            "vinculo_miembro_de_familia_2",
            "vinculo_miembro_de_familia_3",
            "vinculo_miembro_de_familia_4",
            "vinculo_miembro_de_familia_5",
            "whatsapp",
            "whatsappeitor",
            "work_email",
            "ya_hiciste_tu_solicitud_de_nacionalidad_",
            "zoom_webinar_attendance_average_duration",
            "zoom_webinar_attendance_count",
            "zoom_webinar_joinlink",
            "zoom_webinar_registration_count",
            "firstname",
            "hs_analytics_first_url",
            "hs_email_delivered",
            "hs_email_optout_14133196",
            "hs_email_optout_16158875",
            "hs_email_optout_17511988",
            "twitterhandle",
            "currentlyinworkflow",
            "followercount",
            "hs_analytics_last_url",
            "hs_email_open",
            "lastname",
            "hs_analytics_num_page_views",
            "hs_email_click",
            "salutation",
            "twitterprofilephoto",
            "email",
            "hs_analytics_num_visits",
            "hs_email_bounce",
            "hs_persona",
            "hs_social_last_engagement",
            "hs_analytics_num_event_completions",
            "hs_email_optout",
            "hs_social_twitter_clicks",
            "mobilephone",
            "phone",
            "fax",
            "hs_analytics_first_timestamp",
            "hs_email_last_email_name",
            "hs_email_last_send_date",
            "hs_social_facebook_clicks",
            "address",
            "engagements_last_meeting_booked",
            "engagements_last_meeting_booked_campaign",
            "engagements_last_meeting_booked_medium",
            "engagements_last_meeting_booked_source",
            "hs_analytics_first_visit_timestamp",
            "hs_email_last_open_date",
            "hs_latest_meeting_activity",
            "hs_sales_email_last_replied",
            "hs_social_linkedin_clicks",
            "hubspot_owner_id",
            "notes_last_contacted",
            "notes_last_updated",
            "notes_next_activity_date",
            "num_contacted_notes",
            "num_notes",
            "owneremail",
            "ownername",
            "surveymonkeyeventlastupdated",
            "webinareventlastupdated",
            "city",
            "hs_analytics_last_timestamp",
            "hs_email_last_click_date",
            "hs_social_google_plus_clicks",
            "hubspot_team_id",
            "linkedinbio",
            "twitterbio",
            "hs_all_owner_ids",
            "hs_analytics_last_visit_timestamp",
            "hs_email_first_send_date",
            "hs_social_num_broadcast_clicks",
            "state",
            "hs_all_team_ids",
            "hs_analytics_source",
            "hs_email_first_open_date",
            "hs_latest_source",
            "zip",
            "country",
            "hs_all_accessible_team_ids",
            "hs_analytics_source_data_1",
            "hs_email_first_click_date",
            "hs_latest_source_data_1",
            "linkedinconnections",
            "hs_analytics_source_data_2",
            "hs_email_is_ineligible",
            "hs_language",
            "hs_latest_source_data_2",
            "kloutscoregeneral",
            "hs_analytics_first_referrer",
            "hs_email_first_reply_date",
            "jobtitle",
            "photo",
            "hs_analytics_last_referrer",
            "hs_email_last_reply_date",
            "message",
            "closedate",
            "hs_analytics_average_page_views",
            "hs_email_replied",
            "hs_analytics_revenue",
            "hs_lifecyclestage_lead_date",
            "hs_lifecyclestage_marketingqualifiedlead_date",
            "hs_lifecyclestage_opportunity_date",
            "lifecyclestage",
            "hs_lifecyclestage_salesqualifiedlead_date",
            "createdate",
            "hs_lifecyclestage_evangelist_date",
            "hs_lifecyclestage_customer_date",
            "hubspotscore",
            "company",
            "hs_lifecyclestage_subscriber_date",
            "hs_lifecyclestage_other_date",
            "website",
            "numemployees",
            "annualrevenue",
            "industry",
            "associatedcompanyid",
            "associatedcompanylastupdated",
            "hs_predictivecontactscorebucket",
            "hs_predictivecontactscore",
        ]);

        //Hago la busqueda del cliente
        $contactHS = $hubspot->crm()->contacts()->searchApi()->doSearch($searchRequest);

        //sago solo el id del contacto:
        $idcontact = $contactHS['results'][0]['id'];

        /*

                DEALS

        */

        // Asignar el id del cliente en Hubspot para el query

        $publicObjectId1 = new PublicObjectId([
            'id' => $idcontact
        ]);

        $batchInputPublicObjectId = new BatchInputPublicObjectId([
            'inputs' => [$publicObjectId1],
        ]);

        //Obtener los Deals del Cliente

        $dealIdsHS = $hubspot->crm()->associations()->batchApi()->read('contact', 'deal', $batchInputPublicObjectId);

        //Crear arreglo donde se van a almacenar los Deals de los clientes (puede haber mas de uno)

        $dealsData = [];

        //Propiedades de los Deals de Hubspot

        $arreglo_propiedades = [
            "a_p_nacimiento_apostillado_traducido",
            "a_p_residencia_apostillado_traducido",
            "a_p_simple_apostillados_nacimiento",
            "a_p_simple_apostillados_residencia_1e",
            "a_p_simple_apostillados_residencia_2",
            "acta_defuncion_conyuge_apostillada",
            "amount_in_home_currency",
            "analista_de_ventas",
            "anexo_i",
            "anexo_ii",
            "anexo_iii",
            "anexo_v",
            "apellidos_del_cliente",
            "argumento_de_ventas__new_",
            "autorizacion___cuestionario",
            "autorizacion_memorandum_administrativo",
            "autorizacion_recurso_de_alzada",
            "autorizacion_subsanacion",
            "carta_motivada",
            "carta_nat_pagado",
            "carta_nat_preestab",
            "certificacion_academica_estudios",
            "certificacion_laboral",
            "certificado_ccse",
            "cliente__numero",
            "codigo_de_consulta_ministerio",
            "constancia_membresia_asociaciones_gremiales__si_aplica_",
            "constancia_nacimiento_simple_apostillada",
            "contenido_pragmatico_apostillado",
            "cualificacion_profesional",
            "cuestionario",
            "days_to_close",
            "deal_currency_code",
            "declaracion_cil",
            "declaracion_emolumentos",
            "declaracion_inscripcion_de_nacimiento",
            "declaracion_jurada_de_residencia",
            "df_billing_contact",
            "df_currency",
            "df_discount_code",
            "df_mode",
            "df_order_id",
            "df_payment_method",
            "df_payment_processor",
            "df_payment_status",
            "df_payment_type",
            "df_product_name",
            "df_quantity",
            "df_source",
            "df_subscription_frequency",
            "df_tax_amount",
            "df_tax_rate",
            "diligencias_de_ordenacion",
            "dni_progenitores",
            "documentacion_ejercicio_profesional",
            "documentacion_fase_1_solicitada",
            "documentacion_fase_2_solicitada",
            "documentacion_fase_3_solicitada",
            "documento_de_acreditacion_de_nacionalidad",
            "documentos",
            "enlace_proyecto__documentacion_",
            "estatus__genealogia",
            "etiquetas",
            "fase_0_pagado",
            "fase_1_pagado",
            "fase_1_preestab",
            "fase_2_pagado",
            "fase_2_preestab",
            "fase_3_pagado",
            "fase_3_preestab",
            "fcje",
            "fcje_pagado",
            "fcje_preestab",
            "fecha_de_aceptacion",
            "fecha_de_cobro",
            "fecha_de_confirmacion_del_cliente_como_recibido__juramentacion_",
            "fecha_de_nacimiento",
            "fecha_de_notificacion_al_cliente_por_email__juramentacion_",
            "fecha_de_rechazo",
            "fecha_de_resolucion",
            "fecha_en_la_que_se_anadio",
            "fecha_fase_0_pagado",
            "fecha_fase_1_pagado",
            "fecha_fase_2_pagado",
            "fecha_fase_3_pagado",
            "formalizacion_d__judicial",
            "formalizacion_r__alzada",
            "formulario_visa",
            "foto_visa",
            "fuente_teamleader",
            "genealogia_aprobada",
            "homologacion_de_titulo_de_otro_pais_apostillada__si_aplica_",
            "hs_acv",
            "hs_all_assigned_business_unit_ids",
            "hs_all_collaborator_owner_ids",
            "hs_all_deal_split_owner_ids",
            "hs_analytics_latest_source",
            "hs_analytics_latest_source_company",
            "hs_analytics_latest_source_contact",
            "hs_analytics_latest_source_data_1",
            "hs_analytics_latest_source_data_1_company",
            "hs_analytics_latest_source_data_1_contact",
            "hs_analytics_latest_source_data_2",
            "hs_analytics_latest_source_data_2_company",
            "hs_analytics_latest_source_data_2_contact",
            "hs_analytics_latest_source_timestamp",
            "hs_analytics_latest_source_timestamp_company",
            "hs_analytics_latest_source_timestamp_contact",
            "hs_analytics_source",
            "hs_analytics_source_data_1",
            "hs_analytics_source_data_2",
            "hs_arr",
            "hs_campaign",
            "hs_closed_amount",
            "hs_closed_amount_in_home_currency",
            "hs_created_by_user_id",
            "hs_date_entered_1077258",
            "hs_date_entered_1077260",
            "hs_date_entered_1077262",
            "hs_date_entered_1077264",
            "hs_date_entered_1077265",
            "hs_date_entered_1080083",
            "hs_date_entered_2923064",
            "hs_date_entered_2923065",
            "hs_date_entered_2923069",
            "hs_date_entered_2923070",
            "hs_date_entered_33873208",
            "hs_date_entered_33873209",
            "hs_date_entered_33873210",
            "hs_date_entered_33873213",
            "hs_date_entered_33873214",
            "hs_date_entered_429095",
            "hs_date_entered_429096",
            "hs_date_entered_429097",
            "hs_date_entered_429098",
            "hs_date_entered_429099",
            "hs_date_entered_429100",
            "hs_date_entered_429101",
            "hs_date_entered_45989641",
            "hs_date_entered_46040221",
            "hs_date_entered_53192618",
            "hs_date_entered_9037927",
            "hs_date_entered_9037928",
            "hs_date_entered_9037929",
            "hs_date_entered_9037930",
            "hs_date_entered_9037931",
            "hs_date_entered_9037932",
            "hs_date_entered_9037933",
            "hs_date_entered_appointmentscheduled",
            "hs_date_entered_closedlost",
            "hs_date_entered_closedwon",
            "hs_date_entered_contractsent",
            "hs_date_entered_decisionmakerboughtin",
            "hs_date_entered_presentationscheduled",
            "hs_date_entered_qualifiedtobuy",
            "hs_date_exited_1077258",
            "hs_date_exited_1077260",
            "hs_date_exited_1077262",
            "hs_date_exited_1077264",
            "hs_date_exited_1077265",
            "hs_date_exited_1080083",
            "hs_date_exited_2923064",
            "hs_date_exited_2923065",
            "hs_date_exited_2923069",
            "hs_date_exited_2923070",
            "hs_date_exited_33873208",
            "hs_date_exited_33873209",
            "hs_date_exited_33873210",
            "hs_date_exited_33873213",
            "hs_date_exited_33873214",
            "hs_date_exited_429095",
            "hs_date_exited_429096",
            "hs_date_exited_429097",
            "hs_date_exited_429098",
            "hs_date_exited_429099",
            "hs_date_exited_429100",
            "hs_date_exited_429101",
            "hs_date_exited_45989641",
            "hs_date_exited_46040221",
            "hs_date_exited_53192618",
            "hs_date_exited_9037927",
            "hs_date_exited_9037928",
            "hs_date_exited_9037929",
            "hs_date_exited_9037930",
            "hs_date_exited_9037931",
            "hs_date_exited_9037932",
            "hs_date_exited_9037933",
            "hs_date_exited_appointmentscheduled",
            "hs_date_exited_closedlost",
            "hs_date_exited_closedwon",
            "hs_date_exited_contractsent",
            "hs_date_exited_decisionmakerboughtin",
            "hs_date_exited_presentationscheduled",
            "hs_date_exited_qualifiedtobuy",
            "hs_deal_amount_calculation_preference",
            "hs_deal_stage_probability",
            "hs_deal_stage_probability_shadow",
            "hs_exchange_rate",
            "hs_forecast_amount",
            "hs_forecast_probability",
            "hs_is_closed",
            "hs_is_closed_won",
            "hs_is_deal_split",
            "hs_lastmodifieddate",
            "hs_likelihood_to_close",
            "hs_line_item_global_term_hs_discount_percentage",
            "hs_line_item_global_term_hs_discount_percentage_enabled",
            "hs_line_item_global_term_hs_recurring_billing_period",
            "hs_line_item_global_term_hs_recurring_billing_period_enabled",
            "hs_line_item_global_term_hs_recurring_billing_start_date",
            "hs_line_item_global_term_hs_recurring_billing_start_date_enabled",
            "hs_line_item_global_term_recurringbillingfrequency",
            "hs_line_item_global_term_recurringbillingfrequency_enabled",
            "hs_manual_forecast_category",
            "hs_merged_object_ids",
            "hs_mrr",
            "hs_next_step",
            "hs_num_associated_active_deal_registrations",
            "hs_num_associated_deal_registrations",
            "hs_num_associated_deal_splits",
            "hs_num_target_accounts",
            "hs_object_id",
            "hs_pinned_engagement_id",
            "hs_predicted_amount",
            "hs_predicted_amount_in_home_currency",
            "hs_priority",
            "hs_projected_amount",
            "hs_projected_amount_in_home_currency",
            "hs_read_only",
            "hs_tag_ids",
            "hs_tcv",
            "hs_time_in_1077258",
            "hs_time_in_1077260",
            "hs_time_in_1077262",
            "hs_time_in_1077264",
            "hs_time_in_1077265",
            "hs_time_in_1080083",
            "hs_time_in_2923064",
            "hs_time_in_2923065",
            "hs_time_in_2923069",
            "hs_time_in_2923070",
            "hs_time_in_33873208",
            "hs_time_in_33873209",
            "hs_time_in_33873210",
            "hs_time_in_33873213",
            "hs_time_in_33873214",
            "hs_time_in_429095",
            "hs_time_in_429096",
            "hs_time_in_429097",
            "hs_time_in_429098",
            "hs_time_in_429099",
            "hs_time_in_429100",
            "hs_time_in_429101",
            "hs_time_in_45989641",
            "hs_time_in_46040221",
            "hs_time_in_53192618",
            "hs_time_in_9037927",
            "hs_time_in_9037928",
            "hs_time_in_9037929",
            "hs_time_in_9037930",
            "hs_time_in_9037931",
            "hs_time_in_9037932",
            "hs_time_in_9037933",
            "hs_time_in_appointmentscheduled",
            "hs_time_in_closedlost",
            "hs_time_in_closedwon",
            "hs_time_in_contractsent",
            "hs_time_in_decisionmakerboughtin",
            "hs_time_in_presentationscheduled",
            "hs_time_in_qualifiedtobuy",
            "hs_unique_creation_key",
            "hs_updated_by_user_id",
            "hs_user_ids_of_all_notification_followers",
            "hs_user_ids_of_all_notification_unfollowers",
            "hs_user_ids_of_all_owners",
            "hubspot_owner_assigneddate",
            "id_del_contacto_asociado",
            "informe_juridico",
            "justificante_anuncio_demanda_judicial",
            "justificante_recurso_de_alzada",
            "justificante_subsanacion",
            "justificante_subsanacion_subsanacion",
            "mas_informacion",
            "monto_fase_1_pagado",
            "monto_fase_2_pagado",
            "monto_fase_3_pagado",
            "motivo_del_rechazo__explicacion_",
            "n10__fecha_asignacion_de_juez",
            "n10__justificante_de_formalizacion",
            "n10__justificante_de_formalizacion__enlace_",
            "n11__envio_redaccion_abogada",
            "n12__notas___no__expediente",
            "n1__enviada_al_cliente",
            "n1__fecha_de_registro_fcje",
            "n1__lugar_del_expediente",
            "n2__antecedentes_penales",
            "n2__ciudad_formalizacion",
            "n2__enviado_a_redaccion_informe",
            "n2__firmado_por_el_cliente",
            "n2__monto_pagado",
            "n3__contratos_y_permisos",
            "n3__f__vencimiento_ant__penal",
            "n3__gestionado___entregado",
            "n3__informe_cargado",
            "n4__certificado_descargado",
            "n4__f__venci__antec__penal_otro",
            "n4__notario___abogado",
            "n4__pago_tasa",
            "n5___f_solicitud_documentos",
            "n5__fecha_de_formalizacion",
            "n6__cil_preaprobado",
            "n6__f_venci_p_n_apostilla",
            "n6__fecha_acta_remitida_",
            "n7__enviado_al_dto_juridico",
            "n7__fecha_caducidad_pasaporte",
            "n7__fecha_de_resolucion",
            "n8__f_rec__solicitud_doc",
            "n9__notif__1__int__subsanar_",
            "no__pasaporte",
            "no_de_proyecto_tl",
            "nombre_cliente",
            "numero",
            "numero_de_telefono",
            "numero_de_telefono_movil",
            "origen",
            "p_m_apostillada",
            "p_m_apostillada_compulsada_y_traducida",
            "p_m_progenitores_simple_apostillada",
            "p_m_simple___apostillada__abuelos_",
            "p_m_simple___apostillada__bis_abuelos_",
            "p_m_simple__apostillada___padres_",
            "p_n_apostillada",
            "p_n_apostillada__padre_madre_",
            "p_n_apostillada__solicitante_",
            "p_n_apostillada_compulsada_y_traducida",
            "p_n_apostillada_inscripcion_fuera_de_plazo_espana",
            "p_n_espana_progenitores_del_inscrito",
            "p_n_espanola__abuela_",
            "p_n_espanola__abuelo_",
            "p_n_espanola__bis_abuelo_",
            "p_n_espanola__padre_madre_",
            "p_n_hijo_nieto_para_inscripcion",
            "p_n_simple",
            "p_n_simple_carta_de_naturaleza",
            "p_n_simple_hijos_menores_1",
            "p_n_simple_hijos_menores_2",
            "p_n_simple_hijos_menores_3",
            "p_n_simple_hijos_menores_4",
            "p_n_simple_ley_de_demoria_democratica",
            "pago_acumulado_por_negocio",
            "pago_cupon",
            "pago_registro",
            "partida_de_nacimiento_simple_apostillada",
            "partida_de_nacimiento_simple_apostillada_demanda_judicial",
            "partida_de_nacimiento_simple_apostillada_memorandum_administrativo",
            "partida_de_nacimiento_simple_apostillada_subsanacion",
            "pasaporte_apostillado_carta_de_naturaleza",
            "pasaporte_apostillado_compulsado",
            "pasaporte_compulsado",
            "pasaporte_del_solicitante__descendiente_de_espanol_",
            "pasaporte_espanol__abuelo_abuela_",
            "pasaporte_espanol__bisabuelo_bisabuela_",
            "pasaporte_espanol__padre_madre_",
            "pasaporte_espanol_progenitores",
            "pasaporte_simple",
            "pasaporte_simple_carta_de_naturaleza",
            "pasaporte_simple_demanda_judicial",
            "pasaporte_simple_ley_de_memoria_democratica",
            "pasaporte_simple_memorandum_administrativo",
            "pasaporte_simple_recursos_de_alzada",
            "pasaporte_simple_subsanacion",
            "pasaporte_simple_vigente",
            "pasaporte_simple_vigente_recurso_de_alzada",
            "planilla_de_datos_personales",
            "planilla_interna_carta_naturaleza",
            "pn_espanola__bis_abuela_",
            "poder_de_representacion_apostillado_legitimado",
            "poder_de_representacion_apostillado_notariado",
            "poder_de_representacion_compulsado_espana",
            "poder_de_representacion_en_consulado_de_espana",
            "poder_general_para_pleitos",
            "proyecto",
            "proyecto_tl",
            "representante_legal",
            "resolucion_denegatoria",
            "resolucion_estimatoria_nacionalidad",
            "se_trabaja_desde",
            "sentencia_de_divorcio_apostillada",
            "servicio_solicitado",
            "servicio_solicitado2",
            "supervisor_de_ventas",
            "titulo_universitario_apostillado",
            "vinculacion_1",
            "vinculacion_2",
            "vinculacion_3",
            "vinculacion_4",
            "visa_caducada",
            "dealname",
            "amount",
            "dealstage",
            "pipeline",
            "closedate",
            "createdate",
            "engagements_last_meeting_booked",
            "engagements_last_meeting_booked_campaign",
            "engagements_last_meeting_booked_medium",
            "engagements_last_meeting_booked_source",
            "hs_latest_meeting_activity",
            "hs_sales_email_last_replied",
            "hubspot_owner_id",
            "notes_last_contacted",
            "notes_last_updated",
            "notes_next_activity_date",
            "num_contacted_notes",
            "num_notes",
            "hs_createdate",
            "hubspot_team_id",
            "dealtype",
            "hs_all_owner_ids",
            "description",
            "hs_all_team_ids",
            "hs_all_accessible_team_ids",
            "num_associated_contacts",
            "closed_lost_reason",
            "closed_won_reason",
            "estatus_proceso"
        ];

        //Hago el llamado a Hubspot por cada deal que tenga el usuario... Seguramente se puede hacer el llamado a dos IDs distintos, pero no he revisado bien eso.

        if (isset($dealIdsHS['results'][0]['to'])){
            foreach ($dealIdsHS['results'][0]['to'] as $dealid){
                $dealsData[] = json_decode(json_encode($hubspot->crm()->deals()->basicApi()->getById($dealid['id'], $arreglo_propiedades , false)),true);
            }

            /*

                PIPELINES y DEALSTAGES

                Nota: el Pipeline que nos interesa, realmente, es el 94794, asi que solo deberiamos verificar si es el pipeline que aparece dentro de nuestro negocio abierto.

                Aqui solo hace el query del DealStage para obtener el porcentaje del proceso, y solo añade eso al arreglo.

            */

            foreach ($dealsData as $key => $deal){
                if ($deal["properties"]["pipeline"] == 94794 || $deal["properties"]["pipeline"] == "94794"){
                    $dealsData[$key]["dealstage"] = json_decode(json_encode($hubspot->crm()->pipelines()->pipelineStagesApi()->getById('deal', '94794', $deal["properties"]["dealstage"])),true);
                }
            }
        }

        return view('crud.users.status', compact('user', 'contactHS', 'dealsData', 'servicioHS', 'referidosHS', 'familiaresR', 'usuario_mdy'));
    }

    protected function getHubspotData($hsId)
    {
        // Ejecutar llamadas concurrentes
        $result = $this->hubspotService->executeConcurrent([
            'contact' => fn() => $this->hubspotService->getContactByIdPromise($hsId),
            'files' => fn() => $this->hubspotService->getEngagementsByContactIdPromise($hsId),
            'urls' => fn() => $this->hubspotService->getContactFileFieldsPromise($hsId),
            'deals' => fn() => $this->hubspotService->getDealsByContactIdPromise($hsId)
        ]);

        return $result;
    }

    protected function syncUserWithHubspot($user)
    {
        $HScontact = $this->hubspotService->searchContactByEmail($user->email)
                ?? $this->hubspotService->searchContactByPassport($user->passport);

        if (!$HScontact) {
            throw new \Exception("El contacto no se encontró en HubSpot ni por email ni por pasaporte.");
        }

        $user->update([
            'hs_id' => $HScontact['id'],
            'email' => $HScontact['properties']['email'] ?? $user->email,
            'nombres' => $HScontact['properties']['firstname'] ?? $user->nombres,
            'apellidos' => $HScontact['properties']['lastname'] ?? $user->apellidos
        ]);
    }



    /**
     * Procesa archivos de forma concurrente desde URLs de HubSpot
     *
     * @param array $urls Array de URLs a procesar
     * @param mixed $user Objeto del usuario
     * @param HubspotService $hubspotService Instancia del servicio
     * @return array Archivos procesados exitosamente
     */
    private function processFilesConcurrently(array $urls, $user, HubspotService $hubspotService): array
    {
        // 1. Configuración inicial
        $client = new Client(['timeout' => 15]);
        $processedFiles = [];

        // 2. Obtener archivos existentes en una sola consulta
        $existingFiles = File::where('IDCliente', $user->passport)
            ->pluck('file')
            ->toArray();

        // 3. Preparar promesas para descargas concurrentes
        $promises = [];
        $validFiles = [];

        foreach ($urls as $url) {
            try {
                $fileUrl = $hubspotService->getFileUrlFromFormIntegrations($url);
                if (!$fileUrl) continue;

                $filename = basename(parse_url($fileUrl, PHP_URL_PATH));
                $s3Path = "public/doc/{$user->passport}/{$filename}";

                // Verificar si ya existe
                if (in_array($filename, $existingFiles)) {
                    continue;
                }
                if (Storage::disk('s3')->exists($s3Path)) {
                    continue;
                }

                $validFiles[$filename] = $s3Path;
                $promises[$filename] = $client->getAsync($fileUrl);

            } catch (\Exception $e) {
                \Log::error("Error preparando descarga: {$e->getMessage()}");
            }
        }

        // 4. Ejecutar descargas concurrentes
        $responses = Promise\Utils::settle($promises)->wait();

        // 5. Procesar resultados
        foreach ($responses as $filename => $response) {
            if ($response['state'] !== 'fulfilled') {
                \Log::warning("Fallo descarga: {$filename}");
                continue;
            }

            try {
                $fileContent = $response['value']->getBody();
                $s3Path = $validFiles[$filename];

                // Subir a S3
                Storage::disk('s3')->put($s3Path, $fileContent);

                // Registrar en DB
                File::create([
                    'file' => $filename,
                    'location' => "public/doc/{$user->passport}/",
                    'IDCliente' => $user->passport,
                ]);

                $processedFiles[] = $filename;

            } catch (\Exception $e) {
                \Log::error("Error procesando {$filename}: {$e->getMessage()}");
            }
        }

        return $processedFiles;
    }

    public function edit(User $user)
{
    $this->authorizeInternalUserManagement($user);

    $startTime = microtime(true);
    $timing = \App\Support\CosPageTiming::current();
    $timing?->checkpoint('middleware', 'Autenticación, permisos y carga del usuario');

    // ==========================================
    // CACHE BÁSICO
    // ==========================================
    $imageUrls = $this->getRandomImages();
    $cos = app(\App\Services\CosHelperService::class)->get();
    $timing?->checkpoint('definitions', 'Definiciones del COS e imágenes');

    $pageSnapshot = app(\App\Services\ClientCosSnapshotService::class)->forPage($user);
    $negocios = $pageSnapshot['negocios'];
    $mondayData = $pageSnapshot['monday_data'];
    $cosAutoRefreshPending = (bool) ($pageSnapshot['refresh_pending'] ?? false);
    if ($timing) $timing->refreshPending = $cosAutoRefreshPending;
    $timing?->checkpoint('snapshot', 'Datos locales del COS y encolado');

    // ==========================================
    // GENEALOGÍA (CON CACHE)
    // ==========================================
    $genealogyService = new GenealogyService();
    $treeId = app(GenealogyTreeResolver::class)->resolveFor($user) ?? $user->passport;
    $genealogyData = $genealogyService->getProcessedTree($treeId);

    $columnasparatabla = $genealogyData['columnasparatabla'];
    $hayTatarabuelo = $genealogyData['hayTatarabuelo'];
    $timing?->checkpoint('genealogy', 'Árbol genealógico');

    // ==========================================
    // CUSTOMER ORDER STATUS
    // ==========================================
    $servicename = filled($user->servicio)
        ? Servicio::where('id_hubspot', 'like', $user->servicio . '%')->first()
        : null;
    $cosuserFinal = $pageSnapshot['cos'];
    $timing?->checkpoint('service', 'Servicio del representado');

    // ==========================================
    // DATOS ADICIONALES
    // ==========================================
    $comprasConDealNoPagadas = Compras::where('deal_id', '!=', null)
        ->where('pagado', 0)
        ->where('id_user', $user->id)
        ->get();
    $timing?->checkpoint('pending_deal_purchases', 'Compras pendientes con negocio');

    $comprasSinDealNoPagadas = Compras::whereNull('deal_id')
        ->where('pagado', 0)
        ->where('id_user', $user->id)
        ->get();
    $timing?->checkpoint('pending_other_purchases', 'Compras pendientes sin negocio');

    $documentRequests = DocumentRequest::where('user_id', $user->id)
        ->latest()
        ->get();
    $timing?->checkpoint('document_requests', 'Solicitudes de documentos');

    $archivos = File::where("IDCliente", $user->passport)->get();
    $timing?->checkpoint('files', 'Archivos del expediente');

    $facturas = Factura::with('compras')
        ->where('id_cliente', $user->id)
        ->get();
    $timing?->checkpoint('invoices', 'Facturas y compras asociadas');

    $clientTasks = Task::query()
        ->with(['assignee:id,name', 'creator:id,name'])
        ->where('contact_id', $user->id)
        ->orderByDesc('due_date')
        ->orderByDesc('id')
        ->get();
    $timing?->checkpoint('tasks', 'Tareas del representado');

    $clientChatMessages = ClientChatMessage::query()
        ->with(['author:id,name', 'attachments'])
        ->where('client_id', $user->id)
        ->orderBy('id')
        ->limit(100)
        ->get();
    $timing?->checkpoint('chat', 'Chat interno y adjuntos');

    $userChangeAudits = $user->changeAudits()
        ->with('changedBy:id,name,email')
        ->latest()
        ->limit(100)
        ->get();
    $timing?->checkpoint('history', 'Historial de cambios');

    // Apply the same per-client communication authorization before loading any inbox data.
    $cosCommunicationsAllowed = app(\App\Services\CommunicationAccess::class)->client(auth()->user(), $user)
        && auth()->user()->can('crud.users.index');
    $cosCommunicationThreads = $cosCommunicationsAllowed && \Illuminate\Support\Facades\Schema::hasTable('communication_threads')
        ? \App\Models\CommunicationThread::where('client_id', $user->id)
            ->with('latestMessage')
            ->withCount(['messages as pending_count' => fn ($query) => $query->where('direction', 'in')->whereNull('handled_at')->where('status', '!=', 'deleted')])
            ->orderByDesc('last_message_at')->get()
        : collect();
    $cosCommunicationThread = request()->filled('comms_thread')
        ? $cosCommunicationThreads->firstWhere('id', (int) request('comms_thread'))
        : $cosCommunicationThreads->first();
    $cosCommunicationMessages = $cosCommunicationThread
        ? $cosCommunicationThread->messages()->with('senderAccount:id,email,display_name')->orderBy('id')->get()
        : collect();
    $cosCommunicationAccount = $cosCommunicationsAllowed && \Illuminate\Support\Facades\Schema::hasTable('communication_mail_accounts')
        ? \App\Models\CommunicationMailAccount::where('user_id', auth()->id())->first()
        : null;
    $timing?->checkpoint('communications', 'Historial de comunicaciones del representado');

    $cosCaptureEvents = $cosCommunicationsAllowed && Schema::hasTable('crm_capture_events')
        ? \App\Models\CrmCaptureEvent::where('client_id',$user->id)->where('kind','crm.form_submitted')
            ->with('asset:id,name,title')->latest('id')->limit(10)->get()
        : collect();

    $teamleaderMigration = $this->getTeamleaderMigrationData($user);
    $timing?->checkpoint('teamleader', 'Datos locales de Teamleader');
    $processGrouping = app(\App\Services\CosProcessGroupingService::class)->forClient(
        $user, $negocios, collect($teamleaderMigration['projects'] ?? []),
    );
    $negocios = $processGrouping['deals'];
    $teamleaderMigration['projects'] = $processGrouping['projects'];
    $timing?->checkpoint('grouping', 'Cruce y agrupación de procesos');
    $teamleaderProjectPayments = app(TeamleaderProjectPaymentAnalyzer::class)
        ->analyzeProjects($teamleaderMigration['projects'] ?? collect());
    $timing?->checkpoint('payment_analysis', 'Análisis de pagos por fase');
    $phasePaymentService = app(TeamleaderPhasePaymentService::class);
    $phasePaymentService->sync($user, $teamleaderProjectPayments, $negocios);
    $timing?->checkpoint('payment_sync', 'Conciliación y registro de pagos por fase');

    // In the applicant status window, HubSpot is the display source once a
    // Teamleader project has been linked to a HubSpot deal. Keep unlinked
    // Teamleader projects visible as Teamleader-only records.
    $linkedTeamleaderProjectIds = $negocios
        ->pluck('teamleader_id')
        ->filter(fn ($id) => filled($id))
        ->map(fn ($id) => trim((string) $id))
        ->unique()
        ->values();
    $hubspotPaymentAnalyzer = app(TeamleaderProjectPaymentAnalyzer::class);
    $hubspotPaymentFields = [
        1 => ['label' => 'Fase 1', 'preestab' => 'fase_1_preestab', 'paid' => 'fase_1_pagado', 'teamleader_paid' => 'fase_1_pagado__teamleader_', 'paid_amount' => 'monto_fase_1_pagado'],
        2 => ['label' => 'Fase 2', 'preestab' => 'fase_2_preestab', 'paid' => 'fase_2_pagado', 'teamleader_paid' => 'fase_2_pagado__teamleader_', 'paid_amount' => 'monto_fase_2_pagado'],
        3 => ['label' => 'Fase 3', 'preestab' => 'fase_3_preestab', 'paid' => 'fase_3_pagado', 'teamleader_paid' => 'fase_3_pagado__teamleader_', 'paid_amount' => 'monto_fase_3_pagado'],
        98 => ['label' => 'Carta de Naturaleza', 'preestab' => 'carta_nat_preestab', 'paid' => 'carta_nat_pagado'],
        99 => ['label' => 'CIL / FCJE', 'preestab' => 'cil___fcje_preestab', 'paid' => 'cil___fcje_pagado'],
    ];
    $teamleaderPaymentProjects = collect($teamleaderProjectPayments['projects'] ?? []);
    $teamleaderProjectHasPayments = function (array $project): bool {
        return collect($project['phases'] ?? [])->contains(function (array $phase): bool {
            return trim((string) ($phase['preestab_raw'] ?? '')) !== ''
                || trim((string) ($phase['paid_raw'] ?? '')) !== ''
                || (float) ($phase['effective_preestab_amount'] ?? 0) > 0
                || (float) ($phase['effective_paid_amount'] ?? 0) > 0;
        });
    };
    $teamleaderPaymentProjects = $teamleaderPaymentProjects
        ->filter($teamleaderProjectHasPayments)
        ->values();
    $teamleaderPaymentProjectsById = $teamleaderPaymentProjects->keyBy(
        fn (array $project) => trim((string) ($project['project_id'] ?? ''))
    );
    $hubspotPaymentRows = $negocios
        ->filter(fn (Negocio $deal) => filled($deal->hubspot_id))
        ->flatMap(function (Negocio $deal) use ($hubspotPaymentFields, $hubspotPaymentAnalyzer, $teamleaderPaymentProjectsById): array {
            $rows = [];
            $linkedTeamleaderProject = $teamleaderPaymentProjectsById->get(trim((string) ($deal->teamleader_id ?? '')));
            foreach ($hubspotPaymentFields as $phase => $fields) {
                if (! \App\Services\CosDealPaymentScope::allowsDealPhase($deal->getAttributes(), $phase)) {
                    continue;
                }
                $preestabRaw = trim((string) $deal->{$fields['preestab']});
                $hubspotPaidRaw = trim((string) $deal->{$fields['paid']});
                $teamleaderPaidField = $fields['teamleader_paid'] ?? null;
                $teamleaderPaidRaw = $teamleaderPaidField
                    ? trim((string) $deal->{$teamleaderPaidField})
                    : '';
                $paidAmountField = $fields['paid_amount'] ?? null;
                $adminPaidAmountRaw = $paidAmountField ? trim((string) $deal->{$paidAmountField}) : '';
                $teamleaderPhase = $linkedTeamleaderProject['phases'][$phase] ?? null;
                if ($teamleaderPhase && filled($teamleaderPhase['preestab_raw'] ?? null)) {
                    // The reconciled phase already includes historic receipts and recent portal abonos.
                    $rows[] = array_merge($teamleaderPhase, [
                        'source' => 'HubSpot',
                        'project_id' => (string) $deal->hubspot_id,
                        'teamleader_project_id' => (string) $linkedTeamleaderProject['project_id'],
                        'deal_id' => $deal->id,
                        'project_title' => $deal->dealname ?: $linkedTeamleaderProject['project_title'],
                    ]);
                    continue;
                }
                // Historic/unlinked deals can contain a confirmed Teamleader
                // mirror even when no project ID is associated. Use it as the
                // final fallback so the summary does not recreate a paid debt.
                $paidRaw = $hubspotPaymentAnalyzer->resolvePaidRaw(
                    $hubspotPaidRaw,
                    $teamleaderPaidRaw,
                    $adminPaidAmountRaw,
                    $teamleaderPhase['paid_raw'] ?? null,
                );

                if ($preestabRaw === '' && $paidRaw === '') {
                    continue;
                }

                $preestab = $hubspotPaymentAnalyzer->parseMoneyText($preestabRaw);
                $paid = $hubspotPaymentAnalyzer->parseMoneyText($paidRaw);
                $foreignPaymentConversion = app(TeamleaderHistoricalExchangeRateService::class)
                    ->convertForeignEntriesToEuro($paid['dated_entries'] ?? []);
                $exoneratedOrIncluded = $preestab['exonerated'] || $paid['exonerated'] || $preestab['included'] || $paid['included'];
                $preestablishedAmount = $exoneratedOrIncluded ? 0.0 : (float) $preestab['total'];
                $paidAmount = $exoneratedOrIncluded
                    ? 0.0
                    : round((float) $paid['total'] + (float) ($foreignPaymentConversion['converted_amount'] ?? 0), 2);
                $balance = round(max($preestablishedAmount - $paidAmount, 0), 2);
                $overpaid = round(max($paidAmount - $preestablishedAmount, 0), 2);
                $hasUnconvertedCurrency = ! empty($foreignPaymentConversion['unconverted_entries']) || $preestab['requires_currency_conversion'];

                $rows[] = [
                    'source' => 'HubSpot',
                    'project_id' => (string) $deal->hubspot_id,
                    'teamleader_project_id' => $linkedTeamleaderProject['project_id'] ?? null,
                    'deal_id' => $deal->id,
                    'project_title' => $deal->dealname ?: $deal->servicio_solicitado2 ?: $deal->servicio_solicitado ?: 'Trato HubSpot ' . $deal->hubspot_id,
                    'phase' => $phase,
                    'payment_label' => $fields['label'],
                    'preestab_raw' => $preestabRaw,
                    'paid_raw' => $paidRaw,
                    'effective_preestab_amount' => round($preestablishedAmount, 2),
                    'effective_paid_amount' => round($paidAmount, 2),
                    'converted_foreign_paid_amount' => $exoneratedOrIncluded ? 0.0 : (float) ($foreignPaymentConversion['converted_amount'] ?? 0),
                    'foreign_payment_conversions' => $foreignPaymentConversion['conversions'] ?? [],
                    'unconverted_foreign_entries' => $foreignPaymentConversion['unconverted_entries'] ?? [],
                    'payment_conversion_complete' => ! $hasUnconvertedCurrency,
                    'payment_total_complete' => ! $hasUnconvertedCurrency,
                    'balance_amount' => $balance,
                    'overpaid_amount' => $overpaid,
                    'status' => $exoneratedOrIncluded ? 'exonerated' : ($hasUnconvertedCurrency || $overpaid > 0.01 ? 'review' : ($balance <= 0.01 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'pending'))),
                ];
            }

            return $rows;
        })
        ->map([$phasePaymentService, 'paymentSummaryRow'])
        ->values();
    $teamleaderStatusMigration = $teamleaderMigration;
    $teamleaderStatusMigration['projects'] = collect($teamleaderMigration['projects'] ?? [])
        ->reject(fn ($project) => $linkedTeamleaderProjectIds->contains(trim((string) ($project->id ?? ''))))
        ->values();
    $teamleaderStatusMigration['deals'] = collect($teamleaderMigration['deals'] ?? [])
        ->reject(fn ($deal) => $linkedTeamleaderProjectIds->contains(trim((string) ($deal->id ?? ''))))
        ->values();
    $teamleaderStatusMigration['invoices'] = collect($teamleaderMigration['invoices'] ?? [])
        ->reject(fn ($invoice) => $linkedTeamleaderProjectIds->contains(trim((string) ($invoice->project_id ?? $invoice->deal_id ?? ''))))
        ->values();
    $teamleaderStatusMigration['documents'] = collect($teamleaderMigration['documents'] ?? [])
        ->reject(fn ($document) => $linkedTeamleaderProjectIds->contains(trim((string) ($document->entity_id ?? ''))))
        ->values();
    $teamleaderStatusMigration['summary'] = array_merge($teamleaderMigration['summary'] ?? [], [
        'projects' => $teamleaderStatusMigration['projects']->count(),
        'deals' => $teamleaderStatusMigration['deals']->count(),
        'invoices' => $teamleaderStatusMigration['invoices']->count(),
        'documents' => $teamleaderStatusMigration['documents']->count(),
        'open_deals' => $teamleaderStatusMigration['deals']->where('status', 'open')->count(),
        'active_projects' => $teamleaderStatusMigration['projects']->where('status', 'active')->count(),
        'outstanding_invoices' => $teamleaderStatusMigration['invoices']->whereIn('status', ['outstanding', 'late'])->count(),
        'total_invoiced' => $teamleaderStatusMigration['invoices']->sum(fn (TlInvoice $invoice) => (float) $invoice->total_price_incl_tax),
        'currency' => $teamleaderStatusMigration['invoices']->pluck('currency')->filter()->first()
            ?: $teamleaderStatusMigration['deals']->pluck('currency')->filter()->first()
            ?: $teamleaderStatusMigration['projects']->pluck('budget_currency')->filter()->first(),
    ]);
    $hasHubspotDeals = $negocios->contains(fn (Negocio $deal) => filled($deal->hubspot_id));
    $hasTeamleaderOnlyDeals = $teamleaderStatusMigration['projects']->isNotEmpty()
        || $teamleaderStatusMigration['deals']->isNotEmpty();
    if (! $hasHubspotDeals && $hasTeamleaderOnlyDeals) {
        // Do not render the generic HubSpot fallback status when this client
        // has Teamleader-only projects; the status pane will show those TL
        // records and their payments as the authoritative source.
        $cosuserFinal = [];
    }
    // A directly linked business is represented by its HubSpot row, enriched
    // with Teamleader phase values above. Only unlinked Teamleader projects get
    // a separate row in this summary.
    $visibleTeamleaderProjects = $teamleaderPaymentProjects
        ->reject(fn (array $project) => $linkedTeamleaderProjectIds->contains(trim((string) ($project['project_id'] ?? ''))))
        ->values();
    $teamleaderOnlyPaymentRows = $visibleTeamleaderProjects
        ->flatMap(function (array $project): array {
            return collect($project['phases'] ?? [])
                ->map(function (array $phase) use ($project): array {
                    $phase['source'] = 'Teamleader';
                    $phase['project_id'] = (string) ($project['project_id'] ?? '');
                    $phase['project_title'] = $project['project_title'] ?? $phase['project_id'];
                    return $phase;
                })
                ->all();
        })
        ->map([$phasePaymentService, 'paymentSummaryRow']);
    $statusPaymentRows = $hubspotPaymentRows->concat($teamleaderOnlyPaymentRows)->values();
    $visibleTeamleaderPhases = $statusPaymentRows;
    $teamleaderProjectPayments['totals'] = [
        'projects' => $hubspotPaymentRows->pluck('project_id')->filter()->unique()->count()
            + $visibleTeamleaderProjects->pluck('project_id')->filter()->unique()->count(),
        'preestab_amount' => round((float) $visibleTeamleaderPhases->sum('effective_preestab_amount'), 2),
        'paid_amount' => round((float) $visibleTeamleaderPhases->sum('effective_paid_amount'), 2),
        'balance_amount' => round((float) $visibleTeamleaderPhases->sum('collectible_balance_amount'), 2),
        'non_collectible_balance_amount' => round((float) $visibleTeamleaderPhases->sum('non_collectible_balance_amount'), 2),
        'overpaid_amount' => round((float) $visibleTeamleaderPhases->sum('overpaid_amount'), 2),
        'conversion_pending_count' => $visibleTeamleaderPhases->filter(fn ($phase) =>
            ($phase['payment_total_complete'] ?? $phase['payment_conversion_complete'] ?? true) === false
        )->count(),
    ];

    // The source of truth is Teamleader. Re-read purchases after creating or
    // closing each independent phase record so internal COS shows the same
    // debts the public COS will show.
    $timing?->checkpoint('payment_summary', 'Resumen de pagos HubSpot y Teamleader');
    $comprasConDealNoPagadas = Compras::query()
        ->whereNotNull('deal_id')
        ->where('pagado', 0)
        ->where('id_user', $user->id)
        ->where('monto', '>', 0)
        ->get();
    $comprasSinDealNoPagadas = Compras::query()
        ->whereNull('deal_id')
        ->where('pagado', 0)
        ->where('id_user', $user->id)
        ->where('monto', '>', 0)
        ->get();
    $activePhasePurchases = app(TeamleaderPhasePaymentService::class)
        ->currentPortalPurchases($comprasConDealNoPagadas->merge($comprasSinDealNoPagadas))
        ->filter(fn (Compras $purchase) => $purchase->source === TeamleaderPhasePaymentService::PURCHASE_SOURCE)
        ->values();

    $comprasPagadasSinFactura = Compras::query()
        ->where('id_user', $user->id)
        ->whereIn('source', [
            TeamleaderPhasePaymentService::PURCHASE_SOURCE,
            TeamleaderPhasePaymentService::HISTORY_SOURCE,
        ])
        ->where('pagado', 1)
        ->whereNull('hash_factura')
        ->orderByDesc('paid_at')
        ->orderByDesc('id')
        ->get()
        ->reject(fn (Compras $purchase) => data_get($purchase->metadata, 'portal_record_kind') === 'balance')
        ->filter(fn (Compras $purchase) => (float) $purchase->monto > 0.01)
        ->values();

    $paidRecords = $facturas->flatMap(fn (Factura $factura) => $factura->compras ?? [])
        ->concat($comprasPagadasSinFactura);
    $reconciled = app(\App\Services\CosPaymentReconciliationService::class)->reconcile(
        $negocios, $comprasConDealNoPagadas->merge($comprasSinDealNoPagadas), $paidRecords, $statusPaymentRows,
    );
    $comprasConDealNoPagadas = $reconciled['pending']->filter(fn ($purchase) => filled($purchase->deal_id))->values();
    $comprasSinDealNoPagadas = $reconciled['pending']->filter(fn ($purchase) => blank($purchase->deal_id))->values();
    $activePhasePurchases = $phasePaymentService->currentPortalPurchases($reconciled['pending'])
        ->where('source', TeamleaderPhasePaymentService::PURCHASE_SOURCE)->values();
    $paidIds = $reconciled['paid']->pluck('id')->flip();
    $comprasPagadasSinFactura = $comprasPagadasSinFactura->filter(fn ($purchase) => $paidIds->has($purchase->id))->values();
    $facturas = $facturas->filter(function (Factura $factura) use ($paidIds): bool {
        $original = collect($factura->compras ?? []);
        $visible = $original->filter(fn ($purchase) => $paidIds->has($purchase->id))->values();
        $factura->setRelation('compras', $visible);
        return $original->isEmpty() || $visible->isNotEmpty();
    })->values();
    $hubspotPaidPaymentRows = $reconciled['paid_rows'];
    $hubspotPendingPaymentRows = $reconciled['pending_rows'];
    $paymentSummaryByCurrency = $reconciled['summary'];
    $statusPaymentRows = $reconciled['rows'];
    $teamleaderProjectPayments['totals'] = [
        'projects' => count($processGrouping['groups']),
        'preestab_amount' => round($statusPaymentRows->sum('effective_preestab_amount'), 2),
        'paid_amount' => round($statusPaymentRows->sum('effective_paid_amount'), 2),
        'balance_amount' => round($statusPaymentRows->sum('collectible_balance_amount'), 2),
        'non_collectible_balance_amount' => round($statusPaymentRows->sum('non_collectible_balance_amount'), 2),
        'overpaid_amount' => round($statusPaymentRows->sum('overpaid_amount'), 2),
    ];
    app(\App\Services\CosOverpaymentReport::class)->remember($user, $statusPaymentRows);


    // ==========================================
    // PREPARAR DATOS PARA VISTA
    // ==========================================
    $timing?->checkpoint('reconciliation', 'Relectura y conciliación final de compras');
    $usuariosMonday = Cache::get('cos.monday_users', []);
    $basicCosEditor = ! request()->boolean('vista_cliente') && $this->canEditBasicFromCos($user)
        ? $this->basicUserEditorData($user)
        : null;
    $servicios = Servicio::all();
    $ownerOptions = $this->ownerOptionsForCos();
    $user->loadMissing('owner:id,name,email');

    // Procesar URLs de archivos (ya existente en tu código)
    // Los documentos ya importados se leen desde la base local.

    // ==========================================
    // REGISTRAR VISITA
    // ==========================================
    CosVisit::create([
        'user_id' => auth()->id(),
        'fecha_visita' => now(),
        'cliente_id' => $user->id
    ]);
    $timing?->checkpoint('catalogs_visit', 'Catálogos, responsables y registro de visita');

    // ==========================================
    // LOG DE RENDIMIENTO
    // ==========================================
    $executionTime = microtime(true) - $startTime;
    Log::info("Edit ejecutado", [
        'user_id' => $user->id,
        'execution_time' => round($executionTime, 2) . 's',
        'negocios_count' => count($negocios)
    ]);

    // ==========================================
    // RENDERIZAR VISTA
    // ==========================================
    $cosuser = array_values($cosuserFinal);

    // Extraer datos de Monday para vista
    $dataMonday = [];
    $mondayFormBuilder = [];
    $mondayUserDetails = [];
    $boardId = 0;
    $boardName = "";

    if (isset($mondayData['mondayUserDetails']) && !empty($mondayData['mondayUserDetails'])) {
        $mondayUserDetailsPre = $mondayData['mondayUserDetails'];
        $boardId = $mondayUserDetailsPre['board']['id'] ?? 0;
        $boardName = $mondayUserDetailsPre['board']['name'] ?? "";

        // Obtener form builder si hay board
        if ($boardId) {
            $mondayFormBuilder = MondayFormBuilder::where('board_id', $boardId)
                ->get()
                ->map(function ($item) {

                    // settings puede venir como string (data vieja) o array (casts / data nueva)
                    if (is_string($item->settings)) {
                        $item->settings = json_decode($item->settings, true) ?: [];
                    } elseif (is_null($item->settings)) {
                        $item->settings = [];
                    }

                    // tag_ids igual (por si lo usas en la vista)
                    if (is_string($item->tag_ids)) {
                        $item->tag_ids = json_decode($item->tag_ids, true) ?: [];
                    } elseif (is_null($item->tag_ids)) {
                        $item->tag_ids = [];
                    }

                    return $item;
                })
                ->toArray();
        }

        // Procesar columnas
        $dataMonday = [];
        if (isset($mondayUserDetailsPre['column_values'])) {
            foreach($mondayUserDetailsPre['column_values'] as $campo){
                $dataMonday[$campo["id"]] = $campo["text"];
            }
        }

        // Preparar detalles del usuario
        $mondayUserDetails = [
            "nombre" => $mondayUserDetailsPre["name"],
            "id" => $mondayUserDetailsPre["id"],
            "propiedades" => []
        ];

        foreach($mondayUserDetailsPre["column_values"] as $element){
            $mondayUserDetails["propiedades"][$element["id"]] = [
                $element["column"]["title"],
                $element["text"]
            ];
        }
    }

    $timing?->checkpoint('monday_form', 'Preparación del formulario de Monday');
    $clientTeamleaderHistory = [];
    if (! auth()->user()->roles->contains('id', 5) && request()->boolean('vista_cliente')) {
        $clientTeamleaderHistory = app(\App\Services\TeamleaderClientHistoryService::class)->for($user);
        $comprasConDealNoPagadas = $comprasConDealNoPagadas->filter(fn ($purchase) => $purchase->monto > 0);
        $comprasSinDealNoPagadas = $comprasSinDealNoPagadas->filter(fn ($purchase) => $purchase->monto > 0);
    }

    $timing?->checkpoint('client_history', 'Historial de la vista del solicitante');
    $formulario001 = null;
    if (! auth()->user()->roles->contains('id', 5) && ! request()->boolean('vista_cliente')) {
        $formulario001 = $this->hubspotService->formulario001ForUser($user);
    }
    $timing?->checkpoint('formulario001', 'Formulario 001 y respuestas de HubSpot');

    $teamleaderProfileCustomValues = [];
    if (Schema::hasTable('custom_field_values') && Schema::hasTable('custom_field_definitions')) {
        $teamleaderProfileCustomValues = CustomFieldValue::query()
            ->with('definition:id,key')
            ->forEntity('client', $user->id)
            ->whereHas('definition', fn ($query) => $query->whereIn('key', array_keys($this->teamleaderExtensibleProfileFields())))
            ->get()
            ->mapWithKeys(fn (CustomFieldValue $value) => [$value->definition->key => $value->decoded_value])
            ->all();
    }

    $timing?->checkpoint('custom_fields', 'Campos adicionales del perfil');
    $html = view('crud.users.edit', compact(
        'clientTeamleaderHistory',
        'documentRequests',
        'comprasConDealNoPagadas',
        'comprasSinDealNoPagadas',
        'activePhasePurchases',
        'comprasPagadasSinFactura',
        'imageUrls',
        'cosuser',
        'cos',
        'servicename',
        'negocios',
        'usuariosMonday',
        'dataMonday',
        'mondayData',
        'mondayFormBuilder',
        'mondayUserDetails',
        'boardId',
        'boardName',
        'archivos',
        'user',
        'basicCosEditor',
        'facturas',
        'clientTasks',
        'clientChatMessages',
        'userChangeAudits',
        'cosCommunicationsAllowed',
        'cosCommunicationThreads',
        'cosCommunicationThread',
        'cosCommunicationMessages',
        'cosCommunicationAccount',
        'cosCaptureEvents',
        'teamleaderMigration',
        'teamleaderStatusMigration',
        'teamleaderProjectPayments',
        'statusPaymentRows',
        'processGrouping',
        'paymentSummaryByCurrency',
        'hubspotPaidPaymentRows',
        'hubspotPendingPaymentRows',
        'teamleaderProfileCustomValues',
        'cosAutoRefreshPending',
        'servicios',
        'ownerOptions',
        'formulario001',
'columnasparatabla'
    ))->render();
    $timing?->checkpoint('blade', 'Renderizado de Blade y componentes');

    Log::info('COS página renderizada', [
        'user_id' => $user->id,
        'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
        'source' => 'local_with_optional_external_calls',
    ]);

    return $html;
}

// ==========================================
// MÉTODOS AUXILIARES
// ==========================================

private function ownerOptionsForCos(): Collection
{
    try {
        if (! Schema::hasTable('hubspot_owner_user') || ! Schema::hasTable('hubspot_owners')) {
            return collect();
        }
    } catch (\Throwable) {
        return collect();
    }

    return DB::table('hubspot_owner_user as hou')
        ->join('hubspot_owners as ho', 'ho.id', '=', 'hou.hubspot_owner_id')
        ->join('users as u', 'u.id', '=', 'hou.user_id')
        ->where('ho.active', true)
        ->whereNotNull('hou.hubspot_owner_id')
        ->whereRaw("TRIM(hou.hubspot_owner_id) <> ''")
        ->orderBy('u.name')
        ->select([
            'u.id as user_id',
            'u.name as user_name',
            'u.email as user_email',
            'hou.hubspot_owner_id',
            'ho.name as hubspot_owner_name',
        ])
        ->get();
}

private function activeHubspotOwnerForUser(int $userId): ?object
{
    return $this->ownerOptionsForCos()
        ->first(fn ($owner) => (int) $owner->user_id === $userId);
}

private function appOwnerUpdateAttributes(int $ownerUserId, string $hubspotOwnerId): array
{
    $attributes = [
        'owner_id' => $ownerUserId,
    ];

    if (Schema::hasColumn('users', 'hubspot_owner_id')) {
        $attributes['hubspot_owner_id'] = $hubspotOwnerId;
    }

    if (Schema::hasColumn('users', 'last_task_reassigned_at')) {
        $attributes['last_task_reassigned_at'] = now();
    }

    if (Schema::hasColumn('users', 'task_reassignment_locked_at')) {
        $attributes['task_reassignment_locked_at'] = now();
    }

    if (Schema::hasColumn('users', 'task_reassignment_locked_owner_id')) {
        $attributes['task_reassignment_locked_owner_id'] = $ownerUserId;
    }

    if (Schema::hasColumn('users', 'task_reassignment_locked_hubspot_owner_id')) {
        $attributes['task_reassignment_locked_hubspot_owner_id'] = $hubspotOwnerId;
    }

    return $attributes;
}

private function getTeamleaderMigrationData(User $user): array
{
    $timing = \App\Support\CosPageTiming::current();
    $matches = collect();

    $rememberMatch = function (?TlContact $contact, string $reason, int $priority) use (&$matches): void {
        if (! $contact) {
            return;
        }

        $key = (string) $contact->getKey();
        $existing = $matches->get($key, [
            'contact' => $contact,
            'reasons' => [],
            'priority' => 0,
        ]);

        $existing['reasons'][] = $reason;
        $existing['reasons'] = array_values(array_unique($existing['reasons']));
        $existing['priority'] = max($existing['priority'], $priority);

        $matches->put($key, $existing);
    };

    if (filled($user->tl_id)) {
        $rememberMatch(
            TlContact::query()->find((string) $user->tl_id),
            'ID Teamleader guardado en el usuario',
            100
        );
    }
    $timing?->checkpoint('tl_lookup_id', 'Teamleader: contacto por ID guardado');

    $passport = $this->normalizeTeamleaderMatchValue($user->passport);
    if ($passport !== '') {
        TlContact::query()
            ->matchingIdentity('passport', [$passport])
            ->get()
            ->each(fn (TlContact $contact) => $rememberMatch($contact, 'Pasaporte', 80));
    }
    $timing?->checkpoint('tl_lookup_passport', 'Teamleader: contactos por pasaporte');

    $emails = collect([
            $user->email,
            $user->email_2 ?? null,
            $user->email_alternativo ?? null,
        ])
        ->map(fn ($email) => $this->normalizeTeamleaderMatchValue($email))
        ->filter()
        ->unique()
        ->values();

    if ($emails->isNotEmpty()) {
        TlContact::query()
            ->matchingIdentity('email', $emails->all())
            ->get()
            ->each(fn (TlContact $contact) => $rememberMatch($contact, 'Correo', 70));
    }
    $timing?->checkpoint('tl_lookup_email', 'Teamleader: contactos por correo');

    $orderedMatches = $matches
        ->sortByDesc('priority')
        ->values();

    $selected = $orderedMatches->first();
    $contact = $selected['contact'] ?? null;
    $timing?->checkpoint('tl_contact_match', 'Teamleader: búsqueda local del contacto');

    if (! $contact) {
        return [
            'contact' => null,
            'match_labels' => [],
            'other_contacts' => collect(),
            'deals' => collect(),
            'projects' => collect(),
            'invoices' => collect(),
            'documents' => collect(),
            'summary' => [
                'contacts' => 0,
                'deals' => 0,
                'projects' => 0,
                'invoices' => 0,
                'documents' => 0,
                'open_deals' => 0,
                'active_projects' => 0,
                'outstanding_invoices' => 0,
                'total_invoiced' => 0,
                'currency' => null,
            ],
        ];
    }

    $deals = TlDeal::query()
        ->where('customer_type', 'contact')
        ->where('customer_id', $contact->id)
        ->orderByDesc('tl_updated_at')
        ->orderByDesc('tl_created_at')
        ->get();
    $timing?->checkpoint('tl_deals', 'Teamleader: negocios locales');

    $projects = TlProject::forCos()
        ->where('customer_type', 'contact')
        ->where('customer_id', $contact->id)
        ->orderByDesc('tl_updated_at')
        ->orderByDesc('tl_created_at')
        ->get();
    $timing?->checkpoint('tl_projects', 'Teamleader: proyectos locales');

    $dealIds = $deals->pluck('id')->filter()->values();
    $projectIds = $projects->pluck('id')->filter()->values();

    $invoices = TlInvoice::query()
        ->where(function ($query) use ($contact, $dealIds, $projectIds) {
            $query->where(function ($subQuery) use ($contact) {
                $subQuery
                    ->where('customer_type', 'contact')
                    ->where('customer_id', $contact->id);
            });

            if ($dealIds->isNotEmpty()) {
                $query->orWhereIn('deal_id', $dealIds->all());
            }

            if ($projectIds->isNotEmpty()) {
                $query->orWhereIn('project_id', $projectIds->all());
            }
        })
        ->orderByDesc('invoice_date')
        ->orderByDesc('tl_created_at')
        ->get()
        ->unique('id')
        ->values();
    $timing?->checkpoint('tl_invoices', 'Teamleader: facturas locales');

    $documents = TlDocument::query()
        ->where(function ($query) use ($contact, $dealIds, $projectIds) {
            $query->where(function ($subQuery) use ($contact) {
                $subQuery
                    ->where('entity_type', 'contact')
                    ->where('entity_id', $contact->id);
            });

            if ($dealIds->isNotEmpty()) {
                $query->orWhere(function ($subQuery) use ($dealIds) {
                    $subQuery
                        ->where('entity_type', 'deal')
                        ->whereIn('entity_id', $dealIds->all());
                });
            }

            if ($projectIds->isNotEmpty()) {
                $query->orWhere(function ($subQuery) use ($projectIds) {
                    $subQuery
                        ->where('entity_type', 'project')
                        ->whereIn('entity_id', $projectIds->all());
                });
            }
        })
        ->orderByDesc('tl_created_at')
        ->limit(100)
        ->get();
    $timing?->checkpoint('tl_documents', 'Teamleader: documentos locales');

    $currency = $invoices->pluck('currency')->filter()->first()
        ?: $deals->pluck('currency')->filter()->first()
        ?: $projects->pluck('budget_currency')->filter()->first();

    return [
        'contact' => $contact,
        'match_labels' => $selected['reasons'] ?? [],
        'other_contacts' => $orderedMatches
            ->skip(1)
            ->map(fn ($match) => $match['contact'])
            ->values(),
        'deals' => $deals,
        'projects' => $projects,
        'invoices' => $invoices,
        'documents' => $documents,
        'summary' => [
            'contacts' => $orderedMatches->count(),
            'deals' => $deals->count(),
            'projects' => $projects->count(),
            'invoices' => $invoices->count(),
            'documents' => $documents->count(),
            'open_deals' => $deals->where('status', 'open')->count(),
            'active_projects' => $projects->where('status', 'active')->count(),
            'outstanding_invoices' => $invoices->whereIn('status', ['outstanding', 'late'])->count(),
            'total_invoiced' => $invoices->sum(fn (TlInvoice $invoice) => (float) $invoice->total_price_incl_tax),
            'currency' => $currency,
        ],
    ];
}

private function normalizeTeamleaderMatchValue(?string $value): string
{
    return mb_strtolower(trim((string) $value));
}

private function getMondayDataCached(User $user): array
{
    $cacheKey = "monday_data_{$user->id}_{$user->monday_id}";

    return Cache::remember($cacheKey, 600, function () use ($user) {
        if (!$user->monday_id) {
            $this->searchUserInMonday($user->passport, $user);
        }

        if (!$user->monday_id) {
            return [
                'mondayUserDetails' => null,
                'mondaydataforAI' => []
            ];
        }

        $query = "
            items(ids: [{$user->monday_id}]) {
                id
                name
                board {
                    id
                    name
                }
                column_values {
                    id
                    column {
                        title
                        type
                    }
                    text
                    value
                }
            }
        ";

        $result = json_decode(json_encode(Monday::customQuery($query)), true);

        $mondayUserDetailsPre = $result['items'][0] ?? null;

        if ($mondayUserDetailsPre) {
            $this->storeMondayUserData($user, $mondayUserDetailsPre);
            $boardId = $mondayUserDetailsPre['board']['id'] ?? null;

            if ($boardId) {
                $this->storeMondayBoardColumns($boardId);
            }
        }

        $mondaydataforAI = [];
        if (isset($mondayUserDetailsPre['board']['name'])) {
            $mondaydataforAI['tablero'] = $mondayUserDetailsPre['board']['name'];
        }

        // Extraer etiquetas si existen
        if (isset($mondayUserDetailsPre['column_values'])) {
            foreach ($mondayUserDetailsPre['column_values'] as $column) {
                if ($column['id'] === 'men__desplegable') {
                    $mondaydataforAI['etiquetas'] = $column['text'];
                    break;
                }
            }
        }

        return [
            'mondayUserDetails' => $mondayUserDetailsPre,
            'mondaydataforAI' => $mondaydataforAI
        ];
    });
}

private function getRandomImages(): array
{
    $cacheKey = "random_images";

    return Cache::remember($cacheKey, 3600, function () {
        $path = public_path('img/IMAGENESCOS/');

        if (!is_dir($path)) {
            return [];
        }

        $files = scandir($path);

        $images = array_filter($files, function($file) {
            return preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $file);
        });

        $images = array_values($images);
        shuffle($images);

        return array_map(function($image) {
            return asset('img/IMAGENESCOS/' . $image);
        }, $images);
    });
}

private function checkCosReady($cosuserFinal, $cos): int
{
    foreach ($cosuserFinal as $item) {
        $servicio = trim(mb_strtolower($item['servicio']));
        $cosKeys = array_map(fn($k) => mb_strtolower($k), array_keys($cos));

        if (in_array($servicio, $cosKeys)) {
            return 1;
        }
    }

    return 0;
}

// Los métodos handleNoNegocios y removeDuplicatesAndSort se mantienen igual

private function handleNoNegocios($user, $servicename): array
{
    $cos = app(\App\Services\CosHelperService::class)->get();

    // Servicio solicitado (NO inventamos ninguno)
    $serviceName = $servicename["id_hubspot"] ?? null;

    // Si no viene servicio, también es inválido (decides si esto debe ser error duro)
    if (!$serviceName) {
        return [
            "servicio" => null,
            "serviceExists" => false,
            "error" => "El usuario no tiene servicio asignado (id_hubspot es null).",
            "currentStepName" => null,
            "currentStepDetails" => null,
            "certificadoDescargado" => 0,
            "currentStepGen" => -1,
            "currentStepJur" => -1,
            "totalStepsGen" => 0,
        ];
    }

    // Validar que exista EXACTAMENTE ese servicio en COS (sin fallback)
    if (!isset($cos[$serviceName])) {
        return [
            "servicio" => $serviceName,
            "serviceExists" => false,
            "error" => "Servicio no encontrado en COS: {$serviceName}",
            "currentStepName" => null,
            "currentStepDetails" => null,
            "certificadoDescargado" => 0,
            "currentStepGen" => -1,
            "currentStepJur" => -1,
            "totalStepsGen" => 0,
        ];
    }

    // Validar que tenga genealogico y al menos 1 paso
    $genealogico = $cos[$serviceName]["genealogico"] ?? [];
    if (!is_array($genealogico) || empty($genealogico) || !isset($genealogico[0])) {
        return [
            "servicio" => $serviceName,
            "serviceExists" => true,
            "error" => "El servicio existe pero no tiene flujo genealógico configurado.",
            "currentStepName" => null,
            "currentStepDetails" => null,
            "certificadoDescargado" => 0,
            "currentStepGen" => -1,
            "currentStepJur" => -1,
            "totalStepsGen" => is_array($genealogico) ? count($genealogico) : 0,
        ];
    }

    $first = $genealogico[0];

    return [
        "servicio" => $serviceName,
        "serviceExists" => true,
        "error" => null,
        "currentStepName" => $first["nombre_largo"] ?? null,
        "currentStepDetails" => [
            "promesa" => $first["promesa"] ?? "",
            "promesa_pasado" => $first["promesa_pasado"] ?? $first["promesa"] ?? "",
            "textos_adicionales" => $first["textos_adicionales"] ?? [],
            "ctas" => $first["ctas"] ?? [],
        ],
        "certificadoDescargado" => 0,
        "currentStepGen" => 0,
        "currentStepJur" => -1,
        "totalStepsGen" => count($genealogico),
    ];
}

private function removeDuplicatesAndSort(array $cosuser): array
{
    $cosuserFinal = [];

    foreach ($cosuser as $item) {
        $servicio = $item['servicio'];

        if (!isset($cosuserFinal[$servicio])) {
            $cosuserFinal[$servicio] = $item;
        } else {
            $existente = $cosuserFinal[$servicio];

            if (
                ($item['currentStepGen'] ?? 0) > ($existente['currentStepGen'] ?? 0) ||
                ($item['currentStepJur'] ?? 0) > ($existente['currentStepJur'] ?? 0)
            ) {
                $cosuserFinal[$servicio] = $item;
            }
        }
    }

    uasort($cosuserFinal, function ($a, $b) {
        $sumaA = ($a['currentStepGen'] ?? 0) + ($a['currentStepJur'] ?? 0);
        $sumaB = ($b['currentStepGen'] ?? 0) + ($b['currentStepJur'] ?? 0);
        return $sumaB <=> $sumaA;
    });

    return $cosuserFinal;
}

    /**
     * Verifica si existe un negocio relacionado y si tiene pagos
     *
     * @param Collection $negocios - Todos los negocios del cliente
     * @param string $servicioSolicitado - Nombre exacto del servicio
     * @param array $palabrasClave - Palabras para buscar en dealname
     * @return bool - true si el negocio existe Y tiene pagos, false en caso contrario
     */
    private function verificarNegocioActivo($negocios, $servicioSolicitado, $palabrasClave = []) {
        // Campos que indican que hay un pago
        $camposPago = [
            'fase_0_pagado', 'fase_0_pagado__teamleader_',
            'fase_1_pagado', 'fase_1_pagado__teamleader_', 'fase_1_preestab',
            'fase_2_pagado', 'fase_2_pagado__teamleader_', 'fase_2_preestab',
            'fase_3_pagado', 'fase_3_pagado__teamleader_', 'fase_3_preestab',
            'fcje_pagado', 'fcje_preestab',
            'fecha_fase_0_pagado', 'fecha_fase_1_pagado', 'fecha_fase_2_pagado', 'fecha_fase_3_pagado',
            'monto_fase_1_pagado', 'monto_fase_2_pagado', 'monto_fase_3_pagado'
        ];

        foreach ($negocios as $negocioItem) {
            // Buscar por servicio_solicitado exacto
            $coincideServicio = isset($negocioItem->servicio_solicitado) &&
                            $negocioItem->servicio_solicitado == $servicioSolicitado;

            // Buscar por palabras clave en dealname
            $coincideDealname = false;
            if (!empty($palabrasClave) && isset($negocioItem->dealname)) {
                $dealnameLower = mb_strtolower($negocioItem->dealname);
                $todasCoinciden = true;

                foreach ($palabrasClave as $palabra) {
                    if (strpos($dealnameLower, mb_strtolower($palabra)) == false) {
                        $todasCoinciden = false;
                        break;
                    }
                }

                $coincideDealname = $todasCoinciden;
            }

            // Si encontramos el negocio (por servicio O por dealname)
            if ($coincideServicio || $coincideDealname) {

                // Para este servicio, consideramos que siempre tiene pagos
                foreach ($camposPago as $campo) {
                    if (isset($negocioItem->{$campo}) && !empty($negocioItem->{$campo})) {
                        return true; // ✅ Negocio encontrado Y con pagos
                    }
                }

                // Negocio encontrado pero SIN pagos (está en "interesado")
                return false;

            }
        }

        // No se encontró ningún negocio relacionado
        return false;
    }

    private function obtenerValorPorTitulo($items, $tituloBuscado) {
        // Asegurarse de que hay items y column_values
        if (!isset($items['items'][0]['column_values'])) {
            return null;
        }

        foreach ($items['items'][0]['column_values'] as $columna) {
            if (isset($columna['column']['title']) &&
                strcasecmp(trim($columna['column']['title']), trim($tituloBuscado)) === 0) {
                return $columna['text'] ?? null;
            }
        }

        return null;
    }

    private function syncDealFieldsBetweenPlatforms($hubspotDeals, $teamleaderDeals, $camposRelacionados, $user)
    {
        $updatesToHubspotAll = [];
        $updatesToTeamleaderAll = [];
        $updatesToDBAll = [];

        // Indexar por dealname
        $hubspotByName = collect($hubspotDeals)->keyBy(fn($d) => $d['properties']['dealname'] ?? '');
        $teamleaderByName = collect($teamleaderDeals)->keyBy(fn($d) => $d['title'] ?? '');

        // 1. Crear faltantes en HubSpot
        foreach ($teamleaderByName as $dealName => $tlDeal) {
            if (!$hubspotByName->has($dealName)) {
                try {
                    $newHsDeal = $this->hubspotService->createDealInHubspotFromTL($tlDeal, $user->hs_id ?? null, $camposRelacionados);
                    $hubspotByName->put($dealName, $newHsDeal); // actualiza colección
                    Log::info("Trato creado en HubSpot desde TL: " . $dealName);
                } catch (\Exception $e) {
                    Log::error("Error creando trato en HubSpot desde TL: " . $e->getMessage());
                }
            }
        }

        // 2. Crear faltantes en Teamleader
        foreach ($hubspotByName as $dealName => $hsDeal) {
            if (!$teamleaderByName->has($dealName)) {
                try {
                    $newTLDeal = $this->teamleaderService->createProjectFromHubspotDeal($hsDeal, $user->tl_id, $camposRelacionados);
                    $teamleaderByName->put($dealName, array_merge($newTLDeal, ['title' => $dealName]));
                    Log::info("Trato creado en Teamleader desde HubSpot: " . $dealName);
                } catch (\Exception $e) {
                    Log::error("Error creando trato en TL desde HubSpot: " . $e->getMessage());
                }
            }
        }

        // 3. Sincronizar valores
        foreach ($hubspotByName as $dealName => $hsDeal) {
            $hsDeal['properties']['dealname'] = $dealName;
            $hubspotId = $hsDeal['id'] ?? null;
            $hubspotProps = $hsDeal['properties'] ?? [];

            $tlDeal = $teamleaderByName->get($dealName);
            $teamleaderId = $tlDeal['id'] ?? null;
            $existingFields = $tlDeal['custom_fields'] ?? [];

            $hubspotLastMod = new \DateTime($hubspotProps['lastmodifieddate'] ?? '1970-01-01');
            $teamleaderLastMod = new \DateTime($tlDeal['updated_at'] ?? '1970-01-01');

            $tlCustomFields = [];
            $hsUpdates = [];
            $dbUpdates = [];

            foreach ($camposRelacionados as $hsField => $tlFieldId) {
                $hsValue = $hubspotProps[$hsField] ?? null;
                $tlField = collect($existingFields)->firstWhere('definition.id', $tlFieldId);
                $tlValue = $tlField['value'] ?? null;

                // 🚨 Excepción: HubSpot manda en servicio_solicitado
                if ($hsField === 'servicio_solicitado2') {
                    if (!is_null($hsValue)) {
                        // Guardamos SIEMPRE en DB desde HubSpot
                        $dbUpdates['servicio_solicitado2'] = $hsValue;
                        $dbUpdates['servicio_solicitado']  = $hsValue; // ✅ Mantén sincronizado también servicio_solicitado

                        // Opcional: actualiza también en HubSpot el campo "servicio_solicitado"
                        $hsUpdates['servicio_solicitado'] = $hsValue;

                        // Y en Teamleader
                        $tlCustomFields[] = [
                            'id' => $tlFieldId,
                            'value' => $hsValue
                        ];
                    }
                    continue;
                }

                // --- Lógica normal para los demás campos ---
                $finalValue = null;
                if ($hsValue && (!$tlValue || $hubspotLastMod > $teamleaderLastMod)) {
                    $finalValue = $hsValue;
                } else if ($tlValue) {
                    $finalValue = $tlValue;
                }

                if (!is_null($finalValue)) {
                    $tlCustomFields[] = [
                        'id' => $tlFieldId,
                        'value' => $finalValue
                    ];

                    if ($tlValue && (!$hsValue || $teamleaderLastMod > $hubspotLastMod)) {
                        $hsUpdates[$hsField] = $tlValue;
                    }

                    $dbUpdates[$hsField] = $finalValue;
                }
            }

            $dbUpdates['dealname'] = $dealName;


            if ($teamleaderId && !empty($tlCustomFields)) {
                $updatesToTeamleaderAll[$teamleaderId] = [
                    'custom_fields' => $tlCustomFields
                ];
            }

            if (!empty($hsUpdates) && $hubspotId) {
                $updatesToHubspotAll[$hubspotId] = $hsUpdates;
            }

            if (!empty($dbUpdates)) {
                $updatesToDBAll[] = [
                    'hubspot_id' => $hubspotId,
                    'teamleader_id' => $teamleaderId,
                    'user_id' => $user->id,
                    'fields' => $dbUpdates
                ];
            }
        }

        // Actualizar HubSpot
        foreach ($updatesToHubspotAll as $dealId => $fields) {
            $this->hubspotService->updateDeals($dealId, $fields);
        }

        // Actualizar Teamleader
        foreach ($updatesToTeamleaderAll as $tlDealId => $payload) {
            app(\App\Services\TeamleaderProjectFullUpdater::class)->updateCustomFields($tlDealId, $payload["custom_fields"] ?? []);
        }

        // Actualizar DB

        foreach ($updatesToDBAll as $entry) {
            $negocio = Negocio::firstOrNew([
                'hubspot_id' => $entry['hubspot_id']
            ]);
            $negocio->user_id = $entry['user_id'];
            $negocio->teamleader_id = $entry['teamleader_id'];

            foreach ($entry['fields'] as $field => $value) {
                if (Schema::hasColumn((new Negocio)->getTable(), $field) && $field != 'documentos') {
                    if (is_array($value)) {
                        // Puedes usar json_encode o implode dependiendo del caso
                        $negocio->{$field} = json_encode($value); // o implode(', ', $value)
                    } else {
                        $negocio->{$field} = $value;
                    }
                }
            }

            $negocio->save();
        }
    }

    protected function processParent(array &$currentGen, array $parent, string $field, string $sex, array $peopleMap): void
    {
        $j = count($currentGen);

        if (empty($parent[$field])) {
            $currentGen[$j]['showbtn'] = ($parent['showbtn'] == 0) ? 0 : 1;
            $currentGen[$j]['showbtnsex'] = $sex;
        } else {
            if (isset($peopleMap[$parent[$field]])) {
                $currentGen[$j] = $peopleMap[$parent[$field]];
                $currentGen[$j]['showbtn'] = 2;
            }
        }
    }

    /**
     * Genera el texto de relación genealógica
     */
    protected function generateRelationshipText(int $i, int $key): string
    {
        $text = "";
        $multiplicador = 4;

        for ($j = 1; $j <= $key; $j++) {
            $text .= (($i % $multiplicador) < ($multiplicador / 2) ? "P " : "M ");
            $multiplicador *= 2;
        }

        $text .= ($i < 2 * ($key + 1) ? "P" : "M");
        return $text;
    }

    private function analizarEtiquetasYDevolverJSON($mondaydataforAI)
    {
        $apiKey = config('services.openrouter.key');

        // Construye el prompt dinámicamente con los valores actuales del arreglo
        $inputJSON = json_encode([
            'tablero' => $mondaydataforAI['tablero'] ?? '',
            'etiquetas' => $mondaydataforAI['etiquetas'] ?? '',
            //'información_genealogia' => $mondaydataforAI['información_genealogia'] ?? '',
            //'información_ventas' => $mondaydataforAI['información_ventas'] ?? '',
        ], JSON_UNESCAPED_UNICODE);

        $mensaje = [
            [
                "role" => "system",
                "content" => "Eres una IA especializada en genealogía legal. Evalúa el siguiente objeto y responde SOLO con un JSON con claves booleanas. No agregues explicación. El JSON será procesado automáticamente por backend."
            ],
            [
                "role" => "user",
                "content" => "
                        INPUT:

                        Nombre del tablero: {$mondaydataforAI['tablero']}
                        Etiquetas: " . ($mondaydataforAI['etiquetas'] ?? 'NO TIENE ETIQUETAS TODAVIA'). "

                        REGLAS:

                        1. **otrosProcesos**: 'true' si las etiquetas incluyen 'no apto', 'apto para otros procesos' o similares.
                        2. **pericial**: 'true' si alguna etiqueta contiene 'Informe Pericial' o 'Defensa Jurídica'.
                        3. **genealogiaAprobada**: 'true' si alguna etiqueta contiene 'aprobado' o 'aceptado' algo que indique aprobación explícita de genealogía.
                        4. **genealogia**: 'true' si 'genealogiaAprobada' es true.
                        5. **investigacionProfunda**: 'true' si hay una etiqueta con 'Investigación más profunda'.
                        6. **investigacionInSitu**: 'true' si hay una etiqueta con 'Investigación in situ'.
                        7. **analisisYCorreccion**: Devuelve 'true' si hay evidencia de que se realizó análisis o corrección del árbol genealógico. Para esto, revisa si existen campos como 'Solicitud cliente', 'respuesta de la Solicitud', o si se indica que el 'Arbol fue Cargado' en el campo de Arbol Cargado.
                        NOTA: Solicitud cliente y respuesta de la solicitud son campos que se encuentran en el tablero 'Analisis preliminar'. Si el nombre del tablero no es ese, entonces, analisisYCorreccion será false.
                        8. **investigacionIntuituPersonae**: Devuelve 'true' si el tablero actual es Análisis. De resto, es 'false'.
                        9. **inicioInvestigacion**: Devuelve 'true' si el tablero actual es 'Análisis' (ojo, no 'Analisis preliminar'). De resto, es 'false'.
                        Ejemplo de respuesta esperada:
                        {
                            'otrosProcesos': false,
                            'pericial': true,
                            'genealogiaAprobada': false,
                            'genealogia': true,
                            'investigacionProfunda': false,
                            'investigacionInSitu': true,
                            'analisisYCorreccion': true,
                            'investigacionIntuituPersonae': false
                        }
                    "
            ]
        ];

        // Llamada a OpenRouter
        $processSettings = app(\App\Services\AiProcessSettingsService::class)->get('cos_classifier');
        $response = Http::timeout((int) $processSettings['timeout_seconds'])->withHeaders([
            'Authorization' => "Bearer $apiKey",
            'Content-Type' => 'application/json',
        ])->post((string) config('services.openrouter.url'), [
            ...config('services.openrouter.request_options', []),
            'models' => array_values(array_unique(array_merge(
                [$processSettings['model']],
                $processSettings['fallback_models'] ?? []
            ))),
            'messages' => $mensaje,
            'max_tokens' => (int) $processSettings['max_tokens'],
        ]);

        if ($response->successful()) {
            $json = $response->json()['choices'][0]['message']['content'];

            // Intentar decodificar el JSON
            $resultado = json_decode($json, true);

            if (is_array($resultado)) {
                return $resultado;
            } else {
                Log::warning("Respuesta IA no válida: $json");
                return [];
            }
        }

        // Fallback si la IA falla
        return [];
    }

    public function savePersonalData(Request $request){
        abort_unless($this->canEditCosUserData(), 403, 'Solo el personal interno puede editar datos del COS.');

        $request->validate(['id' => ['required', 'integer', 'exists:users,id']]);
        $user = User::findOrFail($request->id);
        $this->protectSuperadminAccount($user);

        $request->validate([
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user)],
            'phone' => 'required|string|max:15',
            'nombres' => 'required|string|max:255',
            'apellidos' => 'required|string|max:255',
            'date_of_birth' => 'nullable',
            'passport' => ['required', 'string', 'max:20', Rule::unique('users', 'passport')->ignore($user)],
            'genealogy_tree_id' => $this->genealogyTreeIdRules(),
        ], [
            'email.required' => 'El campo correo es obligatorio.',
            'email.email' => 'El correo debe ser válido.',
            'email.unique' => 'Este correo ya está registrado.',
            'phone.required' => 'El campo teléfono es obligatorio.',
            'nombres.required' => 'El campo nombres es obligatorio.',
            'apellidos.required' => 'El campo apellidos es obligatorio.',
            'passport.required' => 'El campo pasaporte es obligatorio.',
            'passport.unique' => 'Este pasaporte ya está registrado.',
        ]);

        $hubspotFields = [
            'fecha_nac' => 'date_of_birth',
            'nombres' => 'firstname',
            'updated_at' => 'lastmodifieddate',
            'apellidos' => 'lastname' ,
            'referido_por' => 'n000__referido_por__clonado_',
            'passport' => 'numero_de_pasaporte',
            'servicio' => 'servicio_solicitado',
        ];

        if ($request->has('genealogy_tree_id') && ! $this->canManageGenealogyTreeLink()) {
            abort(403);
        }

        if (blank($user->hs_id)) {
            throw ValidationException::withMessages([
                'hubspot' => 'Este representado no tiene un contacto vinculado en HubSpot. Revisa la vinculación antes de guardar.',
            ]);
        }

        // Obtener los datos actuales de la base de datos
        $currentData = $user->toArray();

        // Filtrar el request eliminando valores NULL que ya son NULL en la base de datos
        $filteredRequest = collect($request->all())
            ->filter(function ($value, $key) use ($currentData) {
                return !is_null($value) || !array_key_exists($key, $currentData) || !is_null($currentData[$key]);
            })
            ->except(['_token', 'id', 'is_superadmin']);

        if ($filteredRequest->has('vinculo_antepasados')) {
            $filteredRequest['vinculo_antepasados'] = implode(';', $filteredRequest->get('vinculo_antepasados'));
        }

        $hasGenealogyTreeId = $filteredRequest->has('genealogy_tree_id');
        $genealogyTreeId = $filteredRequest->pull('genealogy_tree_id');
        $teamleaderExtensibleFields = $filteredRequest
            ->only(array_keys($this->teamleaderExtensibleProfileFields()))
            ->all();
        $filteredRequest = $filteredRequest->except(array_keys($this->teamleaderExtensibleProfileFields()));

        if ($filteredRequest->has('conyuge_interesado_en_proceso')) {
            $filteredRequest['conyuge_interesado_en_proceso'] = $request->boolean('conyuge_interesado_en_proceso') ? 1 : 0;
        }

        $hubspotData = [];

        foreach ($filteredRequest as $key=>$data){
            if ($key != "pay" && $key != "contrato" && $key != 'genealogy_tree_id'){
                if (isset($hubspotFields[$key])){
                    $hubspotData[$hubspotFields[$key]] = $data;
                } else {
                    $hubspotData[$key] = $key === 'conyuge_interesado_en_proceso'
                        ? ($data ? 'true' : 'false')
                        : $data;
                }
            }
        }

        try {
            // A rejected HubSpot update must not leave a partially saved COS.
            DB::transaction(function () use ($user, $filteredRequest, $teamleaderExtensibleFields, $hasGenealogyTreeId, $genealogyTreeId, $hubspotData): void {
                $user->update($filteredRequest->toArray());
                $this->persistLocalExtensibleProfileFields($user, $teamleaderExtensibleFields);
                if ($hasGenealogyTreeId) {
                    $this->syncGenealogyTreeId($user, $genealogyTreeId);
                }

                $this->hubspotService->updateContact($user->hs_id, $hubspotData);
            });
        } catch (HubspotContactUpdateException $exception) {
            if ($exception->isEmailConflict()) {
                throw ValidationException::withMessages([
                    'email' => 'Este correo ya pertenece a otro contacto en HubSpot. Revisa el correo y la vinculación del representado antes de guardar. No se guardaron cambios.',
                ]);
            }

            return response()->json([
                'message' => 'HubSpot no pudo actualizar el contacto. No se guardaron cambios. Inténtalo de nuevo; si persiste, solicita revisar la integración.',
            ], 502);
        }

        // Retornar respuesta exitosa
        return response()->json(['message' => 'Datos actualizados correctamente.']);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, User $user)
    {
        $this->authorizeInternalUserManagement($user);
        $this->protectSuperadminAccount($user);
        if ($user->getAttribute('is_superadmin')) {
            $clientRole = Role::where('name', 'Cliente')->first();
            abort_if($clientRole && $request->boolean('role'.$clientRole->id), 422, 'Retira primero la marca de superadmin antes de asignar el rol Representado.');
        }
        //dd($request->passport);
        // Validación
        if (is_null($request->passport)){
            $request->validate([
                'name' => 'required|max:254',
                'genealogy_tree_id' => $this->genealogyTreeIdRules(),
                'email' => 'email|required|unique:users,email,'.$user->id
            ]);
        }else{
            $request->validate([
                'name' => 'required|max:254',
                'passport' => 'unique:users,passport,'.$user->id,
                'genealogy_tree_id' => $this->genealogyTreeIdRules(),
                'email' => 'email|required|unique:users,email,'.$user->id
            ]);
        }

        $clientRole = Role::where('name', 'Cliente')->first();
        $willBeClient = $clientRole && $request->boolean('role'.$clientRole->id);
        abort_if($user->isCliente() !== $willBeClient && ! auth()->user()?->isSuperadmin(), 403,
            'Solo un superadmin puede cambiar una cuenta entre contacto y usuario interno.');

        // Actualizando usuario
        $user->name = $request->name;
        $user->email = $request->email;
        $user->passport = $request->passport;
        $user->pay = $request->pay;
        $user->servicio = $request->servicio;
        $user->contrato = $request->contrato;
        if($request->two_factor){
            $user->two_factor_secret = null;
            $user->two_factor_recovery_codes = null;
        }
        if($request->password){
            $user->password = bcrypt($request->password);
            $user->password_md5 = md5($request->password);
        }

        $user->save();
        if ($request->has('genealogy_tree_id')) {
            $this->syncGenealogyTreeId($user, $request->input('genealogy_tree_id'));
        }

        // Actualizando los roles del usuario
        $roles = Role::all();
        foreach($roles as $role){
            if($request->input("role" . $role->id)){
                $user->assignRole($role->name);
            }else {
                $user->removeRole($role->name);
            }
        }

        // Actualizando los permisos del usuario
        $permissions = Permission::all();
        foreach($permissions as $permission){
            if($request->input("permiso" . $permission->id)){
                $user->givePermissionTo($permission->name);
            }else {
                $user->revokePermissionTo($permission->name);
            }
        }

        // Mensaje
        Alert::success('¡Éxito!', 'Se ha actualizado el usuario: ' . $request->name);

        // Redireccionar a la vista index
        return redirect()->route('crud.users.index');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(User $user)
    {
        $this->authorizeInternalUserManagement($user);
        abort_if((bool) $user->getAttribute('is_superadmin'), 403, 'Retira primero la marca de superadmin.');
        abort_unless(
            $user->isInternalUser()
                ? auth()->user()?->isSuperadmin()
                : (auth()->user()?->hasRole('Administrador') && ! auth()->user()->hasRole('Cliente')),
            403
        );
        $nombre = $user->name;

        $user->delete();

        Alert::info('¡Advertencia!', 'Se ha eliminado el usuario: ' . $nombre);

        return redirect()->route('crud.users.index');
    }

    public function fixpassport()
    {
        return view('crud.users.fix');
    }

    public function fixpassportprocess(Request $request, GenealogyTreeIdMigrationService $treeIdMigration)
    {
        $request->validate([
            'old_id' => ['required', 'string', 'max:175'],
            'new_id' => ['required', 'string', 'max:175'],
            'action' => ['required', 'in:preview,migrate'],
        ]);

        $oldId = trim((string) $request->input('old_id'));
        $newId = trim((string) $request->input('new_id'));

        try {
            if ($request->input('action') === 'preview') {
                return back()
                    ->withInput()
                    ->with('tree_id_migration_preview', $treeIdMigration->preview($oldId, $newId));
            }

            $request->validate([
                'confirmation' => [
                    'required',
                    function (string $attribute, mixed $value, \Closure $fail) use ($newId): void {
                        if (trim((string) $value) !== $newId) {
                            $fail('Escribe exactamente el IDCliente nuevo para confirmar la migración.');
                        }
                    },
                ],
            ]);

            $result = $treeIdMigration->migrate($oldId, $newId);

            return redirect()
                ->route('fixpassport')
                ->with('tree_id_migration_result', $result)
                ->with('success', 'El árbol se migró correctamente.');
        } catch (\DomainException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }
    }

    public function getemail(Request $request)
    {
        $data = $request->id;
        $email = json_decode(json_encode(User::where('passport', 'LIKE', '%'.$data.'%')->get()),true);
        if (sizeof($email)>0){
            print_r($email[0]['email']);
        }
    }

    private function searchUserInMonday($passport, User $user)
    {
        return app(\App\Services\CosMondayLookup::class)->find($passport, $user);
    }

    private function storeMondayBoardColumns($boardId)
    {
        try {
            // Step 1: Fetch only basic column info (lightweight query)
            $metadataQuery = 'query { boards(ids: [' . $boardId . ']) { columns { id title type } } }';
            $metadataResult = Monday::customQuery($metadataQuery);

            if (empty($metadataResult['data']['boards'][0]['columns'])) {
                return; // No columns found
            }

            $columns = $metadataResult['data']['boards'][0]['columns'];
            $filteredColumns = [];
            $excludedTypes = [
                'name', 'subtasks', 'auto_number', 'progress',
                'creation_log', 'link', 'integration', 'item_id',
                'formula', 'board_relation', 'mirror', 'email'
            ];

            // Filter columns to only include relevant ones
            foreach ($columns as $column) {
                if (!in_array($column['type'], $excludedTypes)) {
                    $filteredColumns[] = $column['id'];
                }
            }

            if (empty($filteredColumns)) {
                return; // No relevant columns found
            }

            // Step 2: Fetch full details only for relevant columns
            $columnsQuery = 'query {
                boards(ids: [' . $boardId . ']) {
                    columns(ids: [' . implode(',', array_map('json_encode', $filteredColumns)) . ']) {
                        id
                        title
                        type
                        settings_str
                    }
                }
            }';

            $fullResult = Monday::customQuery($columnsQuery);
            $relevantColumns = $fullResult['data']['boards'][0]['columns'] ?? [];

            $batchData = [];
            foreach ($relevantColumns as $column) {
                $settings = !empty($column['settings_str']) ? json_decode($column['settings_str'], true) : [];

                $tagIds = [];
                if (in_array($column['type'], ['tags', 'multi-select']) && !empty($settings['tags'])) {
                    $tagIds = array_column($settings['tags'], 'id');
                }

                $batchData[] = [
                    'board_id' => $boardId,
                    'column_id' => $column['id'],
                    'title' => $column['title'],
                    'type' => $column['type'],
                    'settings' => $column['settings_str'] ?? null,
                    'tag_ids'    => json_encode($tagIds),
                    'created_at' => now(),
                    'updated_at' => now()
                ];
            }

            // Batch upsert
            if (!empty($batchData)) {
                MondayFormBuilder::upsert(
                    $batchData,
                    ['board_id', 'column_id'],
                    ['title', 'type', 'settings', 'tag_ids', 'updated_at']
                );
            }

        } catch (\Exception $e) {
            Log::error("Failed to store Monday board columns: " . $e->getMessage());
            // Optionally rethrow if needed
            // throw $e;
        }
    }

    private function storeMondayUserData($user, $mondayUserDetailsPre)
    {
        MondayData::updateOrCreate(
            ['user_id' => $user->id],
            ['data' => json_encode($mondayUserDetailsPre)]
        );
    }

    public function getUsersForSelect()
    {
        // Consulta GraphQL para obtener los usuarios
        $query = '
        users {
            id
            name
            email
            enabled
        }';

        // Ejecuta la consulta (suponiendo que tienes un método para esto)
        $users = Monday::customQuery($query);

        // Filtra los usuarios habilitados
        $enabledUsers = collect($users['users'])
            ->filter(fn($user) => $user['enabled']) // Solo usuarios habilitados
            ->map(fn($user) => [
                'id'   => $user['id'],
                'name' => $user['name'],
                'email' => $user['email']
            ])
            ->values();

        // Devuelve los usuarios listos para usarse en un select
        return response()->json($enabledUsers);
    }

    public function editBasic(User $user)
    {
        $this->authorizeBasicUserAccess($user);
        $this->authorizeInternalUserManagement($user);

        return view('crud.users.edit_basic', $this->basicUserEditorData($user));
    }

    private function basicUserEditorData(User $user): array
    {
        return [
            'user' => $user,
            'roles' => Role::orderBy('name')->get(),
            'permissions' => Permission::orderBy('name')->get(),
            'userRoleNames' => $user->getRoleNames()->all(),
            'userPermissionNames' => $user->permissions->pluck('name')->all(),
        ];
    }

    private function canEditBasicFromCos(User $user): bool
    {
        return $user->isCliente()
            && $this->isAdminUser()
            && $this->canEditCosUserData()
            && auth()->user()->can('crud.users.index')
            && (! $user->is_superadmin || auth()->user()->isSuperadmin());
    }

    public function updateBasic(Request $request, User $user)
    {
        $this->authorizeBasicUserAccess($user);
        $this->authorizeInternalUserManagement($user);
        $this->protectSuperadminAccount($user);
        $wasInternalUser = $user->isInternalUser();
        $cosUrl = $request->boolean('return_to_cos') && $this->canEditBasicFromCos($user)
            ? route('crud.users.edit', $user).'#basic-edit'
            : null;

        $validation = Validator::make($request->all(), [
            'name'      => 'required|string|max:255',
            'nombres'   => 'required|string|max:255',
            'apellidos' => 'required|string|max:255',
            'email'     => 'required|email|unique:users,email,' . $user->id,
            'phone'     => 'required|string|max:25',
            'hs_id'     => 'nullable|string|max:255',
            'tl_id'     => 'nullable|string|max:255',

            // Password opcional
            'password'  => 'nullable|string|min:8|confirmed',

            'passport'  => 'required|string|min:8|max:20|unique:users,passport,' . $user->id,
            'genealogy_tree_id' => $this->genealogyTreeIdRules(),

            // Roles/Permisos opcionales
            'roles'         => 'array',
            'roles.*'       => 'string',
            'permissions'   => 'array',
            'permissions.*' => 'string',
        ]);
        if ($cosUrl === null) {
            $validation->validate();
        } elseif ($validation->fails()) {
            return redirect()->to($cosUrl)->withErrors($validation, 'cosBasic')
                ->withInput($request->except(['password', 'password_confirmation']));
        }
        $willBeClient = in_array('Cliente', $request->input('roles', []), true);
        abort_if($user->isCliente() !== $willBeClient && ! auth()->user()?->isSuperadmin(), 403,
            'Solo un superadmin puede cambiar una cuenta entre contacto y usuario interno.');
        abort_if($user->getAttribute('is_superadmin') && in_array('Cliente', $request->input('roles', []), true), 422,
            'Retira primero la marca de superadmin antes de asignar el rol Representado.');

        // ✅ Datos básicos
        $user->name      = $request->name;
        $user->nombres   = $request->nombres;
        $user->apellidos = $request->apellidos;
        $user->email     = $request->email;
        $user->phone     = $request->phone;
        $user->passport  = $request->passport;
        $user->hs_id     = $request->filled('hs_id') ? $request->hs_id : null;
        $user->tl_id     = $request->filled('tl_id') ? $request->tl_id : null;

        if ($request->filled('password')) {
            $user->password = bcrypt($request->password);
            // Manteniendo tu esquema actual (si lo usas en algún lado)
            $user->password_md5 = md5($request->password);
        }

        $user->save();
        $this->syncGenealogyTreeId($user, $request->input('genealogy_tree_id'));

        // ✅ Roles: sync
        $roles = $request->input('roles', []);
        $user->syncRoles($roles);

        // ✅ Permisos directos: sync (independiente de roles)
        $permissions = $request->input('permissions', []);
        $user->syncPermissions($permissions);

        if ($cosUrl !== null && $user->isCliente()) {
            return redirect()->to($cosUrl)->with('success', 'Datos básicos actualizados.');
        }

        return redirect($wasInternalUser || $user->isInternalUser()
            ? route('crm.internal-users.index')
            : route('crud.users.index'))
            ->with('success', 'Usuario actualizado (modo básico).');
    }

    /**
     * SOLO ADMIN
     * Ajusta los nombres según tus roles reales.
     */
    private function authorizeAdminOnly(): void
    {
        abort_unless($this->isAdminUser(), 403);
    }

    private function authorizeBasicUserAccess(User $user): void
    {
        if ($user->isInternalUser()) {
            abort_unless(auth()->user()?->isSuperadmin(), 403);

            return;
        }

        $this->authorizeAdminOnly();
    }

    private function protectSuperadminAccount(User $user): void
    {
        abort_if($user->getAttribute('is_superadmin') && ! auth()->user()?->isSuperadmin(), 403,
            'Solo un superadmin puede modificar esta cuenta.');
    }

    private function isAdminUser(): bool
    {
        if (! auth()->check()) {
            return false;
        }

        $allowed = ['Administrador', 'Admin', 'Super Admin', 'SuperAdmin'];

        return auth()->user()->can('administrador')
            || auth()->user()->hasAnyRole($allowed);
    }

    private function genealogyTreeIdRules(): array
    {
        return [
            'nullable',
            'string',
            'max:175',
            function (string $attribute, mixed $value, \Closure $fail): void {
                $treeId = trim((string) $value);

                if ($treeId !== '' && ! Agcliente::where('IDCliente', $treeId)->where('IDPersona', 1)->exists()) {
                    $fail('El ID secundario no corresponde a un árbol existente.');
                }
            },
        ];
    }

    private function canManageGenealogyTreeLink(): bool
    {
        return auth()->check() && auth()->user()->can('genealogista');
    }

    private function syncGenealogyTreeId(User $user, mixed $treeId): void
    {
        $treeId = trim((string) $treeId);
        $previousTreeId = $user->genealogyTreeLink()->value('tree_id');

        if ($previousTreeId === ($treeId === '' ? null : $treeId)) {
            return;
        }

        if ($treeId === '') {
            $user->genealogyTreeLink()->delete();
            $user->unsetRelation('genealogyTreeLink');
        } else {
            UserGenealogyTreeLink::updateOrCreate(
                ['user_id' => $user->id],
                ['tree_id' => $treeId]
            );
            $user->unsetRelation('genealogyTreeLink');
        }

        User::recordChangeAudit(
            $user,
            ['genealogy_tree_id' => $previousTreeId],
            ['genealogy_tree_id' => $treeId === '' ? null : $treeId],
        );
    }

    private function canEditCosUserData(): bool
    {
        return auth()->check()
            && auth()->user()->getRoleNames()->contains(
                fn (string $role): bool => mb_strtolower(trim($role)) !== 'cliente'
            );
    }

    /**
     * Teamleader properties without a users-table column. They use the
     * extensible profile store, keeping the legacy users row from growing.
     */
    private function teamleaderExtensibleProfileFields(): array
    {
        return [
            'nombre_proyecto' => ['label' => 'Nombre proyecto', 'group' => '1.- Proyecto'],
            'linaje' => ['label' => 'Linaje', 'group' => '4.- Familia'],
            'linea_de_venezuela' => ['label' => 'Línea de Venezuela', 'group' => '4.- Familia'],
            'numero_pasaporte_responsable_pago' => ['label' => 'N° pasaporte responsable pago', 'group' => 'Responsable del pago'],
        ];
    }

    private function persistLocalExtensibleProfileFields(User $user, array $values): void
    {
        if ($values === [] || ! Schema::hasTable('custom_field_values') || ! Schema::hasTable('custom_field_definitions')) {
            return;
        }

        $profile = app(UnifiedClientProfileService::class);
        $oldValues = [];
        $newValues = [];

        foreach ($values as $key => $value) {
            $definition = $profile->defineField(array_merge(
                ['key' => $key, 'data_type' => 'text'],
                $this->teamleaderExtensibleProfileFields()[$key],
            ));
            $previous = CustomFieldValue::query()
                ->where('custom_field_definition_id', $definition->id)
                ->forEntity('client', $user->id)
                ->first()?->decoded_value;

            // These fields are displayed with Teamleader's taxonomy, but the
            // COS is the local source of truth for this screen. Do not queue
            // any outbound integration work (including Teamleader updates).
            $profile->setValue($user, $definition, $value, 'legacy_app', null, false);

            if ((string) $previous !== (string) $value) {
                $oldValues[$key] = $previous;
                $newValues[$key] = $value;
            }
        }

        if ($newValues !== []) {
            User::recordChangeAudit($user, $oldValues, $newValues);
        }
    }

}
