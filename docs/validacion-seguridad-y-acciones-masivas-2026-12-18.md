# Validación de protección pública y acciones masivas

## Resultado

- Regresión dirigida: **384 pruebas, 4142 aserciones correctas**. Incluye registro, Google, permisos, rutas públicas/privadas, captación, avisos al asesor, bloqueos, exportación, identidad del COS, historial de pasaportes y acciones masivas.
- Una comprobación adicional del ocultamiento de capacidades en las rutas elevó la suite de seguridad a **25 pruebas, 255 aserciones correctas**.
- Sintaxis PHP de controladores, servicios, middleware, trait y migraciones nuevos o modificados: correcta. `git diff --check`: sin errores de espacios; Git avisa sobre normalización CRLF en algunos archivos existentes.
- Revisión de diseño con datos ficticios en 1440, 390 y 320 px: acceso, configuración de seguridad, formulario, CTA, selección y modal de acciones masivas. Turnstile se representó con un sustituto local de tamaño durante esta revisión visual; no se completaron desafíos reales. La integración del servidor se probó con respuestas HTTP simuladas y casos de fallo, reutilización, dominio y acción incorrectos.

No se ejecutaron migraciones sobre la base de datos de la app ni se activó Turnstile en producción. Las pruebas de características usan SQLite en memoria. El widget real necesita sus claves, una comprobación desde el dominio autorizado y la activación administrativa posterior al despliegue.

## Incidencias al ampliar la batería

La ejecución ampliada de 400 pruebas señaló cuatro errores en `CrmWebhooksTest`:

1. `test_leads_never_import_profile_create_accounts_or_change_client_data`: falta `crm_identity_reviews` en el esquema de prueba.
2. `test_qualified_client_sync_is_idempotent_and_cannot_change_access_or_payment_properties`: falta la misma tabla.
3. `test_removal_of_last_deal_stops_profile_sync_and_deleted_contact_preserves_local_account`: consulta de objeto de HubSpot respondió HTTP 414; su mock actual no cubre esa consulta.
4. `test_association_removal_rechecks_contact_instead_of_applying_the_old_payload`: falta `crm_object_associations` en el esquema de prueba.

También se detectó una expectativa antigua en `AdminUserDeleteTest`: esperaba que un administrador sin marca de superadministrador pudiera borrar una cuenta interna de proveedor. Se actualizó el fixture para comprobar la política actual, sin ampliar permisos de producción. La suite corregida está incluida en las 384 pruebas satisfactorias.

No se modificaron los servicios ni los fixtures de webhooks para resolver esos cuatro errores. Conviene completar sus migraciones y aislar todas sus llamadas al SDK antes de volver a ejecutar esa batería ampliada. No se considera verificada esa suite.

Se corrigió el aislamiento entre esquemas de prueba: Eloquent retenía entre casos su caché de columnas permitidas para asignación masiva, haciendo que atributos válidos como `owner_id` o `servicio` se descartaran según el orden de las pruebas. La corrección solo afecta a `Tests\TestCase`.

## Configuración y uso

- [Protección, registro de IP y activación de Turnstile](proteccion-registros-y-turnstile.md)
- [Selección y acciones masivas](acciones-masivas-directorio.md)
