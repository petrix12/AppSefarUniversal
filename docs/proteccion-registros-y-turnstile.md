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

La misma activación protege automáticamente **todos los formularios y CTAs del constructor**, existentes y nuevos. No existe una opción por diseño para quitar esta protección. Se incluye al abrir desde un correo, un enlace público o un iframe. El CAPTCHA se valida también en el endpoint firmado `/api/capture/{slug}` antes de guardar respuestas, crear contactos, notificar al asesor o ejecutar automatizaciones. Las firmas, el honeypot y la validación de datos existentes se conservan. Si se rechaza un envío, la vista mantiene las respuestas y el vínculo personal para reintentar con una nueva verificación.

El editor muestra el estado general y una representación de la verificación, sin consumir desafíos reales. La página publicada adapta el widget al ancho disponible, usando el tamaño compacto en móviles estrechos. Se debe permitir la carga directa de `https://challenges.cloudflare.com` en cualquier política CSP del sitio que incorpore los formularios.

La misma configuración también protege **banca online**: el formulario actual `/banca-online-2026`, el envío por su alias `/pago-rapido`, la contratación anterior por país/plan y su formulario de tarjeta. Se verifica `bank_checkout` antes de crear un intento o una cuenta y `bank_payment` antes de procesar la tarjeta en la app. Los formularios que aparecen mediante navegación dinámica vuelven a montar su widget; un error de envío renueva la verificación sin borrar los datos introducidos. Cada reintento necesita un token nuevo, conservando la referencia de pago para la idempotencia existente. Las confirmaciones de pago y los webhooks de Stripe mantienen su autenticación original y no solicitan un CAPTCHA.

Los envíos de banca online comparten los límites por IP de formularios públicos, incluso al alternar sus URLs. Su consulta de correo de la versión anterior tiene además un límite específico de 10 por minuto. No se añaden variables de entorno ni migraciones para esta ampliación: basta con desplegar las vistas, el middleware y los scripts actualizados; se usan las claves y la activación ya guardadas.

Si Cloudflare o el almacenamiento del limitador fallan, se rechaza el intento protegido temporalmente; no se omite la verificación. Para una recuperación operativa desde SSH, después de corregir la causa se puede poner `security.turnstile.enabled` en `0` mediante `Setting::set`, y dejar `TURNSTILE_ENABLED=false`; no cambiar `APP_KEY`.

## Identificar y detener registros

La pantalla muestra fecha en Caracas, IP detectada, IP de conexión cuando difiere, navegador, endpoint, servicio, procedencia declarada y cuenta creada o sesión iniciada. Filtrar por IP, servicio, resultado y últimas 24 horas, 3 días o 7 días. Los rechazos reiterados se muestrean una vez por IP, motivo y minuto; los contadores de la pantalla representan eventos guardados, no todo el tráfico.

En **Bloqueos, pausa de emergencia y límites** se pueden bloquear IPv4/IPv6 exactas, pausar los registros y ajustar los máximos. Se impide bloquear la IP de la sesión actual. Los límites iniciales son 5 intentos de registro/minuto y 20/hora; acceso: 10/minuto y 60/hora. Los formularios de servicios comparten el contador de registro aunque cambien el correo o el servicio. El acceso usa un contador independiente. `PUBLIC_REGISTRATION_PAUSED=true` fuerza la pausa desde el servidor.

Los límites usan una caché compartida y bloqueos atómicos; conservar un driver persistente y compartido entre los procesos PHP, como `file`, `database` o Redis, con almacenamiento operativo. `array` es solo para pruebas. No vaciar repetidamente la caché durante un ataque: también reinicia los contadores temporales.

Los formularios y CTAs comparten un contador independiente de 10 intentos/minuto y 60/hora por IP, aunque cambie su identificador. Se ajusta desde esta misma pantalla o con `PUBLIC_FORM_PER_MINUTE` y `PUBLIC_FORM_PER_HOUR`.

La detección respeta los proxies confiables de Laravel. No se confía en `X-Forwarded-For` de un visitante cualquiera. Si la IP detectada pertenece al proxy del hosting, confirmar primero con OVH los proxies y la cabecera reales; no confiar globalmente en todas las cabeceras para solventarlo. El endpoint y servicio permiten identificar qué alta llegó a la app; la procedencia es un dato declarado y no demuestra identidad personal.

La protección de aplicación no sustituye el filtrado de red ante un ataque de volumen. No se puede reconstruir retroactivamente la IP de altas antiguas sin registros históricos del hosting. Los eventos no guardan contraseñas, tokens, claves ni el cuerpo del formulario. Los ficheros privados rotan durante 30 días; la tabla conserva los eventos para revisión administrativa.

Documentación oficial: [crear el widget](https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/) y [validación de servidor](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/).
