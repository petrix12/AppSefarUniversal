<?php

namespace App\Support;

/**
 * Verified, non-client operational context derived from the role permissions
 * declared in RoleSeeder. Keep this content descriptive; it does not grant access.
 */
class TreenaRoleKnowledge
{
    public static function internalRoleNames(): array
    {
        return [
            'Admin', 'Administrador', 'Analista', 'ATC',
            'Coord. de Nacionalidad y Genealogía', 'Documentalista',
            'Genealogista', 'Produccion', 'Ventas',
        ];
    }

    public static function entries(): array
    {
        $common = [
            [
                'key' => 'working-guidance',
                'title' => 'Guía común de trabajo en App Sefar Universal',
                'content' => 'Para ubicar una función, parte del menú y título visibles de la pantalla actual; el perfil puede mostrar un cargo/área vinculados al organigrama, pero ese dato no concede permisos. Si la pantalla no coincide con el módulo que buscas, consulta el menú por nombre y confirma que estás en la cuenta correcta. Treena no ejecuta cambios por ti: revisa los datos y usa las acciones de la interfaz que ya tengas habilitadas.',
            ],
            [
                'key' => 'tasks-and-kanban',
                'title' => 'Tareas y tableros: lectura de estados',
                'content' => 'En Mis tareas puedes filtrar por abiertas, pendientes, en progreso, completadas, canceladas, fecha y búsqueda; la vista abierta agrupa pending e in_progress y las tareas se consultan por usuario asignado. Los tableros Kanban son una vista aparte: una tarjeta asignada no equivale por sí sola a una tarea completada. Para seguir un trabajo, revisa responsable, estado, fecha límite y actividad; no marques completado sin confirmación del resultado.',
            ],
            [
                'key' => 'crm-leads-activities',
                'title' => 'CRM: seguimiento de leads y actividades',
                'content' => 'El listado de leads permite filtrar texto, estado, etapa, responsable (míos, sin asignar o persona), origen y seguimiento vencido, de hoy, próximo o sin seguimiento. La ficha muestra actividades con fecha, siguiente seguimiento y presupuestos relacionados. Una siguiente acción útil es registrar la actividad y fecha de seguimiento acordadas en la ficha; no inventes interés, resultado, etapa, responsable ni datos de contacto.',
            ],
            [
                'key' => 'crm-quotes-payments',
                'title' => 'CRM: presupuestos, importes y pagos',
                'content' => 'Los presupuestos se consultan desde la sección CRM y pueden vincularse a lead o cliente; la moneda admitida por el flujo de presupuesto de la app es EUR, USD o GBP. La ficha puede mostrar estado, perfil, servicio y órdenes de pago. Si ya hay un pago iniciado, la app conserva las condiciones e importe del presupuesto. Para responder cómo seguir, identifica el estado visible y la próxima acción disponible; no sumes órdenes pagadas repetidas ni conviertas monedas sin indicar importe, moneda y fuente mostrados.',
            ],
            [
                'key' => 'integrations-and-record-sources',
                'title' => 'Integraciones y origen de registros',
                'content' => 'La aplicación integra datos y procesos con HubSpot, Monday y Teamleader, y tiene pantallas CRM propias. Antes de combinar registros, verifica sistema de origen, identificador externo, cliente, moneda y fecha que muestra la ficha; el mismo negocio o importe sincronizado entre sistemas no debe contarse dos veces. Si no puedes establecer el origen o la correspondencia desde la pantalla, presenta los registros por separado y pide verificación.',
            ],
            [
                'key' => 'library-and-campaigns',
                'title' => 'Biblioteca, materiales y campañas',
                'content' => 'La Biblioteca permite buscar material por sus datos bibliográficos y enlace; comprueba título, formato, fuente y enlace antes de compartirlo. Las campañas de marketing se guardan como borrador o programadas y su estado de envío se consulta en la ficha; guardar un borrador no significa que se haya enviado. Si te piden material, busca en Biblioteca y devuelve el enlace visible; si preguntan por una campaña, confirma su estado y fecha antes de afirmar que salió.',
            ],
        ];

        $internal = [
            'Admin' => [
                ['key' => 'role-scope', 'title' => 'Guía de trabajo para Admin', 'content' => 'Si necesitas gestionar una cuenta, localiza al usuario y confirma sus roles actuales antes de proponer un cambio. Para tareas, CRM o materiales, usa las guías comunes y describe primero el siguiente paso que permite la pantalla. No supongas facultades administrativas por el nombre Admin: las acciones dependen de permisos efectivos visibles.'],
            ],
            'Administrador' => [
                [
                    'key' => 'role-scope',
                    'title' => 'App Sefar Universal: alcance administrativo',
                    'content' => 'En la aplicación, el rol Administrador tiene permisos administrativos y puede gestionar usuarios, roles, permisos y países. También comparte permisos operativos con otros roles. La presencia de una función en este resumen no sustituye la autorización de cada pantalla: consulta la interfaz y los permisos efectivos antes de indicar que una acción está disponible. No compartas credenciales ni datos personales en respuestas.',
                ],
            ],
            'Analista' => [
                ['key' => 'role-scope', 'title' => 'Guía de trabajo para Analista', 'content' => 'Para analizar un lead, presupuesto o tarea, resume estado, responsable, fechas y actividad reciente que muestre la ficha. En comparaciones, conserva el sistema de origen y la moneda; separa importes sin equivalencia verificada. Sugiere una acción de seguimiento basada en los datos visibles y confirma antes de cambiar etapas o registrar un resultado.'],
            ],
            'ATC' => [
                ['key' => 'role-scope', 'title' => 'Guía de trabajo para ATC', 'content' => 'La estructura organizativa de la app ubica cargos ATC en Ventas y Atención al Cliente. Para una consulta de atención, empieza por el registro y las actividades visibles; resume lo confirmado, identifica si hay un seguimiento pendiente y su fecha. No marques un contacto como atendido ni prometas un plazo si la conversación o el registro no lo confirma. Las acciones disponibles dependen de los permisos efectivos.'],
            ],
            'Coord. de Nacionalidad y Genealogía' => [
                ['key' => 'role-scope', 'title' => 'Funciones verificadas de coordinación', 'content' => 'El código de la aplicación reconoce Coord. de Nacionalidad y Genealogía en el flujo de sugerencias estratégicas y en listados de ventas. El acceso a sugerencias de este rol está acotado a registros propios en el controlador consultado; en listados comerciales también se aplican comprobaciones de pertenencia. Para documentos y casos concretos, confirma siempre el alcance visible y las reglas del controlador.'],
            ],
            'Genealogista' => [
                [
                    'key' => 'genealogy-workspace',
                    'title' => 'App Sefar Universal: trabajo genealógico',
                    'content' => 'El rol Genealogista cuenta con funciones de clientes de genealogía, consultas ONIDEX, parentescos, lados familiares, conexiones y familias. También dispone de funciones de documentos, bibliotecas, libros y misceláneos según los permisos registrados por la aplicación. Para expedientes concretos, usa únicamente los datos visibles y autorizados en la pantalla actual; no completes vacíos con supuestos.',
                ],
            ],
            'Documentalista' => [
                [
                    'key' => 'document-management',
                    'title' => 'App Sefar Universal: gestión documental',
                    'content' => 'El rol Documentalista dispone de funciones de documentos, bibliotecas, libros y misceláneos según los permisos registrados por la aplicación. Puede trabajar con archivos a través de las pantallas habilitadas. La revisión o aprobación de un documento debe seguir el estado y las indicaciones que muestra el sistema; este resumen no define criterios documentales ni plazos.',
                ],
            ],
            'Produccion' => [
                [
                    'key' => 'production-workspace',
                    'title' => 'App Sefar Universal: funciones de producción',
                    'content' => 'El rol Produccion dispone de funciones de administración de documentos y acceso a archivos conforme a los permisos registrados por la aplicación. Usa el estado y la información visible del expediente para resumir el trabajo pendiente. Este contexto no establece prioridades, plazos, criterios de aprobación ni permisos adicionales; confirma esos datos con la pantalla o el responsable correspondiente.',
                ],
            ],
            'Ventas' => [
                ['key' => 'role-scope', 'title' => 'Funciones verificadas de Ventas', 'content' => 'El código reconoce el rol Ventas en listados comerciales y en acciones de cartera COS. En los listados comerciales se limita el acceso a registros propios; las acciones de cartera también pasan por comprobaciones de alcance del actor. Usa la pantalla actual y confirma el propietario del registro antes de resumir o sugerir cambios. El nombre del rol no define precios, promesas al cliente ni criterios comerciales.'],
            ],
        ];

        $externalRoles = [
            'BadellLaw', 'German-Fleitas', 'MG-Tours', 'Mujica-Coto',
            'P&V-Abogados', 'Proveedor', 'Soma-Consultores', 'Traviesoevans',
            'Vargassequera',
        ];
        $externalGuide = [
            ['key' => 'external-collaboration', 'title' => 'Guía de colaboración para este acceso', 'content' => 'Este acceso corresponde a un rol externo. La aplicación usa roles externos para delimitar qué registros o documentos puede ver cada cuenta; este paquete no determina la especialidad, contrato, relación comercial ni permisos de ese rol. Ayuda con la navegación y el resumen de la información que el usuario ya puede ver en pantalla. No reveles información de otros clientes ni sugieras formas de ampliar el acceso. Si la solicitud excede lo visible, indica que contacte a su persona responsable en Sefar.'],
        ];

        $entries = [];
        $internal = array_replace(array_fill_keys(self::internalRoleNames(), []), $internal);
        foreach ($internal as $roleName => $specificEntries) {
            $entries[$roleName] = [...$common, ...$specificEntries];
        }
        foreach ($externalRoles as $roleName) {
            $entries[$roleName] = [...$common, ...$externalGuide];
        }

        return $entries;
    }
}
