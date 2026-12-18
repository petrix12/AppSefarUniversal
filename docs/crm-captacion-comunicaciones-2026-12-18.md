# CRM: comunicaciones, segmentos, formularios, CTAs y flujos

## Publicación

Después de actualizar el código:

```sh
php artisan migrate --force
php artisan config:clear
php artisan queue:restart
```

Las migraciones `2026_12_18_120000_extend_communication_workflow` y `2026_12_18_130000_create_crm_capture_tools` amplían el seguimiento de mensajes y crean las tablas de formularios, CTAs, identidades de captación y eventos. `2026_12_18_140000_create_crm_capture_owner_notifications` conserva los avisos pendientes al vendedor. `2026_12_18_150000_create_crm_followups` incorpora el seguimiento común de tareas y avisos por destinatario para los nuevos eventos. **No añaden columnas a `users`.** Las migraciones recuperan las referencias de respuestas ya enviadas para los nuevos filtros; no envían correos ni activan reglas.

Se utiliza el cron habitual `schedule:run` cada minuto. Continúan `communications:process --sync-mailbox`, el procesador de automatizaciones existente y los nuevos `capture:dispatch`, que entrega al motor los eventos de captación pendientes, y `capture:notify-owners`, que recupera avisos al vendedor. La importación del correo requiere el buzón central configurado y accesible. Este trabajo no cambia sus credenciales ni conecta cuentas externas.

## Respuestas con contexto y copias al vendedor

### Remitente compartido para administradores

En el editor de Comunicaciones y en la ficha del representado, los administradores disponen de **Enviar desde** con su cuenta personal y **app@sefaruniversal.eu · Correo de la app**. Pueden usar el buzón compartido aunque no tengan cuenta personal conectada. Los vendedores mantienen su cuenta personal. El remitente escogido se conserva al poner el mensaje en cola; cada comunicación registra el administrador que la creó y el remitente que aceptó el proveedor.

La conexión se configura una sola vez en **Comunicaciones → Mi correo y conexiones → Correo compartido de la app**. El servidor y las credenciales se aprovechan del SMTP existente si corresponde a `app@sefaruniversal.eu`, o de la conexión central de Google cuando utiliza esa misma cuenta y una contraseña de aplicación. El formulario permite completar otros servidores SMTP autorizados. **Guardar y enviar prueba a mi correo** prueba la conexión enviando al administrador actual y habilita el remitente para todos los administradores. Las contraseñas se guardan cifradas y no se incluyen en las vistas ni en los datos recuperados tras errores de validación.

Este envío usa la conexión SMTP del buzón compartido con From y Reply-To `app@sefaruniversal.eu`, incluso si Amazon SES está seleccionado para otros correos de la app. Mantiene la plantilla visual de Sefar, el historial, el seguimiento de respuestas y las restricciones de entrega existentes. Al cambiar las credenciales se requiere una nueva prueba. **Pausar buzón compartido** impide nuevos envíos con esa identidad, incluidos los pendientes de procesar. El trabajador vuelve a verificar los permisos del administrador y la cuenta elegida antes de enviar. No se cambian los remitentes de campañas, presupuestos automáticos o notificaciones por añadir esta opción.

No requiere una migración nueva ni cambios en `users`; utiliza la tabla de configuración existente. Tras desplegar, reiniciar los trabajadores para que carguen el nuevo transporte y realizar la prueba del buzón desde la pantalla de configuración.

En **Comunicaciones → Mi correo y conexiones → Prompt general de Comunicaciones**, Administración edita un único prompt para responder los correos de la bandeja. Se utiliza tanto en la autorrespuesta como al pulsar **Redactar con IA**, con o sin un presupuesto vinculado. El texto guardado se conserva y los cambios se aplican a las siguientes generaciones, sin modificar las credenciales IMAP. El resumen de servicios para seguimientos de presupuestos queda como ajuste adicional desplegable; no hace falta editarlo para guardar el prompt general.

Para usar `app@sefaruniversal.eu` en las respuestas automáticas: primero realizar la prueba del **Correo compartido de la app**; después marcar **Responder automáticamente**, seleccionar **Remitente de la autorrespuesta → app@sefaruniversal.eu · Correo de la app** y guardar el prompt general. Se reutilizan los datos SMTP existentes cuando corresponden a ese buzón. El trabajador vuelve a comprobar la conexión antes de enviar y no cambia a otro remitente si el buzón está pausado. La opción del asesor asignado permanece disponible; la selección solo afecta a respuestas automáticas con IA, no a notificaciones internas ni a campañas.

El borrador manual responde al correo seleccionado. Cuando no está vinculado a un presupuesto usa el historial de esa conversación y, si existen, los presupuestos enviados al mismo contacto. Cuando sí está vinculado conserva la versión enviada y sus condiciones; una vinculación inconsistente o ambigua requiere revisión antes de generar. Los mensajes automáticos, eliminados, vacíos o sin texto accesible no se utilizan para preparar borradores. Generar o insertar un borrador nunca lo envía: el equipo puede revisarlo y editarlo antes de pulsar enviar.

Cada correo humano recibido de un representado o lead identificado crea una copia para su responsable actual. Contiene remitente, asunto, texto y enlace al historial de la app. La recepción no necesita estar vinculada a un presupuesto para crear la copia. La copia usa el correo de la app, se registra como aviso interno y no se interpreta como respuesta al representado. Al ejecutar el envío se vuelve a comprobar la asignación; sin responsable válido se omite. Un mismo Message-ID no duplica copias.

La IA recibe el mensaje nuevo, hasta doce mensajes anteriores de esa conversación y hasta cinco presupuestos enviados a ese mismo contacto, con servicio, versión, texto aprobado y estado. Solo se incluye información local: no se llama al CRM ni a una pasarela para preparar la contestación. Los avisos internos y las copias al vendedor quedan fuera del contexto. No se envían borradores o mensajes que todavía no fueron aceptados por el proveedor.

La opción del asesor utiliza su cuenta verificada cuando está disponible y, en su ausencia, el correo configurado de la app. Al seleccionar el buzón compartido, la respuesta utiliza siempre `app@sefaruniversal.eu`. Los mensajes conservan el diseño y su registro en Comunicaciones. Las referencias de correo mantienen el hilo. Las respuestas ambiguas, los textos que no pueden leerse, las solicitudes de baja y las negativas requieren intervención humana. Se conserva el máximo de cinco contestaciones con IA por conversación cada 24 horas y los avisos específicos de negativas de presupuestos. No se duplica una respuesta que ya esté pendiente, enviada o sin confirmar. Al desactivar la IA se siguen registrando los mensajes y las copias.

## Avisos a interesados y tarea del asesor

Con la migración `2026_12_18_150000_create_crm_followups` aplicada, los nuevos correos humanos recibidos, formularios completados y envíos iniciales de presupuestos generan un seguimiento común. Cada evento tiene una sola tarea pendiente para el dueño del contacto, con enlace al detalle. Por defecto vence el mismo día, en hora de Caracas; se puede configurar otro plazo. Si no hay dueño se deja constancia de que falta asignación y se informa al resto de interesados. En leads la tarea conserva la relación mediante el seguimiento sin inventar un representado. Las tareas no reasignan el contacto ni actualizan HubSpot.

El asesor, `info@sefaruniversal.com` y las direcciones indicadas en **Mi correo y conexiones → Interesados y tareas de seguimiento** reciben un correo con el diseño de Sefar. El asesor conserva también la copia del texto del correo recibido, con referencia a sus adjuntos en el buzón. Los demás avisos enlazan al contenido protegido dentro de la app. Los interesados que coinciden de forma única con una cuenta interna reciben además una notificación en la app. No se crean cuentas automáticamente ni se notifican cuentas de representados como destinatarios internos.

La lista inicial contiene las diez direcciones distintas facilitadas por Administración. Incluye tanto `crisantoantonio@gmail.com` como `crisantoantonio@sefarvzla.com`; solo se deduplican direcciones iguales, sin combinar buzones distintos de una persona. La lista es editable y admite nombres con formato `Nombre <correo>` al pegarla. El asesor y `info@sefaruniversal.com` se incluyen siempre. Se puede desactivar el correo para los demás interesados conservando su notificación interna, así como elegir qué eventos generan seguimiento.

**Comunicaciones → Avisos y tareas** (`/comunicaciones/seguimientos`) muestra el responsable, la tarea, la actividad de origen y el detalle por destinatario. En cada correo de la bandeja aparece **Ver avisos internos y tarea** cuando dispone de seguimiento. El detalle distingue aviso interno pendiente, aviso registrado, lectura marcada en la app, envío por correo pendiente, aceptación del proveedor, entrega al servidor de destino, rebote y resultado por comprobar. «Leída en la app» no equivale a tarea completada ni a lectura del correo. Si una dirección no tiene una cuenta interna identificada se indica expresamente.

Los interesados acceden solo a los seguimientos en los que fueron incluidos y continúan en la lista; eso no les concede acceso general a las conversaciones del asesor ni permiso para escribir en su nombre. Los administradores autorizados y el dueño actual también pueden revisarlos. Se mantienen las restricciones de expedientes bloqueados.

Los avisos y la tarea se preparan después de confirmar la transacción. Los reintentos no duplican tareas, notificaciones ni correos. Los envíos inciertos se concilian con el registro del proveedor y no se reenvían automáticamente. El comando `communications:followups`, programado cada minuto, recupera lo pendiente. No se envían avisos retrospectivos ni se crean tareas de eventos anteriores al despliegue. Las entregas antiguas del módulo de formularios conservan su procesador original para no perder lo que ya estaba pendiente.

## Lectura, respuesta y atención

Abrir explícitamente una conversación registra como leídos los mensajes mostrados. **Leer no equivale a atender.** Una respuesta de la IA no marca la comunicación como leída por una persona. Una respuesta manual aceptada queda vinculada al mensaje de entrada, lo marca como respondido y atendido; si no se elige otro mensaje, se asocia al último mensaje pendiente del hilo. Los envíos fallidos o en cola no se consideran respuestas enviadas.

Los filtros incluyen Sin leer, Leídas, Sin atender, Sin respuesta, Respondidas, Respondidas con IA, Respondidas por el equipo, Requieren atención, Atendidas, Respuestas a presupuestos, Negativas, Revisión humana, Incidencias de envío, Automáticos y Enviados. Se combinan con búsqueda, canal, cuenta y fechas de actividad. Una nueva entrada vuelve a aparecer como pendiente aunque la conversación tuviera respuestas anteriores. Se puede marcar una comunicación para atención del equipo y después marcarla como atendida.

El número de **Comunicaciones** en AdminLTE cuenta conversaciones accesibles con mensajes sin leer o sin atender, sin contar mensajes automáticos como pendientes. Respeta las asignaciones y las reglas del menú personalizado. La lista de **Contactos y representados** muestra la cantidad de mensajes sin leer por persona y coloca primero a quienes tienen mensajes pendientes de lectura; después conserva el orden habitual de la lista. No utiliza el estado de lectura del buzón IMAP para decidir si el equipo lo leyó en la app.

## Exportaciones y segmentos

En **Exportar representados**, Administración puede combinar el grupo de registro con condiciones sobre los campos disponibles del perfil y los campos personalizados activos del CRM. Se admite cumplir todas o cualquiera de las condiciones. Las comparaciones incluyen igualdad, desigualdad, contiene, no contiene, lista, vacío, con valor, mayor/menor o igual e intervalo. Los intervalos y las listas se separan con comas; las fechas usan `AAAA-MM-DD`. Los campos numéricos se comparan como números, también los personalizados.

También se filtra por proceso, estatus y subfase del COS o por ausencia de estatus. Los filtros de proceso y fase deben corresponder a una misma entrada del COS, no a dos procesos diferentes de la persona. Se utilizan los datos locales calculados del COS y sus definiciones actuales; si falta el cálculo local se puede usar el último estado guardado. No se actualizan CRM externos ni pagos al exportar. El procesamiento por bloques evita cargar todos los perfiles completos en memoria.

Las columnas se pueden seleccionar, quitar en conjunto y ordenar arrastrando o con flechas. **Aplicar selección y filtros** actualiza la vista previa; Excel y CSV conservan esa selección y descargan todas las páginas. Se excluyen expedientes bloqueados y campos de credenciales. Se conservan pasaportes con ceros iniciales y texto con acentos; el exportador evita interpretar los textos como fórmulas.

## Constructor de formularios y CTAs

En **Trabajo interno → Formularios y CTAs** se pueden crear ambos tipos de recurso. Empiezan como borradores y solo se hacen públicos al guardar con **Publicado y disponible**. Un recurso publicado tiene enlace e iframe para insertarlo en otra página. El diseño utiliza la identidad Sefar y se adapta al teléfono.

El formulario permite añadir campos de texto, texto largo, correo, teléfono, número, fecha, selección y casilla; editar etiquetas, obligatoriedad y opciones; reordenar con arrastre o flechas; cambiar título, mensaje, botón, agradecimiento y responsable. La vista previa se actualiza al editar. El campo obligatorio `email`, de tipo correo, permite reconocer el contacto; `name` y `phone` completan un lead nuevo. Los demás campos se conservan con la respuesta y no añaden columnas al perfil.

Al enviar, una coincidencia inequívoca con un representado se vincula a él; si no existe, se reutiliza un lead o se crea uno con el responsable del formulario. No se sobrescriben los datos de la cuenta existente con un formulario público. Una coincidencia ambigua se conserva para revisión y no dispara actuaciones sobre una cuenta elegida al azar. La identidad por correo no constituye verificación del buzón. Cada respuesta conserva sus etiquetas originales aunque después cambie el formulario.

El CTA permite definir título, mensaje, botón y destino: un formulario de la app o una URL HTTPS. Abrir la página o cargar el iframe no activa una automatización. **Pulsar el botón** registra la ejecución y lleva al destino. Un CTA público no atribuye a una persona un clic anónimo; las reglas globales pueden trabajar con ese evento. El formulario posterior identifica la solicitud.

Los envíos públicos usan URL firmada con caducidad, límite de solicitudes, campo antirrobots y un identificador de envío. Repetir un envío idéntico no duplica contactos, respuestas ni acciones; reutilizar su identificador con otro contenido se rechaza. Los datos y las etiquetas de respuesta se guardan cifrados. La vista **Actividad** es administrativa y muestra respuestas y entrega del evento al motor.

## Insertar formularios y CTAs en correos

El botón **Insertar formulario o CTA** está disponible en el constructor de plantillas, las campañas, las plantillas de correo del COS, los mensajes de Comunicaciones y del COS del representado, y el campo de correo de las plantillas/presupuestos.

El selector permite buscar por nombre o título, filtrar formularios/CTAs y revisar el título, mensaje y botón antes de insertarlo. Muestra únicamente recursos publicados; un CTA que apunta a un formulario necesita que su destino también esté publicado. La consulta y las vistas previas no ejecutan automatizaciones ni crean actividad de captación.

En el editor visual se inserta un bloque que puede moverse, duplicarse, quitarse o sustituirse desde **Cambiar formulario o CTA**. Conserva la referencia al guardar y volver a editar. En los editores de texto se coloca una referencia en la posición del cursor; se convierte en el bloque del correo al enviarlo. El título, mensaje y botón se toman del recurso publicado, que se edita desde Formularios y CTAs.

El correo contiene una tarjeta con su botón y el enlace público, compatible con la estructura de tablas y estilos de Sefar. El formulario se abre para completarlo en su página. El CTA abre el recurso publicado para confirmar la acción; se mantiene la ejecución explícita del botón del recurso para evitar que una vista previa o escaneo del correo dispare el flujo. Se incluye también el enlace en la alternativa de texto plano y se conserva el seguimiento de clics de las campañas.

### Precarga personal y respuestas en la ficha

Al enviar a un único representado, el botón del correo lleva un enlace personal cifrado que vence a los 30 días. No necesita iniciar sesión. Al abrirlo se precargan los campos que correspondan a su ficha: `name`, `email`, `phone`, `nombres`, `apellidos`, `passport`, `date_of_birth`, `genero`, `pais_de_nacimiento` y `ciudad_de_nacimiento`. También se admiten los alias `nombre`, `telefono`, `first_name` y `last_name`. Solo se muestran campos incluidos en el formulario publicado. Las casillas de consentimiento quedan sin marcar.

La respuesta queda asociada a la persona destinataria del enlace, aunque edite el nombre o el correo al responder. Las correcciones se conservan en la respuesta para revisión; no sobrescriben la ficha. Se guarda la fecha, el contenido y las etiquetas de los campos de esa versión. Los reintentos del mismo envío conservan una única respuesta y ejecución de automatizaciones. Cuando falta un dato, el formulario mantiene los valores introducidos para corregirlos.

En la ficha del representado, **Comunicaciones → Formularios recibidos** muestra las diez respuestas más recientes y permite abrir todo el historial paginado. Pueden acceder el responsable asignado y los administradores con acceso a la ficha. Los leads existentes también conservan sus respuestas en su ficha. Para destinatarios importados que aún no tengan ficha se precargan el nombre y el correo conocidos por el envío y se vincula o crea el lead al enviar el formulario.

Los enlaces generales, el catálogo del editor y las vistas previas de campañas permanecen anónimos. Los envíos con varios destinatarios, CC o BCC no se personalizan en el renderizador común. El enlace no expone identificadores ni datos personales en texto legible, está limitado a su formulario/CTA y deja de funcionar si cambia el correo de la ficha o se bloquea/elimina la cuenta. Un CTA dirigido a un formulario conserva el destinatario sin prolongar el vencimiento. Abrir el enlace no registra una respuesta ni ejecuta el flujo. No se agregan campos a `users`.

Se vuelve a comprobar la publicación al preparar cada correo. Un recurso que se haya pausado o eliminado se omite de los nuevos envíos; los correos que ya salieron conservan su contenido. El selector utiliza las tablas del módulo de captación.

### Aviso automático al vendedor asignado

Al recibir un formulario vinculado a un representado con vendedor asignado, se prepara un aviso en las notificaciones de la app y un correo desde el transporte de correo de la app (incluido SES si está seleccionado). Funciona sin configurar una regla de automatización. Ambos avisos incluyen el nombre del representado, el formulario y un botón para revisar la respuesta exacta en su ficha, incluso si ya no aparece en la primera página del historial. El correo conserva el diseño base de Sefar y tiene alternativa de texto plano; las respuestas completas se consultan dentro de la app.

El enlace requiere iniciar sesión como vendedor actualmente asignado o administrador autorizado. Un vendedor asignado puede revisar esta sección de su representado aunque no tenga acceso al listado general de usuarios. El historial respeta también las restricciones de lectura de expedientes bloqueados. Al quitar o cambiar la asignación, el antiguo vendedor pierde acceso. Si cambia la asignación antes de entregar los avisos, se utiliza el nuevo vendedor. Si no hay vendedor válido asignado, no se envía el aviso a otra persona ni al creador del formulario. No se notifican simples aperturas ni clics en CTAs.

Los avisos se guardan junto con la respuesta y se procesan después de confirmar la transacción y devolver la página. Cada respuesta conserva un único aviso por canal, aunque se repita la petición o se recupere un trabajo pendiente. Un fallo de correo conserva tanto la respuesta como la notificación de la app. Si SES/SMTP no confirma el envío, se revisa el registro de correo y se evita reenviar un mensaje que pudo haber sido aceptado.

Se incorpora la migración `2026_12_18_140000_create_crm_capture_owner_notifications.php`; no modifica `users`. El comando `capture:notify-owners`, programado cada minuto, recupera avisos pendientes sin depender de un worker dedicado. No prepara avisos masivos retroactivos de formularios antiguos. Al desplegar hay que ejecutar `php artisan migrate --force` y mantener activo el cron habitual de Laravel.

## Automatizaciones visuales

Desde un formulario o CTA, **Crear automatización** abre el editor con su disparador y su filtro ya seleccionados:

- `crm.form_submitted`: se envía un formulario.
- `crm.cta_clicked`: se ejecuta un CTA.

El flujo empieza pausado. Se le pone un nombre, se elige el recurso, se añaden condiciones y se arrastran acciones desde la bandeja al lienzo. También se pueden seleccionar con un clic. Los bloques conectados, el inspector, el zoom y las opciones de espera permiten armar el flujo sin escribir JSON. `Ctrl+S` guarda el formulario del editor. Las acciones mantienen la semántica del motor: parten del disparador y ejecutan sus esperas de forma independiente; el lienzo no simula ramas arbitrarias que el motor no ejecute.

El selector **Aplicar a** distingue **Leads y representados** de **Solo representados existentes**. Para captación general se pueden enviar avisos al responsable del formulario/CTA o a un usuario interno explícito. Crear tareas de expediente, actualizar campos de representado y mover etapas requiere seleccionar el ámbito de representados existentes. Si no hay responsable en un recurso, se debe elegir un destinatario explícito en el aviso.

Las condiciones pueden usar el recurso, su nombre, el lead y las respuestas de los campos (`capture.data.<campo>`). Las acciones existentes conservan tareas, avisos dentro de la app y por correo, actualización de campos y movimientos de etapa. Activar el flujo es una acción explícita del administrador; editar o publicar un formulario no activa reglas pausadas. El historial de Automatizaciones conserva ejecuciones, fechas y resultados. El evento se entrega una sola vez por acción, incluso si el cron recupera una entrega pendiente.

Ejemplo: formulario de interés → condición «Interés es España» → aviso al responsable. Para un representado existente se puede añadir una tarea con espera y un cambio de etapa. El aviso por correo se habilita desde la configuración de la acción, utilizando el transporte de correo existente.

## Validación local

Las pruebas usan bases SQLite en memoria, transportes falsos y bloqueo de peticiones HTTP no previstas. Cubren contexto de correo, copias, asignaciones, permisos, lectura y respuesta, exportaciones dinámicas y campos CRM, presupuestos, formularios, CTAs, firmas, duplicados y ejecución del motor. Las capturas y las comprobaciones de interacción en escritorio y teléfono se guardan con datos ficticios en `outputs/crm-2026-12-18`.
