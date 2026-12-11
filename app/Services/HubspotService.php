<?php

namespace App\Services;

use App\Exceptions\HubspotContactUpdateException;
use App\Exceptions\HubspotApiException;
use App\Exceptions\HubspotObjectIdentityMismatch;
use HubSpot\Factory;
use HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectInput;
use HubSpot\Client\Crm\Contacts\Model\BatchInputSimplePublicObjectBatchInput as ContactBatchInput;
use HubSpot\Client\Crm\Contacts\Model\SimplePublicObjectBatchInput as ContactBatchObjectInput;
use HubSpot\Client\Crm\Contacts\ApiException as ContactException;
use HubSpot\Client\Crm\Deals\ApiException as DealException;
use HubSpot\Client\Crm\Deals\Model\BatchInputSimplePublicObjectBatchInput as DealBatchInput;
use HubSpot\Client\Crm\Deals\Model\SimplePublicObjectBatchInput as DealBatchObjectInput;
use HubSpot\Client\Crm\Associations\Model\BatchInputPublicObjectId;
use HubSpot\Client\Crm\Associations\ApiException as AssociationsApiException;
use HubSpot\Client\Crm\Properties\ApiException as PropertiesApiException;
use HubSpot\Client\Crm\Deals\Model\BatchReadInputSimplePublicObjectId;
use App\Models\AssocTlHs;
use App\Models\Compras;
use App\Models\Factura;
use App\Models\Negocio;
use App\Models\Servicio;
use App\Models\User;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\ClientInterface;
use HubSpot\Client\Files\ApiException as FilesApiException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\TransferStats;
use GuzzleHttp\Promise;
use GuzzleHttp\Psr7\Response;
use HubSpot\Client\Crm\Contacts\Model\Filter;
use HubSpot\Client\Crm\Contacts\Model\FilterGroup;
use HubSpot\Client\Crm\Contacts\Model\PublicObjectSearchRequest;
use HubSpot\Client\Settings\Users\ApiException as UsersApiException;
use HubSpot\Client\Settings\Users\Model\UserProvisionRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

use HubSpot\Client\Files\Model\FileUpdateInput;

class HubspotService
{
    protected $hubspot;

    private const FORMULARIO_001_COMMON_FIELDS = [
        'email' => ['label' => 'Correo'],
        'city' => ['label' => 'Ciudad de residencia'],
        'address' => ['label' => 'Dirección'],
        'genero' => ['label' => 'Género'],
        'edo_civil' => ['label' => 'Estado civil'],
        'fecha_nac' => ['label' => 'Fecha de nacimiento'],
        'ciudad_de_nacimiento' => ['label' => 'Ciudad de nacimiento'],
        'nombres_y_apellidos_del_padre' => ['label' => 'Nombres y apellidos del padre'],
        'nombres_y_apellidos_de_madre' => ['label' => 'Nombres y apellidos de la madre'],
        'fecha_de_caducidad_del_pasaporte' => ['label' => 'Fecha de caducidad del pasaporte'],
        'pais_de_expedicion_del_pasaporte' => ['label' => 'País de expedición del pasaporte'],
        'tiene_hijos' => ['label' => 'Tiene hijos'],
        'cuantos_hijos_tiene_' => ['label' => 'Cantidad de hijos'],
        'nacionalidad_solicitada' => ['label' => 'Nacionalidad solicitada'],
        'requiere_tutor_o_representante_legal_' => ['label' => 'Requiere tutor o representante legal'],
        'pasaporte__documento_' => ['label' => 'Pasaporte simple', 'type' => 'file'],
        'partida_de_nacimiento_simple__' => ['label' => 'Partida de nacimiento simple', 'type' => 'file'],
        'documentos_adicionales' => ['label' => 'Documentos adicionales', 'type' => 'file'],
    ];

    /** Formulario 001 histórico, mostrado cuando no hay un 001 específico. */
    private const FORMULARIO_001_DEFAULT_FORM = [
        'service' => 'Formulario 001 predeterminado',
        'title' => 'Formulario 001',
        'form_id' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde',
        'fields' => [
            'tengo_certeza_de_mi_antepasado_espanol_' => ['label' => 'Certeza sobre antepasado español'],
            'vinculo_antepasados' => ['label' => 'Vínculo con antepasado'],
        ],
    ];

    /** Formularios 001 y propiedades de contacto para cada servicio. */
    private const FORMULARIO_001_FORMS = [
        'nacionalidad portuguesa para familiares' => [
            'service' => 'Nacionalidad Portuguesa para Familiares',
            'title' => 'Formulario 001 · Nacionalidad Portuguesa para Familiares',
            'form_id' => '5d4f503d-401c-4482-99d4-ba48eeb77f54',
            'fields' => [
                'n1_que_parentesco_tiene_con_la_persona_de_nacionalidad_portuguesa' => ['label' => '1. ¿Qué parentesco tiene con la persona de nacionalidad portuguesa?'],
                'que_parentesco_tiene_con_la_persona_de_nacionalidad_portuguesa' => ['label' => '¿Qué parentesco tiene con la persona de nacionalidad portuguesa?'],
                'n2_como_obtuvo_la_nacionalidad_portuguesa_su_familiar' => ['label' => '2. ¿Cómo obtuvo la nacionalidad portuguesa su familiar?'],
                'n3_su_familiar_conserva_actualmente_la_nacionalidad_portuguesa' => ['label' => '3. ¿Su familiar conserva actualmente la nacionalidad portuguesa?'],
                'n4_su_familiar_reside_actualmente_en_portugal' => ['label' => '4. ¿Su familiar reside actualmente en Portugal?'],
                'n5_su_familiar_perdio_renuncio_o_recupero_en_algun_momento_la_nacionalidad_portuguesa' => ['label' => '5. ¿Su familiar perdió, renunció o recuperó en algún momento la nacionalidad portuguesa?'],
                'en_caso_afirmativo_que_ocurrio_con_la_nacionalidad_portuguesa_de_su_familiar' => ['label' => '¿Qué ocurrió con la nacionalidad portuguesa de su familiar?'],
                'n3_su_padre_o_madre_ya_tenia_la_nacionalidad_portuguesa_cuando_usted_nacio' => ['label' => '¿Su padre o madre ya tenía la nacionalidad portuguesa cuando usted nació?'],
                'su_padre_o_madre_obtuvo_la_nacionalidad_portuguesa_despues_de_su_nacimiento' => ['label' => '¿Su padre o madre obtuvo la nacionalidad portuguesa después de su nacimiento?'],
                'n4_su_padremadre_hijoa_del_ciudadano_portugues_conserva_la_nacionalidad_portuguesa' => ['label' => '¿Su padre, madre, hijo o hija del ciudadano portugués conserva la nacionalidad portuguesa?'],
                'n5_cuenta_con_documentos_que_permitan_demostrar_el_vinculo_familiar_con_el_ciudadano_portugues' => ['label' => '¿Cuenta con documentos que permitan demostrar el vínculo familiar con el ciudadano portugués?'],
                'cuenta_con_las_partidas_de_nacimiento_que_acreditan_la_linea_familiar_hasta_el_ciudadano_portugues' => ['label' => '¿Cuenta con las partidas de nacimiento que acreditan la línea familiar hasta el ciudadano portugués?'],
                'tiene_la_partida_de_nacimiento_que_prueba_que_su_padremadre_es_hijoa_de_un_ciudadano_portugues' => ['label' => '¿Tiene la partida de nacimiento que prueba que su padre o madre es hijo o hija de un ciudadano portugués?'],
            ],
        ],
        'nacionalidad portuguesa por conyuge' => [
            'service' => 'Nacionalidad Portuguesa por Cónyuge',
            'title' => 'Formulario 001 · Nacionalidad Portuguesa por Cónyuge',
            'form_id' => 'db8b5601-39bb-468c-bfb4-b757a342ad4f',
            'excluded_common_fields' => [
                'nombres_y_apellidos_del_padre',
                'nombres_y_apellidos_de_madre',
            ],
            'fields' => [
                'n1_que_parentesco_tiene_con_la_persona_de_nacionalidad_portuguesa' => ['label' => '1. ¿Qué parentesco tiene con la persona de nacionalidad portuguesa?'],
                'que_parentesco_tiene_con_la_persona_de_nacionalidad_portuguesa' => ['label' => '¿Qué parentesco tiene con la persona de nacionalidad portuguesa?'],
                'n2_como_obtuvo_la_nacionalidad_portuguesa_su_familiar' => ['label' => '2. ¿Cómo obtuvo la nacionalidad portuguesa su familiar?'],
                'n3_su_familiar_conserva_actualmente_la_nacionalidad_portuguesa' => ['label' => '¿Su familiar conserva actualmente la nacionalidad portuguesa?'],
                'n4_su_familiar_reside_actualmente_en_portugal' => ['label' => '¿Su familiar reside actualmente en Portugal?'],
                'n5_su_familiar_perdio_renuncio_o_recupero_en_algun_momento_la_nacionalidad_portuguesa' => ['label' => '¿Su familiar perdió, renunció o recuperó en algún momento la nacionalidad portuguesa?'],
                'en_caso_afirmativo_que_ocurrio_con_la_nacionalidad_portuguesa_de_su_familiar' => ['label' => '¿Qué ocurrió con la nacionalidad portuguesa de su familiar?'],
                'n3_su_padre_o_madre_ya_tenia_la_nacionalidad_portuguesa_cuando_usted_nacio' => ['label' => '3. ¿Su padre o madre ya tenía la nacionalidad portuguesa cuando usted nació?'],
                'su_padre_o_madre_obtuvo_la_nacionalidad_portuguesa_despues_de_su_nacimiento' => ['label' => '¿Su padre o madre obtuvo la nacionalidad portuguesa después de su nacimiento?'],
                'n4_su_padremadre_hijoa_del_ciudadano_portugues_conserva_la_nacionalidad_portuguesa' => ['label' => '4. ¿Su padre, madre, hijo o hija del ciudadano portugués conserva la nacionalidad portuguesa?'],
                'n5_cuenta_con_documentos_que_permitan_demostrar_el_vinculo_familiar_con_el_ciudadano_portugues' => ['label' => '5. ¿Cuenta con documentos que permitan demostrar el vínculo familiar con el ciudadano portugués?'],
                'cuenta_con_las_partidas_de_nacimiento_que_acreditan_la_linea_familiar_hasta_el_ciudadano_portugues' => ['label' => '¿Cuenta con las partidas de nacimiento que acreditan la línea familiar hasta el ciudadano portugués?'],
                'tiene_la_partida_de_nacimiento_que_prueba_que_su_padremadre_es_hijoa_de_un_ciudadano_portugues' => ['label' => '¿Tiene la partida de nacimiento que prueba que su padre o madre es hijo o hija de un ciudadano portugués?'],
            ],
        ],
        'nacionalidad espanola para familiares' => [
            'service' => 'Nacionalidad Española para Familiares',
            'title' => 'Formulario 001 · Nacionalidad Española para Familiares',
            'form_id' => '5ab1cc74-b914-4f0f-aabb-7c61e11d0f0f',
            'fields' => [
                'n1_que_parentesco_tiene_con_la_persona_de_nacionalidad_espanola' => ['label' => '1. ¿Qué parentesco tiene con la persona de nacionalidad española?'],
                'que_parentesco_tiene_con_la_persona_de_nacionalidad_espanola' => ['label' => '¿Qué parentesco tiene con la persona de nacionalidad española?'],
                'n2_como_obtuvo_la_nacionalidad_espanola_su_familiar' => ['label' => '2. ¿Cómo obtuvo la nacionalidad española su familiar?'],
                'su_familiar_conserva_actualmente_la_nacionalidad_espanola' => ['label' => '¿Su familiar conserva actualmente la nacionalidad española?'],
                'su_familiar_reside_actualmente_en_espana' => ['label' => '¿Su familiar reside actualmente en España?'],
                'su_familiar_perdio_renuncio_o_recupero_en_algun_momento_la_nacionalidad_espanola' => ['label' => '¿Su familiar perdió, renunció o recuperó en algún momento la nacionalidad española?'],
                'que_ocurrio_con_la_nacionalidad_espanola_de_su_familiar' => ['label' => '¿Qué ocurrió con la nacionalidad española de su familiar?'],
                'n3_su_padre_o_madre_ya_tenia_la_nacionalidad_espanola_cuando_usted_nacio' => ['label' => '¿Su padre o madre ya tenía la nacionalidad española cuando usted nació?'],
                'su_padre_o_madre_obtuvo_la_nacionalidad_espanola_despues_de_su_nacimiento_clonada' => ['label' => '¿Su padre o madre obtuvo la nacionalidad española después de su nacimiento?'],
                'n4_su_padremadre_hijoa_del_ciudadano_portugues_conserva_la_nacionalidad_espanola' => ['label' => '¿Su padre, madre, hijo o hija del ciudadano español conserva la nacionalidad española?'],
                'n5_cuenta_con_documentos_que_permitan_demostrar_el_vinculo_familiar_con_el_ciudadano_espanol' => ['label' => '¿Cuenta con documentos que permitan demostrar el vínculo familiar con el ciudadano español?'],
                'cuenta_con_las_partidas_de_nacimiento_que_acreditan_la_linea_familiar_hasta_el_ciudadano_espanol' => ['label' => '¿Cuenta con las partidas de nacimiento que acreditan la línea familiar hasta el ciudadano español?'],
                'tiene_la_partida_de_nacimiento_que_prueba_que_su_padremadre_es_hijoa_de_un_ciudadano_espanol' => ['label' => '¿Tiene la partida de nacimiento que prueba que su padre o madre es hijo o hija de un ciudadano español?'],
            ],
        ],
        'nacionalidad espanola por conyuge' => [
            'service' => 'Nacionalidad Española por Cónyuge',
            'title' => 'Formulario 001 · Nacionalidad Española por Cónyuge',
            'form_id' => 'eafda353-6a99-419d-aa6e-221e2c880a46',
            'excluded_common_fields' => [
                'nombres_y_apellidos_del_padre',
                'nombres_y_apellidos_de_madre',
            ],
            'fields' => [
                'n1_que_parentesco_tiene_con_la_persona_de_nacionalidad_espanola' => ['label' => '1. ¿Qué parentesco tiene con la persona de nacionalidad española?'],
                'que_parentesco_tiene_con_la_persona_de_nacionalidad_espanola' => ['label' => '¿Qué parentesco tiene con la persona de nacionalidad española?'],
                'n2_como_obtuvo_la_nacionalidad_espanola_su_familiar' => ['label' => '2. ¿Cómo obtuvo la nacionalidad española su familiar?'],
                'su_familiar_conserva_actualmente_la_nacionalidad_espanola' => ['label' => '¿Su familiar conserva actualmente la nacionalidad española?'],
                'su_familiar_reside_actualmente_en_espana' => ['label' => '¿Su familiar reside actualmente en España?'],
                'su_familiar_perdio_renuncio_o_recupero_en_algun_momento_la_nacionalidad_espanola' => ['label' => '¿Su familiar perdió, renunció o recuperó en algún momento la nacionalidad española?'],
                'que_ocurrio_con_la_nacionalidad_espanola_de_su_familiar' => ['label' => '¿Qué ocurrió con la nacionalidad española de su familiar?'],
                'n3_su_padre_o_madre_ya_tenia_la_nacionalidad_espanola_cuando_usted_nacio' => ['label' => '3. ¿Su padre o madre ya tenía la nacionalidad española cuando usted nació?'],
                'su_padre_o_madre_obtuvo_la_nacionalidad_espanola_despues_de_su_nacimiento_clonada' => ['label' => '¿Su padre o madre obtuvo la nacionalidad española después de su nacimiento?'],
                'n4_su_padremadre_hijoa_del_ciudadano_portugues_conserva_la_nacionalidad_espanola' => ['label' => '4. ¿Su padre, madre, hijo o hija del ciudadano español conserva la nacionalidad española?'],
                'n5_cuenta_con_documentos_que_permitan_demostrar_el_vinculo_familiar_con_el_ciudadano_espanol' => ['label' => '5. ¿Cuenta con documentos que permitan demostrar el vínculo familiar con el ciudadano español?'],
                'cuenta_con_las_partidas_de_nacimiento_que_acreditan_la_linea_familiar_hasta_el_ciudadano_espanol' => ['label' => '¿Cuenta con las partidas de nacimiento que acreditan la línea familiar hasta el ciudadano español?'],
                'tiene_la_partida_de_nacimiento_que_prueba_que_su_padremadre_es_hijoa_de_un_ciudadano_espanol' => ['label' => '¿Tiene la partida de nacimiento que prueba que su padre o madre es hijo o hija de un ciudadano español?'],
            ],
        ],
    ];

    public function __construct()
    {
        $this->hubspot = $this->makeHubspotClient();
    }

    private function makeHubspotClient()
    {
        return Factory::createWithAccessToken(
            (string) config('services.hubspot.key'),
            $this->makeHttpClient()
        );
    }

    protected function makeHttpClient(array $options = []): ClientInterface
    {
        return new GuzzleClient(array_merge([
            'verify' => $this->hubspotCaBundle(),
            'force_ip_resolve' => $this->hubspotIpResolve(),
            'connect_timeout' => 10,
            'timeout' => 30,
            'on_stats' => function (TransferStats $stats): void {
                \App\Support\CosPageTiming::httpTransfer('HubSpot', $stats);
                $response = $stats->getResponse();
                if ($response instanceof ResponseInterface) {
                    $this->captureHubspotRateLimits($response);
                }
            },
        ], $options));
    }

    private function hubspotIpResolve(): string
    {
        $mode = strtolower((string) config('services.hubspot.force_ip_resolve', 'v4'));

        return in_array($mode, ['v4', 'v6'], true) ? $mode : 'v4';
    }

    private function hubspotCaBundle()
    {
        $paths = array_filter([
            config('services.hubspot.ca_bundle'),
            ini_get('curl.cainfo') ?: null,
            ini_get('openssl.cafile') ?: null,
            base_path('storage/certs/cacert.pem'),
            'C:\\xampp\\php\\extras\\ssl\\cacert.pem',
            'C:\\xampp\\phpMyAdmin\\vendor\\composer\\ca-bundle\\res\\cacert.pem',
            'C:\\xampp\\perl\\vendor\\lib\\Mozilla\\CA\\cacert.pem',
        ]);

        foreach ($paths as $path) {
            if (is_string($path) && file_exists($path)) {
                return $path;
            }
        }

        return true;
    }

    /**
     * Reads property definitions only. This intentionally does not fetch any
     * Contact or Deal records, so it is safe to use from the audit catalogue.
     *
     * @return array<int, array{key:string,label:string,type:?string,field_type:?string,group:?string,description:?string}>
     */
    public function propertyCatalog(string $objectType): array
    {
        if (! in_array($objectType, ['contacts', 'deals'], true)) {
            throw new \InvalidArgumentException('El catálogo de HubSpot solo admite Contacts o Deals.');
        }

        try {
            $properties = $this->hubspot
                ->crm()
                ->properties()
                ->coreApi()
                ->getAll($objectType)
                ->getResults();

            return collect($properties)
                ->map(function ($property): array {
                    $read = static function ($object, string $method): ?string {
                        if (! method_exists($object, $method)) {
                            return null;
                        }

                        $value = $object->{$method}();

                        return $value === null || $value === '' ? null : (string) $value;
                    };

                    return [
                        // HubSpot identifies a property by its API name.
                        'key' => (string) $property->getName(),
                        'label' => $read($property, 'getLabel') ?: (string) $property->getName(),
                        'type' => $read($property, 'getType'),
                        'field_type' => $read($property, 'getFieldType'),
                        'group' => $read($property, 'getGroupName'),
                        'description' => $read($property, 'getDescription'),
                    ];
                })
                ->filter(fn (array $property): bool => $property['key'] !== '')
                ->unique('key')
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();
        } catch (PropertiesApiException $exception) {
            throw new \RuntimeException('HubSpot no permitió leer su catálogo de propiedades (HTTP '.$exception->getCode().'): '.$exception->getMessage(), 0, $exception);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('No fue posible leer el catálogo de propiedades de HubSpot: '.$exception->getMessage(), 0, $exception);
        }
    }

    public function getAllContactsByOwnerId(
        string $ownerId,
        array $properties = ['email', 'firstname', 'lastname', 'hubspot_owner_id'],
        int $limit = 100
    ): array {
        $all = [];
        $after = null;

        try {
            do {
                $filter = new Filter();
                $filter
                    ->setOperator('EQ')
                    ->setPropertyName('hubspot_owner_id')
                    ->setValue($ownerId);

                $filterGroup = new FilterGroup();
                $filterGroup->setFilters([$filter]);

                $searchRequest = new PublicObjectSearchRequest();
                $searchRequest->setFilterGroups([$filterGroup]);
                $searchRequest->setProperties($properties);
                $searchRequest->setLimit($limit);

                if (!is_null($after)) {
                    $searchRequest->setAfter($after);
                }

                // This legacy SDK path must use the same global limiter as the
                // migration jobs so owner reconciliation cannot exceed the
                // shared HubSpot budget.
                $this->hubspotThrottle();
                $page = $this->hubspot->crm()->contacts()->searchApi()->doSearch($searchRequest);

                foreach ($page->getResults() as $contact) {
                    $all[] = [
                        'id' => $contact->getId(),
                        'properties' => $contact->getProperties(),
                    ];
                }

                // Paginación
                $paging = $page->getPaging();
                $after = ($paging && $paging->getNext())
                    ? $paging->getNext()->getAfter()
                    : null;

            } while (!is_null($after));

            return $all;

        } catch (\Exception $e) {
            throw new \Exception("Error al obtener contactos por ownerId en HubSpot: " . $e->getMessage());
        }
    }

    /**
     * Read HubSpot owners through the shared request limiter.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllOwners(bool $includeArchived = false): array
    {
        $owners = [];
        $after = null;

        do {
            $query = [
                'limit' => 500,
                'archived' => $includeArchived ? 'true' : 'false',
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            $this->hubspotThrottle();
            $response = $this->hubspot->apiRequest([
                'method' => 'GET',
                'path' => '/crm/v3/owners',
                'query' => $query,
            ]);
            $body = json_decode((string) $response->getBody(), true) ?: [];

            foreach ($body['results'] ?? [] as $owner) {
                $id = trim((string) ($owner['id'] ?? ''));
                if ($id === '') {
                    continue;
                }

                $owners[] = [
                    'id' => $id,
                    'email' => strtolower(trim((string) ($owner['email'] ?? ''))),
                    'name' => trim(implode(' ', array_filter([
                        $owner['firstName'] ?? null,
                        $owner['lastName'] ?? null,
                    ]))) ?: (string) ($owner['name'] ?? ''),
                    'active' => $owner['active'] ?? null,
                    'createdAt' => $owner['createdAt'] ?? null,
                    'updatedAt' => $owner['updatedAt'] ?? null,
                ];
            }

            $after = $body['paging']['next']['after'] ?? null;
        } while ($after !== null);

        return $owners;
    }

    public function check001(string $hsId, int $maxRetries = 100, int $sleepSeconds = 2): ?array
    {
        $contactData = null;

        for ($i = 0; $i < $maxRetries; $i++) {
            try {
                $contactData = $this->getContactById($hsId);

                if ($contactData) {
                    $props = $contactData['properties'] ?? [];

                    // Checar campo de archivo "pasaporte__documento_"
                    if (!empty($props['pasaporte__documento_'])) {
                        // Contacto encontrado y con el archivo cargado
                        return $contactData;
                    }
                }
            } catch (\Exception $e) {
                \Log::warning("HubSpot check001 intento $i fallo: " . $e->getMessage());
            }

            sleep($sleepSeconds);
        }

        return null; // no se encontró en el tiempo esperado
    }

    public function createContact(array $properties): ?string
    {
        try {
            // Crear el objeto de entrada para la API de HubSpot
            $contactInput = new SimplePublicObjectInput([
                'properties' => array_filter($properties, fn($value) => !is_null($value)) // Filtra valores nulos
            ]);

            // Enviar solicitud para crear el contacto
            $response = $this->hubspot->crm()->contacts()->basicApi()->create($contactInput);

            // Retornar el ID del contacto creado
            return $response->getId();
        } catch (ContactException $e) {
            // Loguear el error para depuración
            \Log::error('Error al crear contacto en HubSpot: ' . $e->getMessage(), [
                'response' => $e->getResponseBody(),
                'code' => $e->getCode(),
                'properties' => $properties
            ]);
            throw new \Exception('No se pudo crear el contacto en HubSpot: ' . $e->getMessage());
        }
    }

    public function executeConcurrent(array $callbacks)
    {
        $promises = [];

        foreach ($callbacks as $key => $callback) {
            $promises[$key] = $callback();
        }

        $results = Promise\Utils::settle($promises)->wait();

        $output = [];
        foreach ($results as $key => $result) {
            $output[$key] = $result['state'] === 'fulfilled' ? $result['value'] : null;
        }

        return $output;
    }

    /**
     * Buscar un contacto por correo electrónico.
     */
    public function searchContactByEmail($email)
    {
        try {
            $filter = new \HubSpot\Client\Crm\Contacts\Model\Filter();
            $filter
                ->setOperator('EQ')
                ->setPropertyName('email')
                ->setValue($email);

            $filterGroup = new \HubSpot\Client\Crm\Contacts\Model\FilterGroup();
            $filterGroup->setFilters([$filter]);

            $searchRequest = new \HubSpot\Client\Crm\Contacts\Model\PublicObjectSearchRequest();
            $searchRequest->setFilterGroups([$filterGroup]);
            $searchRequest->setProperties(['email']); // Puedes agregar más propiedades si lo deseas
            $searchRequest->setLimit(1);

            $contactsPage = $this->hubspot->crm()->contacts()->searchApi()->doSearch($searchRequest);

            if (count($contactsPage->getResults()) > 0) {
                $contact = $contactsPage->getResults()[0];
                return [
                    'id' => $contact->getId(),
                    'properties' => $contact->getProperties(),
                ];
            } else {
                // No se encontró el contacto
                return null;
            }
        } catch (ContactException $e) {
            throw new \Exception('Error al buscar el contacto en HubSpot: ' . $e->getMessage());
        }
    }

    public function getContactOwnerById($id): ?array
    {
        try {
            $this->hubspotThrottle();

            $contact = $this->hubspot
                ->crm()
                ->contacts()
                ->basicApi()
                ->getById((string) $id, ['email', 'hubspot_owner_id']);

            return [
                'id' => $contact->getId(),
                'properties' => $contact->getProperties(),
            ];
        } catch (ContactException $e) {
            throw new \Exception('Error al obtener owner del contacto en HubSpot: ' . $e->getMessage());
        }
    }

    /**
     * Devuelve solo los Formularios 001 vinculados a servicios pagados.
     */
    public function formulario001ForUser(User $user, bool $includeResponses = true): array
    {
        $dealServiceNames = Negocio::query()
            ->where('user_id', $user->id)
            ->get()
            ->flatMap(fn (Negocio $negocio): array => [
                $negocio->servicio_solicitado2,
                $negocio->servicio_solicitado,
            ])
            ->map(fn ($service): string => trim((string) $service))
            ->filter();

        $invoiceHashes = Factura::query()
            ->where('id_cliente', $user->id)
            ->pluck('hash_factura')
            ->filter();

        $purchases = Compras::query()
            ->with('servicio:id,nombre')
            ->where(function ($query) use ($user, $invoiceHashes): void {
                $query->where(function ($paidPurchases) use ($user): void {
                    $paidPurchases->where('id_user', $user->id)->where('pagado', 1);
                });

                if ($invoiceHashes->isNotEmpty()) {
                    $query->orWhereIn('hash_factura', $invoiceHashes);
                }
            })
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        $servicesByHubSpotId = Servicio::query()
            ->whereIn('id_hubspot', $purchases->pluck('servicio_hs_id')->filter()->unique())
            ->pluck('nombre', 'id_hubspot');

        $purchaseServiceNames = $purchases
            ->map(function (Compras $purchase) use ($servicesByHubSpotId): string {
                return trim((string) ($purchase->servicio?->nombre
                    ?: $servicesByHubSpotId->get($purchase->servicio_hs_id)
                    ?: $purchase->servicio_hs_id));
            })
            ->filter();

        $serviceNames = collect($dealServiceNames)
            ->merge($purchaseServiceNames)
            ->push((string) $user->servicio)
            ->filter();

        $definitions = [];
        $usingDefault = false;

        foreach ($serviceNames as $serviceName) {
            $serviceKey = $this->formulario001ServiceKey($serviceName);

            if (isset(self::FORMULARIO_001_FORMS[$serviceKey])) {
                $definitions[$serviceKey] = self::FORMULARIO_001_FORMS[$serviceKey];
            }
        }

        if ($definitions === []) {
            $definitions['default'] = self::FORMULARIO_001_DEFAULT_FORM;
            $usingDefault = true;
        }

        $forms = array_map(function (array $definition): array {
            return [
                'service' => $definition['service'],
                'title' => $definition['title'],
                'form_id' => $definition['form_id'],
                'fields' => $this->formulario001Fields($definition),
            ];
        }, array_values($definitions));

        if (! $includeResponses) {
            return [
                'status' => 'ok',
                'forms' => $forms,
                'using_default' => $usingDefault,
            ];
        }

        if (blank($user->hs_id)) {
            return [
                'status' => 'missing_contact',
                'forms' => $forms,
                'using_default' => $usingDefault,
            ];
        }

        $propertyNames = collect($forms)
            ->flatMap(fn (array $form): array => array_column($form['fields'], 'name'))
            ->unique()
            ->values()
            ->all();

        try {
            if (CrmContactMirrorService::localReadsEnabled()) {
                $snapshot = \App\Models\CrmContactSnapshot::where('provider', 'hubspot')->where('contact_id', (string) $user->hs_id)->first();
                if ($snapshot?->classification !== 'client') {
                    return ['status' => 'unavailable', 'forms' => $forms, 'using_default' => $usingDefault];
                }
                $properties = $snapshot->contact['properties'] ?? [];
            } else {
                $this->hubspotThrottle();
                $contact = \App\Support\CosPageTiming::external('hubspot_form001', 'HubSpot: respuestas del Formulario 001', function () use ($user, $propertyNames) {
                    return $this->hubspot->crm()->contacts()->basicApi()->getById((string) $user->hs_id, $propertyNames);
                });
                $properties = $contact->getProperties();
            }

            foreach ($forms as &$form) {
                foreach ($form['fields'] as &$field) {
                    $field['value'] = trim((string) ($properties[$field['name']] ?? ''));
                }
                unset($field);
            }
            unset($form);

            return [
                'status' => 'ok',
                'forms' => $forms,
                'using_default' => $usingDefault,
            ];
        } catch (\Throwable $exception) {
            Log::warning('No se pudieron obtener las respuestas del Formulario 001.', [
                'hubspot_contact_id' => $user->hs_id,
                'client_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);

            return [
                'status' => 'unavailable',
                'forms' => $forms,
                'using_default' => $usingDefault,
            ];
        }
    }

    private function formulario001Fields(array $definition): array
    {
        $commonFields = array_diff_key(
            self::FORMULARIO_001_COMMON_FIELDS,
            array_fill_keys($definition['excluded_common_fields'] ?? [], true)
        );

        return collect(array_merge($commonFields, $definition['fields']))
            ->map(function (array $field, string $name): array {
                return [
                    'name' => $name,
                    'label' => $field['label'],
                    'type' => $field['type'] ?? 'text',
                    'value' => '',
                ];
            })
            ->values()
            ->all();
    }

    private function formulario001ServiceKey(?string $serviceName): string
    {
        $asciiName = Str::ascii((string) $serviceName);

        $normalizedName = strtolower(trim(preg_replace('/\s+/', ' ', $asciiName) ?: ''));

        return Str::startsWith($normalizedName, 'nacionalidad ')
            ? $normalizedName
            : 'nacionalidad '.$normalizedName;
    }

    /**
     * Obtiene las respuestas actuales del Formulario 001 de un contacto.
     */
    public function formulario001ForContact(?string $contactId): array
    {
        $fields = collect(self::FORMULARIO_001_COMMON_FIELDS)
            ->map(function (array $definition, string $name): array {
                return [
                    'name' => $name,
                    'label' => $definition['label'],
                    'type' => $definition['type'] ?? 'text',
                    'value' => '',
                ];
            })
            ->values()
            ->all();

        if (blank($contactId)) {
            return ['status' => 'missing_contact', 'fields' => $fields];
        }

        try {
            $this->hubspotThrottle();

            $contact = $this->hubspot
                ->crm()
                ->contacts()
                ->basicApi()
                ->getById((string) $contactId, array_keys(self::FORMULARIO_001_COMMON_FIELDS));
            $properties = $contact->getProperties();

            foreach ($fields as &$field) {
                $field['value'] = trim((string) ($properties[$field['name']] ?? ''));
            }
            unset($field);

            return ['status' => 'ok', 'fields' => $fields];
        } catch (\Throwable $exception) {
            Log::warning('No se pudieron obtener las respuestas del Formulario 001.', [
                'hubspot_contact_id' => $contactId,
                'exception' => $exception->getMessage(),
            ]);

            return ['status' => 'unavailable', 'fields' => $fields];
        }
    }

    public function searchContactOwnerByEmail($email): ?array
    {
        try {
            $this->hubspotThrottle();

            $filter = new Filter();
            $filter
                ->setOperator('EQ')
                ->setPropertyName('email')
                ->setValue($email);

            $filterGroup = new FilterGroup();
            $filterGroup->setFilters([$filter]);

            $searchRequest = new PublicObjectSearchRequest();
            $searchRequest->setFilterGroups([$filterGroup]);
            $searchRequest->setProperties(['email', 'hubspot_owner_id']);
            $searchRequest->setLimit(1);

            $contactsPage = $this->hubspot->crm()->contacts()->searchApi()->doSearch($searchRequest);

            if (count($contactsPage->getResults()) === 0) {
                return null;
            }

            $contact = $contactsPage->getResults()[0];

            return [
                'id' => $contact->getId(),
                'properties' => $contact->getProperties(),
            ];
        } catch (ContactException $e) {
            throw new \Exception('Error al buscar owner del contacto en HubSpot: ' . $e->getMessage());
        }
    }

    public function createUser(array $payload): array
    {
        try {
            $this->hubspotThrottle();

            $userProvisionRequest = new UserProvisionRequest([
                'email' => (string) ($payload['email'] ?? ''),
                'role_id' => $payload['roleId'] ?? $payload['role_id'] ?? null,
                'primary_team_id' => $payload['primaryTeamId'] ?? $payload['primary_team_id'] ?? null,
                'secondary_team_ids' => $payload['secondaryTeamIds'] ?? $payload['secondary_team_ids'] ?? null,
                'send_welcome_email' => (bool) ($payload['sendWelcomeEmail'] ?? $payload['send_welcome_email'] ?? true),
            ]);

            if (! $userProvisionRequest->valid()) {
                throw new \InvalidArgumentException(
                    'Payload invalido para crear usuario HubSpot: ' .
                    implode(', ', $userProvisionRequest->listInvalidProperties())
                );
            }

            $createdUser = $this->hubspot
                ->settings()
                ->users()
                ->usersApi()
                ->create($userProvisionRequest);

            return [
                'id' => $createdUser->getId(),
                'email' => $createdUser->getEmail(),
                'roleId' => $createdUser->getRoleId(),
                'primaryTeamId' => $createdUser->getPrimaryTeamId(),
                'secondaryTeamIds' => $createdUser->getSecondaryTeamIds(),
            ];
        } catch (UsersApiException $e) {
            $body = $e->getResponseBody();
            $body = is_scalar($body)
                ? (string) $body
                : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            throw new \RuntimeException("Error creando usuario en HubSpot ({$e->getCode()}): {$body}", $e->getCode(), $e);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Error creando usuario en HubSpot: ' . $e->getMessage(), 0, $e);
        }
    }

    public function findUserByEmail(string $email): ?array
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return null;
        }

        try {
            $this->hubspotThrottle();

            $hubspotUser = $this->hubspot
                ->settings()
                ->users()
                ->usersApi()
                ->getById($email, 'EMAIL');

            return [
                'id' => $hubspotUser->getId(),
                'email' => $hubspotUser->getEmail(),
                'roleId' => $hubspotUser->getRoleId(),
                'primaryTeamId' => $hubspotUser->getPrimaryTeamId(),
                'secondaryTeamIds' => $hubspotUser->getSecondaryTeamIds(),
            ];
        } catch (UsersApiException $e) {
            if ((int) $e->getCode() === 404) {
                return null;
            }

            $body = $e->getResponseBody();
            $body = is_scalar($body)
                ? (string) $body
                : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            throw new \RuntimeException("Error buscando usuario en HubSpot ({$e->getCode()}): {$body}", $e->getCode(), $e);
        }
    }

    public function findOwnerByEmail(string $email, bool $includeArchived = false): ?array
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return null;
        }

        try {
            $this->hubspotThrottle();

            $response = $this->hubspot->apiRequest([
                'method' => 'GET',
                'path' => '/crm/v3/owners',
                'qs' => [
                    'email' => $email,
                    'archived' => $includeArchived ? 'true' : 'false',
                    'limit' => 100,
                ],
            ]);

            $body = json_decode((string) $response->getBody(), true) ?: [];
            $owners = $body['results'] ?? [];

            foreach ($owners as $owner) {
                if (strtolower(trim((string) ($owner['email'] ?? ''))) === $email) {
                    return $owner;
                }
            }

            return null;
        } catch (RequestException $e) {
            $statusCode = $e->getResponse()?->getStatusCode() ?: 0;
            $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

            throw new \RuntimeException("Error buscando owner en HubSpot ({$statusCode}): {$body}", $statusCode, $e);
        }
    }

    public function getOwnerById(string $ownerId): ?array
    {
        $ownerId = trim($ownerId);

        if ($ownerId === '') {
            return null;
        }

        try {
            $this->hubspotThrottle();

            $response = $this->hubspot->apiRequest([
                'method' => 'GET',
                'path' => "/crm/v3/owners/{$ownerId}",
            ]);

            return json_decode((string) $response->getBody(), true) ?: null;
        } catch (RequestException $e) {
            if ((int) ($e->getResponse()?->getStatusCode() ?: 0) === 404) {
                return null;
            }

            $statusCode = $e->getResponse()?->getStatusCode() ?: 0;
            $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

            throw new \RuntimeException("Error obteniendo owner en HubSpot ({$statusCode}): {$body}", $statusCode, $e);
        }
    }

    public function createTicket(array $properties, ?string $contactId = null): array
    {
        try {
            $this->hubspotThrottle();

            $payload = [
                'properties' => array_filter($properties, fn ($value) => $value !== null && $value !== ''),
            ];

            if ($contactId) {
                $payload['associations'] = [
                    [
                        'to' => ['id' => $contactId],
                        'types' => [
                            [
                                'associationCategory' => 'HUBSPOT_DEFINED',
                                'associationTypeId' => 16,
                            ],
                        ],
                    ],
                ];
            }

            $response = $this->hubspot->apiRequest([
                'method' => 'POST',
                'path' => '/crm/v3/objects/tickets',
                'body' => $payload,
            ]);

            return json_decode((string) $response->getBody(), true) ?: [];
        } catch (RequestException $e) {
            $statusCode = $e->getResponse()?->getStatusCode() ?: 0;
            $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

            throw new \RuntimeException("Error creando ticket en HubSpot ({$statusCode}): {$body}", $statusCode, $e);
        }
    }

    public function getDefaultTicketPipelineStage(): array
    {
        return $this->getTicketPipelineStage();
    }

    public function getTicketPipelineStage(?string $preferredPipelineId = null, ?string $preferredStageId = null): array
    {
        $preferredPipelineId = trim((string) $preferredPipelineId);
        $preferredStageId = trim((string) $preferredStageId);

        $pipelines = collect($this->getTicketPipelines())
            ->filter(fn ($pipeline) => ! ($pipeline['archived'] ?? false))
            ->sortBy('displayOrder')
            ->values();

        if ($pipelines->isEmpty()) {
            throw new \RuntimeException('HubSpot no devolvio pipelines activos de tickets.');
        }

        if ($preferredPipelineId !== '') {
            $pipeline = $pipelines->first(fn ($pipeline) => (string) ($pipeline['id'] ?? '') === $preferredPipelineId);

            if ($pipeline) {
                $stage = $this->chooseTicketStage($pipeline, $preferredStageId);

                if (! $stage) {
                    throw new \RuntimeException('HubSpot no devolvio etapas activas para el pipeline de tickets.');
                }

                return [
                    'hs_pipeline' => (string) $pipeline['id'],
                    'hs_pipeline_stage' => (string) $stage['id'],
                ];
            }
        }

        $pipeline = $pipelines->first();
        $stage = $this->chooseTicketStage($pipeline);

        if (! $stage) {
            throw new \RuntimeException('HubSpot no devolvio etapas activas para el pipeline de tickets.');
        }

        return [
            'hs_pipeline' => (string) $pipeline['id'],
            'hs_pipeline_stage' => (string) $stage['id'],
        ];
    }

    private function getTicketPipelines(): array
    {
        return Cache::remember('hubspot_ticket_pipelines', 3600, function () {
            try {
                $this->hubspotThrottle();

                $response = $this->hubspot->apiRequest([
                    'method' => 'GET',
                    'path' => '/crm/v3/pipelines/tickets',
                ]);

                $body = json_decode((string) $response->getBody(), true) ?: [];

                return $body['results'] ?? [];
            } catch (RequestException $e) {
                $statusCode = $e->getResponse()?->getStatusCode() ?: 0;
                $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

                throw new \RuntimeException("Error obteniendo pipeline de tickets en HubSpot ({$statusCode}): {$body}", $statusCode, $e);
            }
        });
    }

    private function chooseTicketStage(array $pipeline, ?string $preferredStageId = null): ?array
    {
        $preferredStageId = trim((string) $preferredStageId);
        $stages = collect($pipeline['stages'] ?? [])
            ->filter(fn ($stage) => ! ($stage['archived'] ?? false))
            ->sortBy('displayOrder')
            ->values();

        if ($stages->isEmpty()) {
            return null;
        }

        if ($preferredStageId !== '') {
            $stage = $stages->first(fn ($stage) => (string) ($stage['id'] ?? '') === $preferredStageId);

            if ($stage) {
                return $stage;
            }
        }

        return $stages->first(function ($stage) {
            return strtoupper((string) ($stage['metadata']['ticketState'] ?? '')) === 'OPEN';
        }) ?: $stages->first();
    }

    public function webhookObjectExists(string $entity, string $id): bool
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $entity) || ! ctype_digit($id) || strlen($id) > 64) {
            throw new \InvalidArgumentException('Invalid CRM object.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $url = "https://api.hubapi.com/crm/v3/objects/$entity/$id";
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->hubspotThrottle();
        $response = $this->makeHttpClient()->request('GET', $url, [
            'headers' => $headers, 'query' => ['properties' => 'hs_object_id'], 'http_errors' => false,
        ]);
        if ($response->getStatusCode() === 404) return false;
        if ($response->getStatusCode() !== 200) throw $this->apiException($response, 'object availability check');
        return true;
    }

    /** Retrieve a CRM object and every currently defined property for a webhook mirror. */
    public function webhookObject(string $entity, string $id, ?array $properties = null): ?array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $entity) || ! ctype_digit($id) || strlen($id) > 64) {
            throw new \InvalidArgumentException('Invalid CRM object.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $client = $this->makeHttpClient();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $propertyNames = $properties ?? $this->webhookObjectPropertyNames($entity, $client, $headers);
        $propertyNames = array_values(array_unique(array_filter($propertyNames,
            fn ($property) => is_string($property) && preg_match('/^[a-zA-Z0-9_]{1,191}$/', $property))));

        $query = $propertyNames === [] ? [] : ['properties' => implode(',', $propertyNames)];
        $url = "https://api.hubapi.com/crm/v3/objects/$entity/$id";
        $this->hubspotThrottle();
        $response = $client->request('GET', $url, ['headers' => $headers, 'query' => $query, 'http_errors' => false]);
        if ($response->getStatusCode() === 404) {
            // HubSpot separates archived records from active reads; try the archive before writing a tombstone.
            $this->hubspotThrottle();
            $response = $client->request('GET', $url, [
                'headers' => $headers, 'query' => $query + ['archived' => 'true'], 'http_errors' => false,
            ]);
            if ($response->getStatusCode() === 404) return null;
        }
        if ($response->getStatusCode() !== 200) {
            throw $this->apiException($response, 'object lookup');
        }

        $object = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($object) || ! is_array($object['properties'] ?? null)
            || ! is_scalar($object['id'] ?? null) || ! ctype_digit((string) $object['id'])) {
            throw new \UnexpectedValueException('Invalid HubSpot object response.');
        }
        if ((string) $object['id'] !== $id) {
            throw new HubspotObjectIdentityMismatch('HubSpot returned an ID different from the requested object.');
        }
        return $object;
    }

    /** Read one page for an explicit CRM backfill; callers choose dry-run or local persistence. */
    public function listWebhookObjects(string $entity, ?string $after = null, int $limit = 100, bool $archived = false): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $entity) || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Invalid HubSpot object page request.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $client = $this->makeHttpClient();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $query = array_filter([
            'limit' => $limit,
            'after' => $after,
            'archived' => $archived ? 'true' : null,
            'properties' => implode(',', $this->webhookObjectPropertyNames($entity, $client, $headers)),
        ], fn ($value) => $value !== null && $value !== '');
        $this->hubspotThrottle();
        $response = $client->request('GET', "https://api.hubapi.com/crm/v3/objects/$entity", [
            'headers' => $headers, 'query' => $query, 'http_errors' => false,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw $this->apiException($response, 'object listing');
        }
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($body['results'] ?? null)) throw new \UnexpectedValueException('Invalid HubSpot object page response.');
        return [
            'results' => $body['results'],
            'next' => data_get($body, 'paging.next.after'),
        ];
    }

    /** Search an object by an exact property value without logging response data. */
    public function searchWebhookObjects(string $entity, string $property, string $value, int $limit = 2): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $entity)
            || ! preg_match('/^[a-zA-Z0-9_]{2,191}$/', $property)
            || $limit < 1 || $limit > 10) {
            throw new \InvalidArgumentException('Invalid HubSpot object search.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $this->hubspotThrottle(2.5);
        $response = $this->makeHttpClient()->request('POST', "https://api.hubapi.com/crm/v3/objects/$entity/search", [
            'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
            'json' => [
                'filterGroups' => [['filters' => [['propertyName' => $property, 'operator' => 'EQ', 'value' => $value]]]],
                'properties' => [$property], 'limit' => $limit,
            ],
            'http_errors' => false,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw $this->apiException($response, 'object search');
        }
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($body['results'] ?? null)) throw new \UnexpectedValueException('Invalid HubSpot search response.');
        return $body['results'];
    }

    /** Create or update a CRM object. The caller supplies only allowlisted properties. */
    public function writeWebhookObject(string $entity, ?string $id, array $properties): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $entity)
            || ($id !== null && ! ctype_digit($id))
            || $properties === []) {
            throw new \InvalidArgumentException('Invalid HubSpot object write.');
        }
        foreach (array_keys($properties) as $property) {
            if (! is_string($property) || ! preg_match('/^[a-zA-Z0-9_]{1,191}$/', $property)) {
                throw new \InvalidArgumentException('Invalid HubSpot object property.');
            }
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $this->hubspotThrottle();
        $url = "https://api.hubapi.com/crm/v3/objects/$entity".($id !== null ? '/'.$id : '');
        $response = $this->makeHttpClient()->request($id !== null ? 'PATCH' : 'POST', $url, [
            'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
            'json' => ['properties' => $properties], 'http_errors' => false,
        ]);
        if (! in_array($response->getStatusCode(), $id !== null ? [200] : [200, 201], true)) {
            throw $this->apiException($response, 'object write');
        }
        $object = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($object) || ! ctype_digit((string) ($object['id'] ?? ''))) {
            throw new \UnexpectedValueException('Invalid HubSpot object write response.');
        }
        return $object;
    }

    /** Discover custom CRM object schemas so a full backfill can include them. */
    public function listCustomObjectTypes(): array
    {
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $this->hubspotThrottle();
        $response = $this->makeHttpClient()->request('GET', 'https://api.hubapi.com/crm/v3/schemas', [
            'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
            'http_errors' => false,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw $this->apiException($response, 'custom schema lookup');
        }
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($body['results'] ?? null)) throw new \UnexpectedValueException('Invalid HubSpot schemas response.');

        return collect($body['results'])->pluck('name')
            ->filter(fn ($name) => is_string($name) && preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $name))
            ->values()->all();
    }

    private function webhookObjectPropertyNames(string $entity, ClientInterface $client, array $headers): array
    {
        return Cache::remember('hubspot.webhook-properties.'.strtolower($entity), 3600, function () use ($client, $headers, $entity): array {
            $this->hubspotThrottle();
            $response = $client->request('GET', "https://api.hubapi.com/crm/v3/properties/$entity", [
                'headers' => $headers, 'http_errors' => false,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw $this->apiException($response, 'object property lookup');
            }
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($body['results'] ?? null)) throw new \UnexpectedValueException('Invalid HubSpot property catalogue response.');
            return collect($body['results'])->pluck('name')->filter(fn ($name) => is_string($name) && $name !== '')->unique()->values()->all();
        });
    }

    /** Read the cached property keys used by the queued mirror/outbox. */
    public function webhookPropertyNames(string $entity): array
    {
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        return $this->webhookObjectPropertyNames($entity, $this->makeHttpClient(), [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ]);
    }

    private function apiException(\Psr\Http\Message\ResponseInterface $response, string $operation): HubspotApiException
    {
        $header = trim($response->getHeaderLine('Retry-After'));
        $retryAfter = ctype_digit($header)
            ? (int) $header
            : ($header !== '' && strtotime($header) !== false ? max(1, strtotime($header) - time()) : null);

        return new HubspotApiException($response->getStatusCode(), $retryAfter, $operation);
    }

    /** Current associations, including every page. A failed read is never an empty list. */
    public function webhookAssociations(string $from, string $id, string $to): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $from)
            || ! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $to)
            || ! ctype_digit($id) || strlen($id) > 64) {
            throw new \InvalidArgumentException('Invalid CRM association.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $client = $this->makeHttpClient();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $ids = [];
        $after = null;
        $seen = [];
        do {
            $this->hubspotThrottle();
            $response = $client->request('GET', "https://api.hubapi.com/crm/objects/2026-09/$from/$id/associations/$to", [
                'headers' => $headers,
                'query' => array_filter(['limit' => 500, 'after' => $after], fn ($value) => $value !== null),
                'http_errors' => false,
            ]);
            if ($response->getStatusCode() !== 200) throw $this->apiException($response, 'association read');
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if (! isset($body['results']) || ! is_array($body['results'])) throw new \UnexpectedValueException('Invalid CRM associations response.');
            foreach ($body['results'] as $row) {
                $targetId = (string) ($row['toObjectId'] ?? '');
                if (ctype_digit($targetId) && strlen($targetId) <= 64) $ids[] = $targetId;
            }
            $next = $body['paging']['next']['after'] ?? null;
            if ($next !== null && isset($seen[(string) $next])) throw new \UnexpectedValueException('Repeated CRM cursor.');
            if ($next !== null) $seen[(string) $next] = true;
            $after = $next;
        } while ($after !== null);
        return array_values(array_unique($ids));
    }

    /** Read all association IDs plus their type IDs without reducing the remote response to a set. */
    public function webhookAssociationRecords(string $from, string $id, string $to): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $from)
            || ! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $to)
            || ! ctype_digit($id) || strlen($id) > 64) {
            throw new \InvalidArgumentException('Invalid CRM association.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $client = $this->makeHttpClient();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $records = [];
        $after = null;
        $seen = [];
        do {
            $this->hubspotThrottle();
            $response = $client->request('GET', "https://api.hubapi.com/crm/objects/2026-09/$from/$id/associations/$to", [
                'headers' => $headers,
                'query' => array_filter(['limit' => 500, 'after' => $after], fn ($value) => $value !== null),
                'http_errors' => false,
            ]);
            if ($response->getStatusCode() !== 200) throw $this->apiException($response, 'association detail read');
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if (! isset($body['results']) || ! is_array($body['results'])) {
                throw new \UnexpectedValueException('Invalid CRM association detail response.');
            }
            foreach ($body['results'] as $row) {
                $targetId = (string) ($row['toObjectId'] ?? '');
                if (! ctype_digit($targetId) || strlen($targetId) > 64 || ! is_array($row['associationTypes'] ?? null)) {
                    throw new \UnexpectedValueException('HubSpot returned an association without its target or type metadata.');
                }
                foreach ($row['associationTypes'] as $type) {
                    if (! is_array($type) || ! isset($type['typeId'], $type['category'])) {
                        throw new \UnexpectedValueException('HubSpot returned an invalid association type.');
                    }
                    $records[] = [
                        'to_object_id' => $targetId,
                        'association_type_id' => (string) $type['typeId'],
                        'association_category' => (string) $type['category'],
                    ];
                }
            }
            $next = $body['paging']['next']['after'] ?? null;
            if ($next !== null && isset($seen[(string) $next])) throw new \UnexpectedValueException('Repeated CRM cursor.');
            if ($next !== null) $seen[(string) $next] = true;
            $after = $next;
        } while ($after !== null);

        return $records;
    }

    /** Read association labels keyed by category and type ID. */
    public function webhookAssociationLabels(string $from, string $to): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $from)
            || ! preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $to)) {
            throw new \InvalidArgumentException('Invalid CRM association types.');
        }
        $token = (string) config('services.hubspot.key');
        if ($token === '') throw new \RuntimeException('HubSpot credentials are not configured.');
        $this->hubspotThrottle();
        $response = $this->makeHttpClient()->request('GET', "https://api.hubapi.com/crm/associations/2026-09/$from/$to/labels", [
            'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
            'http_errors' => false,
        ]);
        if ($response->getStatusCode() !== 200) throw $this->apiException($response, 'association labels read');
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($body['results'] ?? null)) throw new \UnexpectedValueException('Invalid CRM association labels response.');

        $labels = [];
        foreach ($body['results'] as $row) {
            if (! isset($row['category'], $row['typeId'])) continue;
            $labels[(string) $row['category'].':'.(string) $row['typeId']] = isset($row['label']) && $row['label'] !== ''
                ? (string) $row['label']
                : null;
        }
        return $labels;
    }

    /** Obtener un contacto por ID. */
    public function getContactById($id, bool $includeAllProperties = false)
    {
        $databaseFields = array_fill_keys(\Schema::getColumnListing('users'), true);
        $requiredHubspotFields = [
            'fecha_nac', 'hs_merged_object_ids', 'firstname', 'lastmodifieddate', 'lastname',
            'n000__referido_por__clonado_', 'numero_de_pasaporte', 'servicio_solicitado', 'retirado',
        ];
        $available = $this->webhookPropertyNames('contacts');
        $requested = $includeAllProperties
            ? null
            : array_values(array_intersect(array_unique(array_merge(array_keys($databaseFields), $requiredHubspotFields)), $available));
        $contact = $this->webhookObject('contacts', (string) $id, $requested);
        if ($contact === null) throw new \RuntimeException('Contacto no encontrado en HubSpot.');
        if ($includeAllProperties) return $contact;

        $contact['properties'] = (array) ($contact['properties'] ?? []);

        return $contact;
    }

    /**
     * Obtiene los contactos de una lista de HubSpot usando Lists API v3.
     * La lista puede ser estática o activa: HubSpot resuelve el segmento.
     */
    public function getMarketingListMembers(string $listId): array
    {
        if (!ctype_digit($listId)) {
            throw new \InvalidArgumentException('El ID de la lista de HubSpot debe ser numérico.');
        }

        $contacts = [];
        $after = null;

        try {
            do {
                $this->hubspotThrottle();
                $response = $this->hubspot->apiRequest([
                    'method' => 'GET',
                    'path' => "/crm/v3/lists/{$listId}/memberships/join-order",
                    'qs' => array_filter(['limit' => 500, 'after' => $after]),
                ]);
                $page = json_decode((string) $response->getBody(), true) ?: [];
                $ids = collect($page['results'] ?? [])
                    ->map(fn (array $member) => $member['recordId'] ?? $member['id'] ?? null)
                    ->filter()
                    ->values();

                foreach ($ids->chunk(100) as $chunk) {
                    $this->hubspotThrottle();
                    $batch = $this->hubspot->apiRequest([
                        'method' => 'POST',
                        'path' => '/crm/v3/objects/contacts/batch/read',
                        'body' => [
                            'properties' => ['email', 'firstname', 'lastname', 'phone'],
                            'inputs' => $chunk->map(fn ($id) => ['id' => (string) $id])->all(),
                        ],
                    ]);
                    $contacts = array_merge(
                        $contacts,
                        json_decode((string) $batch->getBody(), true)['results'] ?? []
                    );
                }

                $after = data_get($page, 'paging.next.after');
            } while ($after);
        } catch (RequestException $e) {
            $status = $e->getResponse()?->getStatusCode() ?: 0;
            $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();
            throw new \RuntimeException("HubSpot no permitió importar la lista ({$status}): {$body}", $status, $e);
        }

        return $contacts;
    }

    public function updateContact($hsId, $properties)
    {
        try {
            $this->hubspotThrottle();

            $properties = HubspotContactPropertyNormalizer::normalize($properties);

            $input = new SimplePublicObjectInput([
                'properties' => $properties,
            ]);

            $result = $this->hubspot->crm()->contacts()->basicApi()->update($hsId, $input);
            $this->markOutboundAsSynced('contacts', (string) $hsId);
            return $result;
        } catch (ContactException $e) {
            $statusCode   = $e->getCode();
            $responseBody = $e->getResponseBody();

            \Log::error('Error actualizando contacto en HubSpot', [
                'hs_id' => $hsId,
                'status_code' => $statusCode,
                'response' => $responseBody,
                'properties' => $properties,
            ]);

            throw new HubspotContactUpdateException((string) $hsId, $e);
        }
    }

    public function batchUpdateContactOwners(array $contactIds, string $hubspotOwnerId, int $chunkSize = 100): int
    {
        $contactIds = array_values(array_unique(array_filter(array_map('strval', $contactIds))));
        $updated = 0;

        foreach (array_chunk($contactIds, $chunkSize) as $chunk) {
            $this->hubspotThrottle();

            $input = new ContactBatchInput([
                'inputs' => array_map(
                    fn ($id) => new ContactBatchObjectInput([
                        'id' => $id,
                        'properties' => [
                            'hubspot_owner_id' => $hubspotOwnerId,
                        ],
                    ]),
                    $chunk
                ),
            ]);

            $this->hubspot->crm()->contacts()->batchApi()->update($input);
            $updated += count($chunk);
        }

        return $updated;
    }

    public function getDealById(string $dealId): ?array
    {
        $deal = $this->webhookObject('deals', $dealId);
        if ($deal === null || ($deal['archived'] ?? false)) return null;
        $deal['properties'] = array_filter(
            (array) ($deal['properties'] ?? []),
            fn ($key) => ! str_starts_with((string) $key, 'hs_'),
            ARRAY_FILTER_USE_KEY,
        );

        return $deal;
    }

    public function getDealsByIds(array $dealIds, array $fields): array
    {
        $dealIds = array_values(array_unique(array_map('strval', $dealIds)));
        if ($dealIds === []) {
            return [];
        }
        foreach ($dealIds as $id) {
            if (! ctype_digit($id) || strlen($id) > 64) {
                throw new \InvalidArgumentException('Invalid HubSpot deal ID.');
            }
        }

        $properties = array_values(array_intersect($fields, $this->getDealProperties()));
        $deals = [];
        foreach (array_chunk($dealIds, 100) as $ids) {
            $this->hubspotThrottle();
            try {
                $response = $this->hubspot->apiRequest([
                    'method' => 'POST',
                    'path' => '/crm/v3/objects/deals/batch/read',
                    'body' => [
                        'properties' => $properties,
                        'inputs' => array_map(fn (string $id) => ['id' => $id], $ids),
                    ],
                ]);
            } catch (RequestException $exception) {
                if ($exception->getResponse() === null) {
                    throw $exception;
                }
                throw $this->apiException($exception->getResponse(), 'deal batch read');
            }

            $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['status'] ?? null) !== 'COMPLETE' || ! is_array($body['results'] ?? null)) {
                throw new \UnexpectedValueException('HubSpot deal batch read did not complete.');
            }
            foreach ($body['errors'] ?? [] as $error) {
                if (! in_array($error['category'] ?? '', ['OBJECT_NOT_FOUND', 'NOT_FOUND'], true)) {
                    throw new \UnexpectedValueException('HubSpot reported a deal batch read error.');
                }
            }
            foreach ($body['results'] as $deal) {
                $id = (string) ($deal['id'] ?? '');
                if (! in_array($id, $ids, true) || isset($deals[$id]) || ! is_array($deal['properties'] ?? null)) {
                    throw new \UnexpectedValueException('Invalid HubSpot deal batch result.');
                }
                if (! ($deal['archived'] ?? false)) {
                    $deals[$id] = $deal;
                }
            }
        }

        return array_values($deals);
    }

    public function updateDeals($hsId, $properties)
    {
        $updated = false;
        try {
            // Primer intento
            $this->hubspot->crm()->deals()->basicApi()->update($hsId, [
                'properties' => $properties
            ]);
            $updated = true;
        } catch (DealException $e) {

            // ===========================================================
            // 🔍 CAPTURAR RESPUESTA COMPLETA
            // ===========================================================
            $rawBody = (string) $e->getResponseBody();

            if (property_exists($e, 'response') && $e->response instanceof Response) {
                $rawBody = (string) $e->response->getBody();
            }

            $decoded = json_decode($rawBody, true);
            $statusCode = $e->getCode();

            \Log::error("❌ HubSpot update error ({$statusCode}): " . $rawBody);

            // ===========================================================
            // 🧩 ELIMINAR TODAS LAS PROPIEDADES INVÁLIDAS Y REINTENTAR 1 VEZ
            // ===========================================================
            if (!empty($decoded['message']) && str_contains($decoded['message'], 'Property values were not valid')) {

                // Detecta TODAS las propiedades conflictivas en una sola pasada
                preg_match_all('/"([a-zA-Z0-9_]+)" was not one of the allowed options/', $decoded['message'], $matches);
                $invalidProps = array_unique($matches[1] ?? []);

                if (!empty($invalidProps)) {
                    foreach ($invalidProps as $prop) {
                        unset($properties[$prop]);
                    }

                    \Log::warning("⚠️ Removed invalid HubSpot properties: " . implode(', ', $invalidProps));

                    // Solo un segundo intento
                    try {
                        $this->hubspot->crm()->deals()->basicApi()->update($hsId, [
                            'properties' => $properties
                        ]);
                        $updated = true;
                        \Log::info("✅ HubSpot update successful after cleaning invalid properties.");
                    } catch (DealException $retryException) {
                        $retryRaw = (string) $retryException->getResponseBody();
                        if (property_exists($retryException, 'response') && $retryException->response instanceof Response) {
                            $retryRaw = (string) $retryException->response->getBody();
                        }
                        \Log::error("❌ HubSpot retry failed: " . $retryRaw);
                    }
                }
            }
        }

        if ($updated) $this->markOutboundAsSynced('deals', (string) $hsId);
    }

    private function markOutboundAsSynced(string $objectType, string $externalId): void
    {
        if (! config('crm_sync.hubspot.outbound_enabled') || ! ctype_digit($externalId)) return;

        $entityIds = match ($objectType) {
            'contacts' => [
                'client' => User::query()->where('hs_id', $externalId)->pluck('id')->all(),
                'lead' => \App\Models\Lead::query()->where('hubspot_id', $externalId)->pluck('id')->all(),
            ],
            'deals' => ['deal' => Negocio::query()->withoutGlobalScope(\App\Models\Scopes\BlockedClientRecordScope::class)
                ->where('hubspot_id', $externalId)->pluck('id')->all()],
            default => [],
        };

        foreach ($entityIds as $entityType => $ids) {
            if ($ids === []) continue;
            \App\Models\IntegrationOutbox::query()->where('provider', 'hubspot')
                ->where('entity_type', $entityType)->whereIn('entity_id', $ids)
                ->whereIn('status', ['pending', 'processing'])
                ->update(['status' => 'sent', 'processed_at' => now(), 'last_error' => null]);
        }
    }

    public function getDealProperties(): array
    {
        return $this->webhookObjectPropertyNames(
            'deals',
            $this->makeHttpClient(),
            ['Authorization' => 'Bearer '.config('services.hubspot.key'), 'Accept' => 'application/json'],
        );
    }

    public function getDealIdsByContactId(string $contactId): array
    {
        try {
            $this->hubspotThrottle();

            $associations = $this->hubspot->crm()->associations()->batchApi()->read(
                'contacts',
                'deals',
                new BatchInputPublicObjectId([
                    'inputs' => [
                        ['id' => $contactId],
                    ],
                ])
            );

            $dealIds = [];
            foreach ($associations->getResults() as $association) {
                foreach ($association->getTo() as $toItem) {
                    $dealIds[] = (string) $toItem->getId();
                }
            }

            return array_values(array_unique($dealIds));
        } catch (\Exception $e) {
            throw new \Exception('Error al obtener IDs de negocios asociados al contacto: ' . $e->getMessage());
        }
    }

    public function clientRetirement(string $contactId): array
    {
        $contact = $this->hubspot->crm()->contacts()->basicApi()->getById($contactId, ['retirado']);
        $ids = $this->getDealIdsByContactId($contactId);
        $deals = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $response = $this->hubspot->crm()->deals()->batchApi()->read(new BatchReadInputSimplePublicObjectId([
                'properties' => ['el_cliente_se_encuentra_retirado', 'motivo_del_retiro'],
                'inputs' => array_map(fn ($id) => ['id' => $id], $chunk),
            ]));
            foreach ($response->getResults() as $deal) {
                $deals[] = ['id' => $deal->getId(), 'properties' => $deal->getProperties()];
            }
        }

        return ['contact' => ['id' => $contactId, 'properties' => $contact->getProperties()], 'deals' => $deals];
    }

    public function retirementPage(string $objectType, ?string $after = null): array
    {
        $isDeal = $objectType === 'deals';
        $property = $isDeal ? 'el_cliente_se_encuentra_retirado' : 'retirado';
        $filter = ['propertyName' => $property, 'operator' => $isDeal ? 'EQ' : 'HAS_PROPERTY'];
        if ($isDeal) {
            $filter['value'] = 'true';
        }
        $body = ['limit' => 100, 'properties' => [$property, ...($isDeal ? ['motivo_del_retiro'] : [])],
            'filterGroups' => [['filters' => [$filter]]]];
        if ($after !== null) {
            $body['after'] = $after;
        }
        $response = $this->hubspot->apiRequest(['method' => 'POST',
            'path' => '/crm/v3/objects/'.$objectType.'/search', 'body' => $body]);
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data['results'] ?? null)) {
            throw new \RuntimeException('HubSpot no devolvió una página válida de retiros.');
        }
        foreach ($data['results'] as &$record) {
            $record['contact_ids'] = $isDeal ? [] : [(string) $record['id']];
            if ($isDeal) {
                $associations = $this->hubspot->crm()->associations()->batchApi()->read('deals', 'contacts',
                    new BatchInputPublicObjectId(['inputs' => [['id' => (string) $record['id']]]]));
                foreach ($associations->getResults() as $association) {
                    foreach ($association->getTo() as $to) {
                        $record['contact_ids'][] = (string) $to->getId();
                    }
                }
            }
        }
        unset($record);

        return $data;
    }

    public function updateDealOwnersByContactId(string $contactId, string $hubspotOwnerId): int
    {
        $dealIds = $this->getDealIdsByContactId($contactId);

        if (empty($dealIds)) {
            return 0;
        }

        return $this->batchUpdateDealOwners($dealIds, $hubspotOwnerId);
    }

    public function getDealIdsByContactIds(array $contactIds, int $chunkSize = 100): array
    {
        $contactIds = array_values(array_unique(array_filter(array_map('strval', $contactIds))));
        $dealIds = [];

        foreach (array_chunk($contactIds, $chunkSize) as $chunk) {
            $associations = $this->hubspot->crm()->associations()->batchApi()->read(
                'contacts',
                'deals',
                new BatchInputPublicObjectId([
                    'inputs' => array_map(fn ($id) => ['id' => $id], $chunk),
                ])
            );

            foreach ($associations->getResults() as $association) {
                foreach ($association->getTo() as $toItem) {
                    $dealIds[] = (string) $toItem->getId();
                }
            }
        }

        return array_values(array_unique($dealIds));
    }

    public function batchUpdateDealOwners(array $dealIds, string $hubspotOwnerId, int $chunkSize = 100): int
    {
        $dealIds = array_values(array_unique(array_filter(array_map('strval', $dealIds))));
        $updated = 0;

        foreach (array_chunk($dealIds, $chunkSize) as $chunk) {
            $this->hubspotThrottle();

            $input = new DealBatchInput([
                'inputs' => array_map(
                    fn ($id) => new DealBatchObjectInput([
                        'id' => $id,
                        'properties' => [
                            'hubspot_owner_id' => $hubspotOwnerId,
                        ],
                    ]),
                    $chunk
                ),
            ]);

            $this->hubspot->crm()->deals()->batchApi()->update($input);
            $updated += count($chunk);
        }

        return $updated;
    }

    public function getDealsByContactId(string $contactId, bool $includeSystemProperties = false): array
    {
        try {
            // 1. Obtener todas las propiedades de "deals"
            $properties = $this->getDealProperties();

            // 2. Obtener las asociaciones (contact -> deals)
            $associations = $this->hubspot->crm()->associations()->batchApi()->read(
                'contacts', // objeto origen
                'deals',    // objeto destino
                new BatchInputPublicObjectId([
                    'inputs' => [
                        ['id' => $contactId],
                    ],
                ])
            );

            // 3. Extraer todos los IDs de 'deals' asociados a este contacto
            $dealIds = [];
            foreach ($associations->getResults() as $association) {
                $toArray = $association->getTo();
                foreach ($toArray as $toItem) {
                    $dealIds[] = $toItem->getId();
                }
            }

            if (empty($dealIds)) {
                // No hay negocios asociados
                return [];
            }

            // HubSpot batch endpoints accept up to 100 records per request.
            $deals = [];

            foreach (array_chunk($dealIds, 100) as $dealIdChunk) {
                $batchRequest = new BatchReadInputSimplePublicObjectId([
                    'properties' => $properties,
                    'inputs' => array_map(fn ($dealId) => ['id' => $dealId], $dealIdChunk),
                ]);

                $dealsResponse = $this->hubspot->crm()->deals()->batchApi()->read($batchRequest);
                foreach ($dealsResponse->getResults() as $deal) {
                    $allProperties = $deal->getProperties();
                    $filteredProperties = $includeSystemProperties
                        ? $allProperties
                        : array_filter(
                            $allProperties,
                            fn ($key) => strpos($key, 'hs_') !== 0,
                            ARRAY_FILTER_USE_KEY
                        );

                    $deals[] = [
                        'id' => $deal->getId(),
                        'updatedAt' => $deal->getUpdatedAt()?->format('Y-m-d\TH:i:s.vP'),
                        'properties' => $filteredProperties,
                    ];
                }
            }

            return $deals;

        } catch (\Exception $e) {
            throw new \Exception('Error al obtener los negocios asociados al contacto: ' . $e->getMessage());
        }
    }

    public function getDealStagesByPipeline(string $pipelineId): array
    {
        try {
            // Obtener el pipeline con sus etapas
            $pipeline = $this->hubspot->crm()->pipelines()->pipelinesApi()->getById('deals', $pipelineId);

            // Extraer las etapas (dealstages) del pipeline
            $stages = $pipeline->getStages();

            // Retornar un arreglo con los IDs y nombres de las etapas
            return array_map(function ($stage) {
                return [
                    'id' => $stage->getId(),
                    'name' => $stage->getLabel(),
                ];
            }, $stages);
        } catch (\Exception $e) {
            throw new \Exception('Error al obtener las etapas del pipeline: ' . $e->getMessage());
        }
    }

    public function getEngagementsByContactId(string $contactId): array
    {
        try {
            // 1. Obtener los IDs de engagement asociados al contacto (API v3 de Associations)
            $associations = $this->hubspot->crm()->associations()->batchApi()->read(
                'contacts',
                'engagements',
                new \HubSpot\Client\Crm\Associations\Model\BatchInputPublicObjectId([
                    'inputs' => [
                        ['id' => $contactId],
                    ],
                ])
            );

            // Extraemos los IDs de los engagements
            $engagementIds = [];
            foreach ($associations->getResults() as $association) {
                foreach ($association->getTo() as $toItem) {
                    $engagementIds[] = $toItem->getId();
                }
            }

            if (empty($engagementIds)) {
                // No hay engagements => No habrá adjuntos
                return [];
            }

            // 2. Cliente Legacy (v1) con Guzzle para leer los engagements
            $legacyClient = $this->makeHttpClient([
                'base_uri' => 'https://api.hubapi.com',
            ]);
            $token = config('services.hubspot.key');

            // 3. Cliente v3 de archivos (File Manager)
            $filesClient = $this->makeHubspotClient();

            // Array para almacenar todas las URLs (v3)
            $fileUrls = [];

            // 4. Recorrer los engagements y obtener los adjuntos
            foreach ($engagementIds as $engagementId) {
                // Llamada a /engagements/v1/engagements/{engagementId}
                $resp = $legacyClient->request('GET', "/engagements/v1/engagements/{$engagementId}", [
                    'headers' => [
                        'Authorization' => "Bearer {$token}",
                        'Content-Type'  => 'application/json',
                    ],
                ]);
                $engagement = json_decode($resp->getBody(), true);

                if (!empty($engagement['attachments'])) {
                    foreach ($engagement['attachments'] as $attach) {
                        // 4.a) Verificamos si hay un fileId en el adjunto
                        if (!empty($attach['id'])) {

                            try {
                                // 5. Obtener detalles del archivo por ID (v3)
                                $apiResponse = $filesClient->files()->filesApi()->getById($attach['id']);
                                // 5.a) Revisamos si existe url (p.ej. "https://...pdf")
                                if (
                                    // Verifica que sea público
                                    in_array($apiResponse->getAccess(), ['PUBLIC_INDEXABLE', 'PUBLIC_NOT_INDEXABLE'], true)
                                    // ... y que tenga una URL
                                    && !empty($apiResponse->getUrl())
                                ) {
                                    $fileUrls[] = $apiResponse->getUrl();
                                }
                            } catch (FilesApiException $ex) {
                                // Si el archivo está hidden o no tienes permisos, atrapará la excepción
                                // Puedes ignorar o loguear el error.
                            }
                        }
                    }
                }
            }

            // 6. Devolvemos el array con URLs
            return $fileUrls;

        } catch (RequestException $e) {
            throw new \Exception(
                "Error al obtener engagements/attachments: " . $e->getMessage()
            );
        } catch (\Exception $e) {
            throw new \Exception(
                "Error general al obtener enlaces de archivos: " . $e->getMessage()
            );
        }
    }

    private function extractFileIdFromFormIntegrationsUrl(string $url): ?string
    {
        // Ejemplo de URL:
        // https://api-na1.hubspot.com/form-integrations/v1/uploaded-files/signed-url-redirect/184376969047?portalId=20053496&sign=...
        //
        // Usamos una expresión regular para capturar el número
        $pattern = '#signed-url-redirect/(\d+)#';

        if (preg_match($pattern, $url, $matches)) {
            // $matches[1] contendrá la parte capturada (\d+)
            return $matches[1];
        }

        return null;
    }

    public function getFileUrlFromFormIntegrations(string $rawUrl): ?string
    {
        // 1. Extraer el ID del archivo desde la URL
        $fileId = $this->extractFileIdFromFormIntegrationsUrl($rawUrl);
        if (empty($fileId)) {
            // No se obtuvo un ID => no podemos procesar
            return null;
        }

        try {
            // 2. Obtener detalles actuales del archivo
            $fileDetails = $this->hubspot
                ->files()
                ->filesApi()
                ->getById($fileId);

            // 3. Si el archivo es PRIVATE, lo hacemos público
            if ($fileDetails->getAccess() === 'PRIVATE') {
                // Crea el FileUpdateInput según la doc de HubSpot
                // puedes añadir otros campos si lo necesitas
                $fileUpdateInput = new FileUpdateInput([
                    'access'             => 'PUBLIC_NOT_INDEXABLE',
                ]);

                // Llamamos a updateProperties para cambiarlo a público
                $updatedFile = $this->hubspot
                    ->files()
                    ->filesApi()
                    ->updateProperties($fileId, $fileUpdateInput);

                // $updatedFile ahora debería tener access = PUBLIC_...
                $fileDetails = $updatedFile;
            }

            // 4. Verificamos si el archivo es público y tiene URL
            if (
                in_array($fileDetails->getAccess(), ['PUBLIC_INDEXABLE', 'PUBLIC_NOT_INDEXABLE'], true)
                && !empty($fileDetails->getUrl())
            ) {
                // Devolvemos la URL pública del archivo
                return $fileDetails->getUrl();
            }

            // Si sigue siendo privado o no hay URL, devolvemos null
            return null;

        } catch (FilesApiException $ex) {
            // El archivo podría ser privado y no tener permisos,
            // o no existir. Manejar según tu criterio.
            return null;
        } catch (RequestException $ex) {
            // Error de red / Guzzle
            return null;
        } catch (\Exception $ex) {
            // Cualquier otro error genérico
            return null;
        }
    }

    /**
     * Retorna un array con URLs de los archivos que se encuentran
     * en propiedades del contacto (no en Engagements).
     *
     * @param  string $contactId       El ID del contacto en HubSpot
     * @param  array  $fileProperties  Lista de propiedades que podrían contener archivos
     * @return array                   Array de URLs de archivos disponibles
     */
    public function getContactFileFields(string $contactId): array
    {
        try {
            // 1. Preparar el token y el cliente de HubSpot (o bien reusar $this->hubspot)
            $hubspot  = $this->makeHubspotClient();

            // 2. Obtener el contacto con las propiedades que nos interesan
            //    - Si tienes propiedades: ['mi_archivo_cv', 'foto_del_contacto', ...]
            //      pásalas en el segundo parámetro de getById con implode()
            //    - Ejemplo: "mi_archivo_cv,foto_del_contacto"

            $fileProperties = ["pasaporte__documento_", "partida_de_nacimiento_simple__", "documentos_adicionales"];
            $propertiesToRequest = implode(',', $fileProperties);

            //    - OJO: Usa basicApi()->getById(...) de la CRM v3
            //      https://developers.hubspot.com/docs/api/crm/contacts
            $contactResponse = $hubspot
                ->crm()
                ->contacts()
                ->basicApi()
                ->getById(
                    $contactId,
                    $propertiesToRequest
                );

            // 3. Extraer las propiedades y sus valores
            $properties = $contactResponse->getProperties(); // array asociativo: ['mi_archivo_cv' => '...', ...]

            // 4. Array donde guardaremos las URLs finales
            $fileUrls = [];

            // 5. Recorremos cada propiedad "de archivo" para ver si hay contenido
            foreach ($fileProperties as $propName) {
                if (!empty($properties[$propName])) {
                    $propValue = $properties[$propName];

                    // CASO A: El valor es un ID numérico (ej. "123456")
                    if (is_numeric($propValue)) {
                        $this->tryAddFileUrl($fileUrls, $propValue, $hubspot);

                    // CASO B: El valor es una URL directa
                    } elseif (filter_var($propValue, FILTER_VALIDATE_URL)) {
                        $fileUrls[] = $propValue;

                    // CASO C: El valor podría ser un JSON con varios IDs/URLs (por ejemplo, multi-file property)
                    } elseif ($this->isJson($propValue)) {
                        $decoded = json_decode($propValue, true);
                        if (is_array($decoded)) {
                            foreach ($decoded as $item) {
                                // Si es un ID, llamamos a la Files API
                                if (is_numeric($item)) {
                                    $this->tryAddFileUrl($fileUrls, $item, $hubspot);

                                // Si es una URL, la agregamos tal cual
                                } elseif (filter_var($item, FILTER_VALIDATE_URL)) {
                                    $fileUrls[] = $item;
                                }
                            }
                        }
                    }
                }
            }

            return $fileUrls;

        } catch (ContactException $e) {
            throw new \Exception("Error al obtener contacto (ContactException): " . $e->getMessage());
        } catch (FilesApiException $e) {
            throw new \Exception("Error al obtener archivos (FilesApiException): " . $e->getMessage());
        } catch (\Exception $e) {
            throw new \Exception("Error general al obtener archivos de las propiedades: " . $e->getMessage());
        }
    }

    /**
     * Intenta obtener la URL pública de un archivo mediante la Files API v3,
     * y si está disponible (pública), la agrega al array $fileUrls.
     *
     * @param  array     &$fileUrls  Referencia al array de URLs
     * @param  string    $fileId     ID del archivo en HubSpot
     * @param  \HubSpot\HubSpot $hubspot Instancia del HubSpot client
     */
    private function tryAddFileUrl(array &$fileUrls, string $fileId, $hubspot)
    {
        try {
            $fileDetails = $hubspot->files()->filesApi()->getById($fileId);

            // Filtra sólo los que tengan 'access' público
            if (
                in_array($fileDetails->getAccess(), ['PUBLIC_INDEXABLE', 'PUBLIC_NOT_INDEXABLE'], true)
                && !empty($fileDetails->getUrl())
            ) {
                $fileUrls[] = $fileDetails->getUrl();
            }
        } catch (FilesApiException $ex) {
            // Si el archivo es privado o no existe, ignorar o loguear
            // Log::warning("No se pudo obtener el archivo con ID {$fileId}: " . $ex->getMessage());
        }
    }

    /**
     * Verifica rápidamente si un string es JSON válido.
     */
    private function isJson($string): bool
    {
        if (!is_string($string)) {
            return false;
        }
        json_decode($string);
        return (json_last_error() === JSON_ERROR_NONE);
    }

    private function hubspotThrottle(?float $endpointLimitPerSecond = null): void
    {
        $configured = (int) config('services.hubspot.tasks_throttle_ms', 250);
        $outboundRate = (int) config('crm_sync.hubspot.request_rate_per_second', 4);
        $effectiveRate = max(0.1, (float) $outboundRate);
        $hubspotBurstRate = (float) Cache::get('hubspot.rate-limit.half-burst-rps', 0);
        if ($hubspotBurstRate > 0) {
            $effectiveRate = min($effectiveRate, $hubspotBurstRate);
        }
        if ($endpointLimitPerSecond !== null && $endpointLimitPerSecond > 0) {
            $effectiveRate = min($effectiveRate, $endpointLimitPerSecond);
        }
        $milliseconds = max($configured, (int) ceil(1000 / $effectiveRate));
        $lockSeconds = max(10, (int) ceil($milliseconds / 1000) + 5);
        $dailyBudget = max(0, (int) config('crm_sync.hubspot.daily_request_budget', 10000));
        $timezone = $this->hubspotDailyTimezone();
        $now = now($timezone);
        $resetAt = $now->copy()->startOfDay()->addDay();
        $secondsUntilReset = max(1, $resetAt->getTimestamp() - $now->getTimestamp() + 1);
        $dateKey = $now->format('Ymd');
        $dailyKey = 'hubspot.daily-request-budget.'.$dateKey;
        $dailyLimitKey = 'hubspot.rate-limit.daily-limit.'.$dateKey;
        $dailyRemainingKey = 'hubspot.rate-limit.daily-remaining.'.$dateKey;
        if ($milliseconds <= 0 && $dailyBudget <= 0 && ! Cache::has($dailyLimitKey)) return;

        // One shared lock spaces requests from all PHP workers on this app.
        // Keep the lock across the wait so concurrent workers cannot burst together.
        \App\Support\CosPageTiming::external('hubspot_throttle', 'HubSpot: límite global de solicitudes', function () use ($milliseconds, $lockSeconds, $dailyBudget, $dailyKey, $dailyLimitKey, $dailyRemainingKey, $secondsUntilReset): void {
            Cache::lock('hubspot.global-request-throttle', $lockSeconds)->block($lockSeconds, function () use ($milliseconds, $dailyBudget, $dailyKey, $dailyLimitKey, $dailyRemainingKey, $secondsUntilReset): void {
                $actualDailyLimit = (int) Cache::get($dailyLimitKey, 0);
                $actualDailyRemaining = Cache::get($dailyRemainingKey);
                if ($actualDailyLimit > 0 && $actualDailyRemaining !== null
                    && (int) $actualDailyRemaining <= (int) floor($actualDailyLimit / 2)) {
                    throw new \App\Exceptions\HubspotDailyBudgetExceeded($secondsUntilReset);
                }
                if ($dailyBudget > 0) {
                    Cache::add($dailyKey, 0, $secondsUntilReset);
                    if ((int) Cache::get($dailyKey, 0) >= $dailyBudget) {
                        throw new \App\Exceptions\HubspotDailyBudgetExceeded($secondsUntilReset);
                    }
                }

                $key = 'hubspot.global-request-throttle.last_at';
                $lastAt = (int) Cache::get($key, 0);
                $currentMilliseconds = (int) floor(microtime(true) * 1000);
                $wait = $milliseconds - ($currentMilliseconds - $lastAt);
                if ($lastAt > 0 && $wait > 0) usleep($wait * 1000);
                Cache::put($key, (int) floor(microtime(true) * 1000), 10);
                if ($dailyBudget > 0) Cache::increment($dailyKey);
            });
        });
    }

    private function captureHubspotRateLimits(ResponseInterface $response): void
    {
        $maximum = (int) $response->getHeaderLine('X-HubSpot-RateLimit-Max');
        $intervalMilliseconds = (int) $response->getHeaderLine('X-HubSpot-RateLimit-Interval-Milliseconds');
        if ($maximum > 0 && $intervalMilliseconds > 0) {
            $halfLimitPerSecond = ($maximum * 0.5) / ($intervalMilliseconds / 1000);
            Cache::put('hubspot.rate-limit.half-burst-rps', $halfLimitPerSecond, 86400);
        }

        $dailyLimit = (int) $response->getHeaderLine('X-HubSpot-RateLimit-Daily');
        $dailyRemaining = $response->getHeaderLine('X-HubSpot-RateLimit-Daily-Remaining');
        if ($dailyLimit <= 0 || $dailyRemaining === '' || ! is_numeric($dailyRemaining)) {
            return;
        }

        $timezone = $this->hubspotDailyTimezone();
        $now = now($timezone);
        $resetAt = $now->copy()->startOfDay()->addDay();
        $ttl = max(1, $resetAt->getTimestamp() - $now->getTimestamp() + 1);
        $dateKey = $now->format('Ymd');
        $limitKey = 'hubspot.rate-limit.daily-limit.'.$dateKey;
        $remainingKey = 'hubspot.rate-limit.daily-remaining.'.$dateKey;
        $previousRemaining = Cache::get($remainingKey);

        Cache::put($limitKey, $dailyLimit, $ttl);
        Cache::put(
            $remainingKey,
            $previousRemaining === null ? (int) $dailyRemaining : min((int) $previousRemaining, (int) $dailyRemaining),
            $ttl,
        );
    }

    private function hubspotDailyTimezone(): string
    {
        $timezone = (string) config('crm_sync.hubspot.daily_reset_timezone', config('app.timezone', 'UTC'));

        try {
            new \DateTimeZone($timezone);
            return $timezone;
        } catch (\Throwable) {
            return (string) config('app.timezone', 'UTC');
        }
    }

    /**
     * Buscar un contacto por número de pasaporte.
     */
    public function searchContactByPassport($passportNumber)
    {
        try {
            $this->hubspotThrottle(2.5);
            $filter = new \HubSpot\Client\Crm\Contacts\Model\Filter();
            $filter
                ->setOperator('EQ')
                ->setPropertyName('numero_de_pasaporte')
                ->setValue($passportNumber);

            $filterGroup = new \HubSpot\Client\Crm\Contacts\Model\FilterGroup();
            $filterGroup->setFilters([$filter]);

            $searchRequest = new \HubSpot\Client\Crm\Contacts\Model\PublicObjectSearchRequest();
            $searchRequest->setFilterGroups([$filterGroup]);
            // Asegúrate de incluir todas las propiedades que necesitas
            $searchRequest->setProperties(['email', 'firstname', 'lastname', 'numero_de_pasaporte']);
            $searchRequest->setLimit(1);

            $contactsPage = $this->hubspot->crm()->contacts()->searchApi()->doSearch($searchRequest);

            if (count($contactsPage->getResults()) > 0) {
                $contact = $contactsPage->getResults()[0];
                $properties = $contact->getProperties();

                return [
                    'id' => $contact->getId(),
                    'properties' => [
                        'email' => $properties['email'] ?? null,
                        'firstname' => $properties['firstname'] ?? null,
                        'lastname' => $properties['lastname'] ?? null,
                        'numero_de_pasaporte' => $properties['numero_de_pasaporte'] ?? null
                    ]
                ];
            }

            return null;
        } catch (ContactException $e) {
            throw new \Exception('Error al buscar el contacto por pasaporte en HubSpot: ' . $e->getMessage());
        }
    }

    public function createDealInHubspotFromTL(array $teamleaderDeal, string $hsContactId, array $camposRelacionados): ?array
    {
        try {
            $dealProperties = [];

            // Nombre del trato
            $dealProperties['dealname'] = $teamleaderDeal['title'] ?? 'Sin título';

            // Monto del proyecto
            if (isset($teamleaderDeal['budget']['amount'])) {
                $dealProperties['amount'] = $teamleaderDeal['budget']['amount'];
            }

            // Fecha de creación
            if (isset($teamleaderDeal['starts_on'])) {
                $dealProperties['createdate'] = (new \DateTime($teamleaderDeal['starts_on']))->format(\DateTime::ATOM);
            }

            // Mapear campos personalizados de TL a HS
            if (isset($teamleaderDeal['custom_fields'])) {
                foreach ($teamleaderDeal['custom_fields'] as $customField) {
                    $tlFieldId = $customField['definition']['id'] ?? null;
                    $value = $customField['value'] ?? null;

                    if ($tlFieldId && $value) {
                        $hsField = array_search($tlFieldId, $camposRelacionados, true);
                        if ($hsField) {
                            $dealProperties[$hsField] = $value;
                        }
                    }
                }
            }

            // Crear el trato (deal) en HubSpot
            $response = $this->hubspot->crm()->deals()->basicApi()->create([
                'properties' => $dealProperties
            ]);

            $dealId = $response->getId();

            // Asociar el nuevo trato con el contacto
            $this->hubspot->crm()->associations()->basicApi()->create(
                'deals',
                $dealId,
                'contacts',
                $hsContactId,
                [
                    'associationTypeId' => 3 // Contact to deal association
                ]
            );

            return [
                'id' => $dealId,
                'properties' => $dealProperties
            ];
        } catch (\Exception $e) {
            throw new \Exception('Error al crear el trato en HubSpot desde Teamleader: ' . $e->getMessage());
        }
    }

    public function getContactByIdPromise($contactId)
    {
        return Promise\Create::promiseFor($this->getContactById($contactId));
    }

    public function getEngagementsByContactIdPromise($contactId)
    {
        return Promise\Create::promiseFor($this->getEngagementsByContactId($contactId));
    }

    public function getDealsByContactIdPromise($contactId)
    {
        return Promise\Create::promiseFor($this->getDealsByContactId($contactId));
    }

    public function getContactFileFieldsPromise($contactId)
    {
        return Promise\Create::promiseFor($this->getContactFileFields($contactId));
    }
}
