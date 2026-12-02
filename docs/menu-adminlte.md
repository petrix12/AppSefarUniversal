# Navegación administrativa

El menú de AdminLTE se organiza por áreas de trabajo. Cada cuenta ve únicamente las opciones que permiten sus permisos actuales. La navegación de clientes conserva sus destinos y condiciones originales.

| Área | Contenido principal |
| --- | --- |
| Clientes y COS | Clientes y expedientes, exportaciones, bloqueos y alertas. |
| CRM | Leads, actividades, ventas pendientes, presupuestos, propuestas y referidos. |
| Trabajo interno | Tableros Kanban y gestión de tareas. |
| Agenda y consultas | Calendario de Kalendia, consultas y precios, calendarios anteriores. |
| Finanzas | Cartera y certificados, revisión de pagos, facturas, comprobantes y Stripe. |
| Servicios y difusión | Catálogo de servicios, cupones, Banca Online 2026, email marketing y noticias. |
| Genealogía y documentos | Expedientes, familiares, GEDCOM, Onidex, materiales y archivo documental. |
| Integraciones | Sincronización CRM, Teamleader, responsables de HubSpot, Monday, conexiones y API. |
| Configuración | Usuarios y permisos, superadmins, IA, configuración del COS, informes, catálogos, mantenimiento y diagnóstico. |

## Accesos que cambiaron de ubicación

- **Stripe:** Finanzas → Stripe → Verificar pagos / Historial de pagos.
- **Kalendia:** Agenda y consultas → Calendario de Kalendia / Consultas y precios.
- **Modelos de OpenRouter:** Configuración → Inteligencia artificial → Modelos de IA.
- **Roles, permisos y auditoría de accesos:** Configuración → Usuarios y permisos.
- **Herramientas de pruebas existentes:** Configuración → Pruebas y diagnóstico.

El buscador admite nombres de proveedores: `Stripe`, `Kalendia` y `OpenRouter`. Las etiquetas auxiliares de búsqueda se declaran mediante `data.search` en `config/adminlte.php` y se leen desde `public/js/admin-shell.js`.

Se unificaron los accesos repetidos al listado de clientes y a propuestas. Se retiraron las entradas de plantilla sin destino funcional; se conservaron los 101 destinos funcionales existentes. La revisión de pagos mantiene su apertura externa al COS.

## Permisos y mantenimiento

La configuración continúa en `config/adminlte.php`. Las claves `clients`, `crm`, `work`, `agenda`, `finance`, `services`, `genealogy-documents`, `integrations` y `settings` identifican las nueve áreas.

Los gates existentes de cada destino se conservan: Leads, actividades y presupuestos continúan limitados a `administrador`; propuestas a `administrador` o `coordventas`; referidos a `administrador`; ventas pendientes a `notCliente`; Kanban y tareas mantienen sus permisos de tarea. Los grupos nuevos no conceden permisos a las rutas. Los gates `menu.clients` y `menu.payment-receipts` mantienen sus reglas. Las pruebas cubren estos casos, los destinos GET, los enlaces duplicados y la separación del portal de clientes.

La sección superior **CRM** reúne la gestión comercial. Sus opciones tienen como máximo tres niveles de menú, contando el área y el grupo de presupuestos. **Trabajo interno** contiene Kanban y tareas. Los negocios se gestionan a través del COS.

## Seguimiento de leads

En **CRM → Leads CRM**, las vistas Todos los leads, Mis leads y Sin asignar permiten trabajar la cartera por responsable. Los filtros combinan búsqueda, origen, etapa, estado y seguimientos vencidos, de hoy, próximos o sin fecha pendiente. Se muestran primero los seguimientos pendientes más antiguos. Cada lead aparece una vez aunque tenga varias actividades.

**Ver ficha** reúne contacto, responsable, actividades y presupuestos del lead. Sus dos historiales tienen paginación independiente. Registrar una actividad con fecha de seguimiento programa la próxima acción. **Completar seguimiento** conserva la fecha prevista y registra cuándo se completó. Reprogramar esa fecha vuelve a dejarlo pendiente. Una pestaña con una fecha anterior debe actualizar la ficha antes de completarlo.

Las fechas se muestran en la zona seleccionada o detectada en el navegador. El filtro Hoy usa los límites de ese día local. El formulario de actividades convierte los horarios a la zona de almacenamiento de la App. Estos accesos usan el permiso administrativo existente del CRM.

Se conservaron el tema, los iconos, el acordeón y los componentes actuales de AdminLTE. Esta reorganización da ubicación a las herramientas existentes de Stripe y Kalendia; la ampliación de su administración desde la App requiere su propia implementación.

Los históricos de España se consultan desde **Finanzas → Stripe → España · Solo consulta** y **Finanzas → PayPal España · Histórico**. Exigen administrador interno y mantienen bloqueadas las escrituras, incluso para superadmins. Sus credenciales opcionales no reemplazan las de las cuentas activas; véase [la guía de integraciones](stripe-kalendia-administracion.md).

## Despliegue

Subir el código y los recursos actualizados, incluidos `public/css/crm-leads.css` y `public/js/crm-leads.js`, y ejecutar en la carpeta Laravel:

```bash
php artisan migrate --path=database/migrations/2026_12_02_120000_add_follow_up_completion_to_crm_activities.php
php artisan config:clear
```

La migración añade únicamente `crm_activities.follow_up_completed_at`, con valor inicial nulo. Requiere las tablas CRM existentes. Las variables actuales son suficientes. Recargar el navegador para cargar el JavaScript actualizado.
