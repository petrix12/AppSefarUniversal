# Registros, límites por IP y Cloudflare Turnstile

## Despliegue

Subir el código y ejecutar en el directorio de la app:

```bash
php artisan migrate --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
```

Entrar como administrador interno en **Usuarios y permisos → Registros y seguridad**:

https://app.sefaruniversal.com/admin/security/registrations

El bloqueo de `68.164.180.177` y los límites por IP se aplican desde Laravel al cargar el nuevo código y su configuración. No dependen de `.htaccess`. La tabla de seguimiento necesita la migración; antes de aplicarla se conserva el registro privado diario `storage/logs/registration-security-AAAA-MM-DD.log`. No se modifica `users`.

## Crear y activar Turnstile

1. En https://dash.cloudflare.com/?to=/:account/turnstile, elegir **Add widget manually**.
2. Nombre: **App Sefar Universal — Registro e inicio de sesión**.
3. Hostname: **app.sefaruniversal.com**, sin protocolo ni ruta. Si el formulario se carga en un iframe de la app dentro de WordPress, el hostname del widget sigue siendo el de la app. Autorizar otros dominios solo si realmente sirven ese formulario.
4. Modo **Managed**. Mantener desactivada **Skip future security rule challenges / Pre-clearance**. No hace falta cambiar DNS ni alojamiento.
5. Pulsar **Create**. Guardar la Site key y la Secret key; la secreta se introduce directamente en la app y no se comparte por chat.
6. En **Configurar Cloudflare Turnstile**, guardar ambas claves y los mismos dominios autorizados.
7. Completar la verificación de prueba y pulsar **Comprobar Turnstile**. Solo después queda disponible **Activar Turnstile en registro y acceso**.
8. Mantener abierta la sesión administrativa mientras se comprueban el acceso y registro desde una ventana privada. No crear representados de prueba en producción sin necesidad.

La clave secreta se cifra con `APP_KEY`; conservar esa clave del servidor. Cambiar las credenciales o dominios invalida la prueba. Con Turnstile activo se deben desactivar y probar los nuevos datos antes de reactivarlo. La alternativa de configuración por entorno existe, pero `TURNSTILE_ENABLED=true` exige credenciales y hostnames válidos y fuerza su activación.

La validación se hace en el servidor contra Siteverify, comprobando éxito, acción y dominio. El token tiene un único uso local y no se registra. Los accesos con Google requieren una verificación previa en la app y una autorización de sesión de un solo uso, válida cinco minutos. El callback de Google conserva su validación OAuth existente.

En producción se rechazan las claves de prueba oficiales de Cloudflare tanto al guardar la configuración como al comprobar su disponibilidad. Esto también se aplica si las claves proceden del entorno. No se publican las claves ni el token en los diagnósticos.

La misma activación protege automáticamente **todos los formularios y CTAs del constructor**, existentes y nuevos. No existe una opción por diseño para quitar esta protección. Se incluye al abrir desde un correo, un enlace público o un iframe. El CAPTCHA se valida también en el endpoint firmado `/api/capture/{slug}` antes de guardar respuestas, crear contactos, notificar al asesor o ejecutar automatizaciones. Las firmas, el honeypot y la validación de datos existentes se conservan. Si se rechaza un envío, la vista mantiene las respuestas y el vínculo personal para reintentar con una nueva verificación.

El editor muestra el estado general y una representación de la verificación, sin consumir desafíos reales. La página publicada adapta el widget al ancho disponible, usando el tamaño compacto en móviles estrechos. Se debe permitir la carga directa de `https://challenges.cloudflare.com` en cualquier política CSP del sitio que incorpore los formularios.

La misma configuración también protege **banca online**: el formulario actual `/banca-online-2026`, el envío por su alias `/pago-rapido`, la contratación anterior por país/plan y su formulario de tarjeta. Se verifica `bank_checkout` antes de crear un intento o una cuenta y `bank_payment` antes de procesar la tarjeta en la app. Los formularios que aparecen mediante navegación dinámica vuelven a montar su widget; un error de envío renueva la verificación sin borrar los datos introducidos. Cada reintento necesita un token nuevo, conservando la referencia de pago para la idempotencia existente. Las confirmaciones de pago y los webhooks de Stripe mantienen su autenticación original y no solicitan un CAPTCHA.

Los envíos de banca online comparten los límites por IP de formularios públicos, incluso al alternar sus URLs. Su consulta de correo de la versión anterior tiene además un límite específico de 10 por minuto. No se añaden variables de entorno ni migraciones para esta ampliación: basta con desplegar las vistas, el middleware y los scripts actualizados; se usan las claves y la activación ya guardadas.

Si Cloudflare o el almacenamiento del limitador fallan, se rechaza el intento protegido temporalmente; no se omite la verificación. Para una recuperación operativa desde SSH, después de corregir la causa se puede poner `security.turnstile.enabled` en `0` mediante `Setting::set`, y dejar `TURNSTILE_ENABLED=false`; no cambiar `APP_KEY`.

## Identificar y detener registros

La pantalla muestra fecha en Caracas, IP detectada, IP de conexión cuando difiere, navegador, endpoint, servicio, procedencia declarada y cuenta creada o sesión iniciada. Filtrar por IP, servicio, resultado y últimas 24 horas, 3 días o 7 días. Los rechazos reiterados se muestrean una vez por IP, motivo y minuto; los contadores de la pantalla representan eventos guardados, no todo el tráfico.

### Bloquear nombres de prueba y correos

En **Bloqueos, pausa de emergencia y límites → Datos de prueba y correos bloqueados**, hay cuatro listas editables, con hasta 100 entradas cada una:

- **Palabras bloqueadas en nombres y apellidos**: inicialmente `test`, `example` y `probe`. Detecta palabras completas, combinaciones formadas por esas palabras, números, mayúsculas, acentos, caracteres invisibles y letras separadas como `T.E.S.T.`. Ejemplos rechazados: `TEST2 PROBE2`, `Zeta Probe` y `testprobe`. Apellidos como `Testa` y `Probert` siguen siendo válidos. No se califican nombres desconocidos como falsos por su idioma.
- **Palabras bloqueadas en correos**: inicialmente `example`, `ex`, `test`, `probe`, `sefaruniversal` y `sefarvzla`. Se revisan las palabras del usuario y del dominio, incluyendo variantes numéricas. Rechaza `test123@gmail.com`, `qa@ex.com` y los dominios internos de Sefar, incluso otros sufijos y subdominios. Conserva direcciones como `alex@gmail.com` o `probert@dominio.com`.
- **Direcciones de correo bloqueadas**: inicialmente la dirección reportada `qa17976502213516658@ex.com`. Una entrada aquí bloquea esa dirección exacta; las otras listas también se aplican.
- **Dominios de correo bloqueados**: inicialmente `example.com`, `example.net`, `example.org`, `ex.com`, `sefaruniversal.eu`, `sefaruniversal.com` y `sefarvzla.com`. Un dominio añadido bloquea también sus subdominios, pero no otros dominios que solo compartan parte del nombre. Se rechazan además las direcciones suspendidas por un rebote permanente o queja de spam registrados en la app.

Se puede vaciar una lista para desactivar ese filtro. Guardar aplica la política de inmediato. Las configuraciones anteriores reciben los valores iniciales de las nuevas listas; el código también conserva esos valores si todavía hay una caché de configuración de la versión anterior.

La validación se realiza antes de crear usuarios, personas del árbol, leads, respuestas, avisos o automatizaciones públicas. Cubre el registro V2, Fortify, el controlador de registro anterior, coordinadores si se vuelve a habilitar su ruta, las altas desde banca anterior, los formularios CRM y los intentos de pago rápido. Una verificación de Turnstile correcta no omite estos filtros. Los callbacks de pago, comprobantes, importaciones del personal y cuentas existentes no se filtran como nuevas altas; una cuenta existente puede continuar su contratación en la banca anterior.

Los formularios de registro y la banca incluyen un campo antirrobot oculto (`registration_website`), que debe permanecer vacío. El constructor CRM conserva su campo exterior `website`; una respuesta legítima a un campo de formulario llamado `website` no se confunde con ese señuelo. El rechazo devuelve errores de validación y no dispara las notificaciones de alta.

La pantalla permite filtrar **Nombre de prueba bloqueado**, **Correo bloqueado** y **Campo antirrobot completado**, además de consultar la ruta, el servicio indicado y la IP. No se guarda el nombre ni el correo rechazado en estos eventos.

### Confirmación del correo y registros pendientes

La opción **Confirmar por correo los registros nuevos** está activa por defecto. El formulario envía un enlace mediante el proveedor de correo configurado en la app y conserva los datos en la pestaña original. No hay códigos numéricos que copiar. Al abrir el enlace se confirma la dirección; el formulario original puede continuar automáticamente si ya se había enviado y conserva una verificación de seguridad válida.

Hasta confirmar el enlace y completar el formulario **no se crea ningún usuario en `users`, persona del árbol, compra, contacto comercial ni aviso de alta**. La solicitud de confirmación se guarda exclusivamente en `pending_registrations`, con el correo cifrado, el hash del enlace y de la sesión, fecha de confirmación y caducidad. No se almacenan contraseñas ni el contenido del formulario en esa tabla.

El enlace dura **20 minutos**, está ligado a la dirección y a la sesión que inició el registro, y puede confirmarse desde otro dispositivo. Cambiar de dirección requiere otra confirmación. Abrir el enlace por sí solo no crea una cuenta. Si se cerró el formulario, se puede volver a abrirlo y completar el registro desde la sesión original mientras el enlace siga vigente.

Al crear la cuenta se eliminan sus registros pendientes **después de confirmar la transacción**. Si el alta revierte, la confirmación queda disponible para reintentar. Los pendientes abandonados se eliminan al caducar, tanto si se abrió el enlace como si no. El comando `registrations:prune-pending` está programado cada cinco minutos y también se limpia durante nuevos intentos de confirmación. La ejecución periódica necesita el scheduler de Laravel existente activo; no hace falta una cola nueva.

La persona principal del árbol se crea después de validar los datos y en la misma transacción que la cuenta, para no dejar datos huérfanos cuando el formulario se rechaza.

**Las personas ya registradas no reciben otra confirmación**, aunque su `email_verified_at` anterior esté vacío. Se conservan el inicio de sesión, recuperación de contraseña, Google, pagos y permisos existentes. Los dominios internos bloquean altas públicas nuevas y no bloquean el acceso del personal que ya tiene cuenta. Los pagos rápidos sin creación de cuenta y los formularios de respuesta del CRM no añaden este paso.

Los envíos exigen Turnstile cuando está activo, protección por IP y un máximo de tres enlaces por correo y hora, con un minuto entre reenvíos. Un reenvío invalida el enlace anterior. Un fallo de envío no crea usuarios y elimina el nuevo pendiente. La pantalla de seguridad permite filtrar **Confirmación de correo pendiente** y **Enlace de confirmación enviado**.

Esta ampliación añade la migración `2026_12_19_150000_create_pending_registrations_table.php`; no añade campos a `users` ni requiere variables nuevas en `.env`. Al desplegar:

```bash
php artisan migrate --force
php artisan route:clear
php artisan config:cache
php artisan view:clear
```

No ejecutar `cache:clear` para esta actualización: reiniciaría los contadores temporales. Si falta la tabla intermedia o el correo no puede enviarse, no se admiten altas nuevas sin confirmar. Las cuentas existentes pueden seguir accediendo.

### Verificar cómo pasó Turnstile

El log privado diario `storage/logs/registration-security-AAAA-MM-DD.log` añade `captcha.action`, `captcha.result` y `captcha.error_codes` al evento, junto a la IP, el navegador, la ruta y el resultado del alta. Los resultados incluyen `passed`, `disabled`, `not_ready`, `missing_or_invalid_token`, `reused_token`, `rejected`, `hostname_mismatch`, `action_mismatch` y `unavailable`. Los errores de Cloudflare se filtran y limitan; no se registra la respuesta íntegra, la clave secreta ni el token.

`passed` significa que se verificó el desafío, no que la persona sea legítima. Para investigar un alta posterior al despliegue, localizar su evento por cuenta/ruta/hora y cruzarlo con la misma solicitud en el log privado. Un evento con `disabled` permite distinguir una protección inactiva de un envío con desafío validado. No se atribuye una causa a registros anteriores sin esa evidencia.

Las peticiones POST sin token, con token reutilizado, éxito distinto del booleano `true`, dominio/acción incorrectos o fallo del proveedor se comprueban mediante pruebas aisladas con HTTP/correo simulados. No enviar altas de prueba a producción para comprobar el bloqueo.

Para ejecutar los casos de seguridad, filtrado de identidad y confirmación previa:

```bash
php vendor/phpunit/phpunit/phpunit tests/Feature/PublicRegistrationGuardTest.php tests/Feature/RegistrationSecurityTest.php tests/Feature/RegistrationEmailVerificationTest.php --no-progress
```

También se verificaron los flujos de banca, captación CRM, Google, protección de roles internos, precios temporales, reservas de registro y cobertura de autenticación de las rutas. Las pruebas usan SQLite en memoria, correo simulado y peticiones externas controladas.

### Límites por IP y origen

En **Bloqueos, pausa de emergencia y límites** se pueden bloquear IPv4/IPv6 exactas, pausar los registros y ajustar los máximos. Se impide bloquear la IP de la sesión actual. Los límites iniciales son 5 intentos de registro/minuto y 20/hora; acceso: 10/minuto y 60/hora. Los formularios de servicios comparten el contador de registro aunque cambien el correo o el servicio. El acceso usa un contador independiente. `PUBLIC_REGISTRATION_PAUSED=true` fuerza la pausa desde el servidor.

Los límites usan una caché compartida y bloqueos atómicos; conservar un driver persistente y compartido entre los procesos PHP, como `file`, `database` o Redis, con almacenamiento operativo. `array` es solo para pruebas. No vaciar repetidamente la caché durante un ataque: también reinicia los contadores temporales.

Los formularios y CTAs comparten un contador independiente de 10 intentos/minuto y 60/hora por IP, aunque cambie su identificador. Se ajusta desde esta misma pantalla o con `PUBLIC_FORM_PER_MINUTE` y `PUBLIC_FORM_PER_HOUR`.

La detección respeta los proxies confiables de Laravel. No se confía en `X-Forwarded-For` de un visitante cualquiera. Si la IP detectada pertenece al proxy del hosting, confirmar primero con OVH los proxies y la cabecera reales; no confiar globalmente en todas las cabeceras para solventarlo. El endpoint y servicio permiten identificar qué alta llegó a la app; la procedencia es un dato declarado y no demuestra identidad personal.

La protección de aplicación no sustituye el filtrado de red ante un ataque de volumen. No se puede reconstruir retroactivamente la IP de altas antiguas sin registros históricos del hosting. Los eventos no guardan contraseñas, tokens, claves ni el cuerpo del formulario. Los ficheros privados rotan durante 30 días; la tabla conserva los eventos para revisión administrativa.

Documentación oficial: [crear el widget](https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/) y [validación de servidor](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/).
