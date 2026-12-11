# Personal, indicadores y Treena: preparación y verificación

Estado de preparación local al 8 de diciembre de 2026. Este documento describe código y pruebas; no certifica despliegue, cuentas existentes ni datos de producción.

## Organigrama y perfiles

El cargo persiste al cambiar a la persona. Si tiene un usuario interno asociado, el nombre visible procede de ese perfil y refleja sus cambios. Sin usuario se conserva el nombre provisional; sin usuario ni nombre, o con el texto «Vacante», se muestra una vacante violeta. El cargo y el rol de autorización son conceptos distintos: asociar un perfil no cambia permisos.

Para sustituir a alguien, se selecciona el nuevo perfil en la ficha del cargo. Al cambiar el perfil se retiran los identificadores externos anteriores, que deben verificarse para el nuevo ocupante. El botón «Dejar cargo vacante» retira el perfil, el nombre provisional y las asociaciones externas en un solo paso; también se puede retirar el perfil y borrar el nombre provisional desde el formulario. La cuenta anterior y su historial permanecen. No se crean cuentas ni se asocian personas por similitud de nombres.

El perfil propio muestra cargo y área; los indicadores del organigrama conservan su autorización administrativa. Las cuentas de representados, incluidas las que también tienen un rol interno, no pueden ocupar cargos internos.

## Diagnóstico local de preparación

En una base de datos local configurada expresamente:

```sh
php artisan organization:readiness
php artisan organization:readiness --json
```

Este diagnóstico no escribe, no consulta APIs y no exporta nombres de personas, correos ni IDs externos. `linked` indica perfil interno; `provisional`, nombre sin perfil; `vacant`, cargo por cubrir; `invalid_account`, vínculo que requiere revisión. Para las fuentes externas, `configured` solo significa ID local registrado, `missing` indica ausencia y `orphaned` un ID sin perfil interno. No confirma identidad remota ni sincronización completa.

Las fuentes permanecen separadas: App, HubSpot, Monday y Teamleader pueden representar el mismo trabajo. No deben sumarse sin conciliación. Un origen sin datos atribuibles se muestra como no disponible, en vez de cero. Los estados externos describen snapshots locales, sin prometer un filtro de período que la fuente no soporta.

## Registro de finalizaciones y comunicaciones

La migración `2026_12_08_100000_add_task_completion_tracking.php` añade `completed_at` y `completed_by_user_id`. Los guardados Eloquent de tareas registran la fecha de transición a `completed` y el usuario asignado en ese momento. Una reasignación posterior no cambia esa atribución; reabrir la tarea borra la finalización vigente y una nueva finalización registra fecha y asignado nuevos. No es un historial de todas las transiciones. Las actualizaciones directas por SQL que omitan eventos no crean este registro.

No se reconstruyen fechas históricas desde `updated_at`. El conteo de tareas que actualmente están completadas y el de finalizaciones vigentes dentro del período son métricas distintas; ambos se muestran. Los ingresos también empiezan a registrarse desde la activación del listener y no miden tiempo conectado.

El conteo de mensajes enviados en Comunicaciones exige `direction=out`, `status=sent`, fecha de envío en el período y autor de la cuenta consultada. No equivale a entrega o lectura confirmada. Las llamadas/correos/WhatsApp/reuniones de `crm_activities` son actividades registradas y se muestran separadas: podrían referirse al mismo mensaje.

## Conocimiento y contexto de Treena

El paquete versionado se encuentra en `app/Support/TreenaRoleKnowledge.php` y el instalador se previsualiza así:

```sh
php artisan role-ai:install-treena-knowledge
```

La instalación explícita en una base local o de pruebas usa `--apply`; el comando rechaza escrituras en otros entornos. Trabaja con los roles y asistentes existentes, no crea permisos. El contenido propio del paquete se identifica por metadata para permitir repetir la preparación sin duplicar ni sobrescribir conocimiento humano. La vista administrativa de cada asistente muestra una vista previa del paquete y el botón «Cargar guía verificada para este rol». Solo un administrador interno puede cargarlo, únicamente para el asistente seleccionado. La carga usa una transacción con bloqueo por asistente, conserva estados archivados y contenidos manuales, y no activa asistentes ni cambia modelos, roles o permisos. No se ha utilizado esta acción en producción.

El contexto visible es temporal: acompaña la consulta al modelo configurado, no se guarda como entrada de conocimiento. Las pantallas de configuración de integraciones, asistentes, diseño de correos, perfil y tokens no aportan texto al contexto; las rutas se decodifican antes de comprobar esa exclusión. Los valores editables y las zonas `data-role-ai-private` / `data-sensitive` se excluyen. Los ajustes de perfil se marcan privados para excluir contraseñas y recuperación de acceso. Las consultas al modelo y la utilidad de respuestas reales requieren una verificación posterior con la cuenta y configuración del entorno objetivo.

## Cobertura de la lista solicitada y cierre pendiente

| Solicitud | Preparación disponible | Cierre que requiere acceso o datos |
| --- | --- | --- |
| Cargo destacado y José Alejandro reportando a Presidencia | Estructura y vistas existentes | Comprobar la versión desplegada |
| Gabriela Romero y cargo vacante | Vacante sin eliminar su cuenta; color y nombres desde perfiles | Comprobar la ficha desplegada |
| Organigrama interactivo y asociación a perfiles | Ficha por cargo, perfil propio y diagnóstico local | Confirmar identidades y asociar cuentas restantes |
| Cuentas para todo el personal, incluidos vendedores | Flujo administrativo existente de creación y vínculo | Confirmar correos, personas activas y permisos; no inventar cuentas ni roles |
| Indicadores de ingresos, tareas, ventas y comunicaciones | Consultas por cuenta, fecha/moneda y registro de finalización | Aplicar migraciones y contrastar con datos operativos |
| HubSpot, Monday y Teamleader | Identificadores por cargo y métricas de snapshots separados | Confirmar IDs de empleados, alcance y frescura de sincronización |
| Diseño de correos configurable | Servicio de marca, editor validado y preview separado del envío | Validar configuración y aspecto en entorno objetivo |
| Segmentos comerciales | Filtros de leads locales por estado, etapa, origen y responsable | Comparar segmentos y exclusiones con los usados por el equipo |
| Migración de leads de HubSpot | Backfill y revisión de identidades existentes, diagnóstico comercial local | Ejecutar carga autorizada, resolver conflictos y conciliar paridad |
| Migración de workflows | Inventario privado de 268 workflows de HubSpot y 1.833 automatizaciones de 153 tableros de Monday | Completar filtros y parámetros de HubSpot, comprobar workflows de Monday fuera de tableros y validar equivalencias antes de activar reglas |
| Constructor de automatizaciones y webhooks | Fuentes con firma HMAC, simulación, cola, historial y constructor de tareas/avisos | Desplegar, configurar adaptadores de proveedores y validar cada regla; no se han activado flujos externos |
| Menú de material de ventas y email marketing | Reubicación preparada bajo CRM, con permisos existentes | Comprobar navegación en entorno objetivo |
| Correo de días libres a Abel y María Fernanda | Envío corporativo ya confirmado en el trabajo anterior | No reenviar |
| Treena por rol y organigrama | Instrucciones configuradas anteriormente, paquete local y contexto de cargo | Cargar conocimiento validado y evaluar respuestas con cada rol |
| Presentación interna de Treena | Presentación de ocho diapositivas entregada anteriormente | Revisar disponibilidad real de funciones antes del lanzamiento |
| Errores de carga, Comunicaciones y acceso | Regresión del mailable y ejecución de migraciones cubiertas por pruebas | Verificar servidor, migraciones y origen del `Stale file handle` |

Para el error de lectura de `/login`, el reporte indica `Stale file handle`, un fallo del acceso al archivo compilado. No basta con modificar Blade para probar su resolución: se requiere revisar los registros y el almacenamiento del servidor, y confirmar la regeneración de vistas en el despliegue. No se ejecutaron operaciones en ese servidor durante esta preparación.

Para revisar leads y automatizaciones sin consultar HubSpot ni escribir datos:

```sh
php artisan crm:hubspot-commercial-readiness
php artisan crm:hubspot-commercial-readiness --workflow-export=/ruta/local/workflows.json
```

El archivo opcional debe contener una lista `results` o `workflows` y no superar 10 MB. El analizador no pretende reconocer todos los formatos de exportación: las acciones desconocidas o sin definición reconocible requieren revisión. `CREATE_TASK` y `SET_PROPERTY` son solo candidatos, sin equivalencia funcional probada. Nunca se crean ni activan reglas desde este preview; el JSON original se conserva. Hace falta una exportación real para preparar los mapas de disparadores, filtros, ramas, esperas e inscripción/reinscripción.

La conciliación comercial y sus limitaciones se describen en [Misión BYE HubSpot](mision-bye-hubspot-crm.md). La existencia de un comando o una prueba local aprobada no demuestra que la migración o el lanzamiento estén completos.

La preparación del sistema de fuentes firmadas, simulación, cola y constructor se describe en [Automatizaciones y webhooks](automatizaciones-webhooks.md). El inventario externo obtenido es un entregable privado fuera del repositorio; no equivale a una migración activada.

El inventario del 8 de diciembre abarca nueve espacios accesibles de Monday, con paginación agotada en los 153 tableros. No certifica workflows independientes de los tableros ni recursos sin acceso. La exportación de HubSpot contiene metadatos y tipos de acciones, pero no todas sus condiciones y parámetros. El informe privado distingue estas limitaciones y las diferencias con el motor de la App.

## Solicitudes de los audios del 10 de diciembre

Los audios son evidencia de los cambios solicitados, no autorización para contratar la plataforma mencionada, difundir credenciales ni ampliar permisos. El proveedor se identificó posteriormente como Respondly; el usuario descartó contratarlo y priorizó operar varias cuentas desde la App. La fecha de febrero mencionada para retirar HubSpot no se considera una baja programada: depende de la conciliación de datos y la validación de los recorridos operativos.

| Solicitud | Resultado y siguiente cierre |
| --- | --- |
| Cinco estados de presupuestos, con listado al pulsar cada contador | Filtros existentes revisados; pagos completos separados de abonos y cubiertos por pruebas |
| Ver qué respondió el cliente sin abrir cada presupuesto | Previsualización de la respuesta en la carpeta propia, clasificación, número y estado de atención; rebotes separados |
| Prioridad a migrar el formulario 001, conservando el primer registro App | Esquemas públicos de las cinco variantes obtenidos el 10 de diciembre; captura nativa y almacenamiento privado implementados localmente, con validación de equivalencia y cambio de onboarding pendientes |
| Seguir desarrollando marketing mientras se utiliza una plataforma externa | Se conserva el módulo de campañas, segmentos, plantillas, programación y bajas; las pruebas locales no certifican entregabilidad real ni autorizan envíos masivos |
| Unificar info, presupuestos, documentos, WhatsApp y redes; registrar comunicaciones externas en COS | API normalizada para importar historial y selector por cuenta preparados; BrightBean conserva Cloud API y redes. IMAP usa un buzón central; los otros buzones necesitan enrutamiento autorizado o conectores específicos |
| Manejar varios números con Cloud API y QR, sin contratar Respondly | Catálogo de cuentas, alias, filtros y sesiones QR independientes preparados localmente; adaptador Node cifrado y apagado por defecto. Faltan despliegue y prueba con un teléfono; no se conectaron números ni se contrataron servicios |
| Consultar si la plataforma admite llamadas de WhatsApp | La App y el adaptador nuevo no incorporan llamadas WhatsApp |
| Respaldo sobre código, operación y responsables de acceso | Código y despliegue se revisan con Sistemas; documentación operativa enlazada abajo. No se copian contraseñas del archivo mencionado en el audio a Git, documentos o mensajes |
| Completar CRM, propiedades e histórico de HubSpot | Continúa el inventario y la conciliación descritos en la misión BYE HubSpot; no se retira HubSpot ni se activan escrituras remotas por esta revisión |

Referencias operativas: [comunicaciones y presupuestos](comunicaciones-y-automatizacion-presupuestos.md), [puente BrightBean](brightbean.md), [migración comercial](mision-bye-hubspot-crm.md) y [fuentes webhook](automatizaciones-webhooks.md). Los accesos se conceden por cuenta nominativa y permisos existentes; el custodio técnico debe verificar el repositorio, despliegue, copias y recuperación mediante los procedimientos de la empresa, sin publicar los secretos.
