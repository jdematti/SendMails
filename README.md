# SendMails

## Bot WhatsApp (2026-12-19)

El [manual de implementación y operación](BOT_WHATSAPP.md) describe la configuración por sucursal, el simulador, las reglas de deuda y convenios, la entrega de PDF y el piloto. El bot comienza desactivado. Requiere la migración central 20261219-1.

El ajuste del 19/12 es común a Olavarría, Pehuajó e INTERNETEAR y no requiere otra migración. Evita derivar por una factura C histórica sin autorización y verifica las cuotas antes de dar por resuelta una C autorizada asociada a un convenio cerrado. El manual registra las descargas de PDF comprobadas desde SERVERWEB.

## Emojis en las respuestas de WhatsApp (2026-12-15)

El botón de cara junto a Adjuntar abre un selector local con 86 emojis frecuentes, categorías y búsqueda en español. Se puede insertar en la posición del cursor o reemplazar el texto seleccionado. Elegir un emoji no envía el mensaje: el operador conserva el botón Enviar o Enter. También se pueden pegar emojis desde el teclado del sistema. Los símbolos se envían como texto Unicode, incluidos los compuestos y banderas.

El selector respeta el límite actual del cuadro de texto (4.096 para mensajes, 1.024 para comentarios de adjuntos), los permisos, la asignación y la ventana de respuesta existentes. Se puede recorrer con flechas, cerrar con Escape o un clic afuera y usar en móvil. No carga fuentes ni catálogos externos. La comprobación de navegador valida selección/cursor, búsqueda, ausencia de envío accidental, límites, móvil y el contenido enviado; `-InboxOnly` valida el envío simulado y la conservación exacta de los emojis en SQL.

**Fotos de perfil de clientes:** la API oficial de WhatsApp no permite consultar el avatar del usuario. SendMails mantiene las iniciales; una foto propia cargada manualmente sería una función adicional, no una sincronización con WhatsApp. Referencias: [FAQ del proveedor 360dialog](https://docs.360dialog.com/docs/support/client-faq) y [estructura oficial del webhook de mensajes](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages). Este cambio no agrega migraciones ni permisos nuevos.

## Bandeja de chats y menú ocultable (2026-12-15)

La bandeja tiene una lista de conversaciones con filas no comprimibles, avatar, nombre, resumen del último mensaje recibido, hora y contador verde de no leídos. El resumen distingue texto, fotos, documentos y otros tipos de mensaje; se consulta con un único lookup de hasta 100 eventos, sin una consulta por conversación. Al ver varias sucursales, se incluye la sucursal en el resumen. Los filtros **Todos / No leídos** respetan la lista de conversaciones autorizadas. Se mantienen la búsqueda por teléfono y el selector de sucursal.

El diseño incorpora paneles y burbujas en claro/oscuro, fondo de conversación, compositor compacto con adjuntar/enviar y crecimiento del cuadro de texto. La gestión se abre con **•••** en la cabecera: conserva Tomar, Cerrar y Reasignar con los permisos y estados existentes. Los PDF e imágenes siguen abriéndose dentro del visor. En móvil se alterna entre lista y conversación mediante **Volver a chats**.

El botón **Ocultar menú / Mostrar menú** está en la cabecera de la aplicación y permite recuperar el espacio ocupado por el sidebar en cualquier pantalla. La preferencia se conserva en ese navegador mediante almacenamiento local y se aplica antes de pintar la página; también funciona con teclado y no altera permisos ni sucursal seleccionada. En pantallas angostas se muestra como ícono con etiqueta accesible. Es independiente del menú desplegable móvil.

La regresión de superposición se reprodujo con 80 conversaciones y todas las hojas de estilo reales: los antiguos tracks de grid se comprimían al mínimo global de botón de 36px. La lista usa ahora una columna flex con filas de al menos 76px que no se encogen y desplazamiento interno. `tests/browser_whatsapp_layout.cjs` verifica los límites de cada fila y su contenido en 1920, 1366, 1024, 820, 390 y 320px, filtros, menú de gestión, tema claro/oscuro y sidebar persistido. `tests/inbox_render.php` carga el header/footer y estilos reales para evitar ocultar conflictos de CSS en las pruebas.

Validación de este cambio: pasaron los tests de layout y visor en navegador, `-InboxOnly` con SQL real aislado y `-AccessBrowser` (59 verificaciones, 50 pantallas, 11 recorridos y permisos/colas). El renderer incluye también selector de sucursal, estado del proceso y cuenta como la cabecera de producción. No se enviaron mensajes externos.

Despliegue: ejecutar `actualizar_produccion.cmd` desde el checkout de producción. Este cambio no agrega migraciones ni permisos. Los nuevos archivos `assets/css/navigation.css` y `assets/js/sidebar.js` se incluyen en el repositorio y se versionan por fecha de archivo en el header, igual que los estilos y el script de la bandeja.

## Bandeja WhatsApp: PDF e imágenes en modal (2026-12-15)

Al pulsar un PDF recibido se abre un modal dentro de la bandeja con páginas anterior/siguiente, zoom, descarga y apertura en otra pestaña. Las imágenes también se amplían dentro del modal. El visor usa Mozilla PDF.js 6.5.438 incluido en `assets/vendor/pdfjs/`, con fuentes, mapas y decodificadores locales; no requiere CDN ni instalar paquetes en producción. Estos archivos deben desplegarse junto al resto del repositorio. Apache debe servir `.mjs` como JavaScript y `.wasm` como `application/wasm`, tipos estándar de XAMPP. La biblioteca se carga solo al abrir un PDF.

Los archivos se recuperan desde Meta después de comprobar sesión, permiso de bandeja, sucursal, conversación y evento. La detección de MIME se realiza con los bytes reales: solo imágenes admitidas y documentos PDF con encabezado válido se entregan inline; el resto fuerza descarga. El visor no ejecuta JavaScript del documento, muestra errores de acceso/carga y conserva descarga/apertura externa para PDF cifrados o no compatibles. Cerrar cancela cargas, destruye el lector y libera memoria; Escape cierra y el foco vuelve al enlace del adjunto. Si Cloudflare aplica bloqueo geográfico, el webhook debe conservar una excepción para las solicitudes de Meta al host/ruta exactos; la firma HMAC con el App Secret se sigue validando en SendMails.

La conversación muestra separadores por día y hora breve, utiliza la fecha original del mensaje para webhooks demorados y conserva la posición al consultar mensajes nuevos mientras se lee más arriba. Enter envía y Shift+Enter agrega una línea. Se conservan responsables, permisos, ventana de 24 horas y demás controles de SendMails. La semejanza con WhatsApp Web es visual y de interacción; no implica sincronizar automáticamente todo el historial o todas las funciones del cliente oficial.

Pruebas: `php tests/whatsapp_inbox_media.php` comprueba tipos y presentación; `tests/run.ps1 -InboxOnly` incluye aislamiento de adjuntos y fecha de eventos demorados en SQL temporal. `node tests/browser_whatsapp_inbox.cjs` comprueba renderizado real de un PDF de dos páginas, navegación/zoom, descarga, errores, imágenes, teclado, foco, cancelación y móvil, con API simulada. Se usa Playwright con Edge, como las demás pruebas de navegador.

### Ejecutar pruebas SQL sin permisos de servicio

El arnés permite exclusivamente `.\SQLEXPRESS` (predeterminado) o la instancia aislada `(localdb)\SendMailsTests`, siempre con una base temporal `SendMails_Agility_Test_*` y autenticación Windows. No lee credenciales ni datos de la instalación. Si SQLEXPRESS está detenido, crear/iniciar la instancia local con `sqllocaldb create SendMailsTests -s` y ejecutar `tests/run.ps1 -SqlServer '(localdb)\SendMailsTests'`; agregar `-TemplateCreateOnly` o `-AccessBrowser` para las comprobaciones específicas. Se necesita PHP con PDO SQLSRV. El arnés borra su base y almacenamiento temporal al terminar. Nunca se envían mensajes ni se crean plantillas reales durante estas pruebas.

Validación 2026-12-15: pasaron la suite general completa y `-AccessBrowser` en SQL Server LocalDB real, con PHP 8.5/SQLSRV y transportes externos simulados. La revisión de navegador general completó 59 verificaciones, 50 pantallas de escritorio/móvil y 11 recorridos. Pasó también `-TemplateCreateOnly -Browser`: login y CSRF reales, guardado/recarga desde SQL, separación de sucursal y revisión obsoleta por HTTP. Los tests específicos del editor y del visor PDF pasaron con API simulada y PDF renderizado a canvas. Esto no acredita la aprobación de una plantilla ni una descarga real desde Meta; ambas usan las credenciales de producción al operar el sistema actualizado.

## Crear plantillas de WhatsApp desde SendMails (esquema 20261214-1)

En **Plantillas → WhatsApp → Nueva plantilla** se puede preparar un borrador de Campañas (MARKETING) o Facturas (UTILITY), con vista previa y ejemplos ficticios. Admite español (Argentina, general y México), inglés de EE. UU. y portugués de Brasil; encabezado fijo de texto o imagen JPG/PNG de hasta 5 MB; mensaje de hasta 1.024 caracteres; pie fijo de hasta 60 caracteres; hasta tres respuestas rápidas o dos enlaces HTTPS fijos. Los formatos especiales y enlaces variables no se incluyen en este editor.

Las variables del cuerpo son `{{1}}`, `{{2}}`… consecutivas, hasta seis. Cada una se vincula a un dato de SendMails y requiere un ejemplo ficticio para Meta. El encabezado, el pie y los botones son fijos. La imagen cargada se guarda en la base central, dentro de la sucursal, y se sube como muestra para la revisión; al preparar una campaña se elige la imagen definitiva que recibirá el cliente.

1. Completar el contenido y **Guardar borrador**. Guardar no contacta a Meta. Si se modifica el contenido, guardar otra vez antes de enviarlo.
2. Revisar la vista previa y pulsar **Enviar a revisión de Meta**. Esto crea la plantilla, pero no envía mensajes a clientes.
3. Consultar el estado en el editor. Se actualiza automáticamente mientras está abierto, con un máximo de una consulta remota por minuto por solicitud. El worker también consulta solicitudes pendientes, aun con los envíos de la sucursal detenidos. Al abrir la lista se atiende una solicitud pendiente; sin worker ni páginas abiertas no hay consultas.
4. Tras aprobar Meta, la plantilla se incorpora al catálogo local con sus variables asignadas. Sigue siendo necesario preparar, revisar y confirmar cada envío. Si Meta la rechaza, crear otro borrador con el texto corregido y otro nombre. Un cambio de categoría o contenido remoto se marca para revisión y no se habilita automáticamente desde esta solicitud.

Permisos: `templates.whatsapp.view` permite consultar; `templates.whatsapp.create` permite crear/editar borradores y cargar muestras; `templates.whatsapp.publish` permite enviar un borrador guardado a Meta y también conserva la edición remota existente. El publicador puede enviar el borrador guardado sin permiso para editarlo. El permiso nuevo de creación no se concede automáticamente a roles existentes ni al rol Usuario en una instalación nueva; asignarlo desde **Roles y permisos** o mediante excepciones por usuario. No hace falta dar acceso personal a Meta a los operadores: la conexión usa la cuenta y el token configurados en la sucursal. Se requiere `whatsapp_business_management`; para muestras de imagen también debe estar configurado el App ID.

Los borradores comprueban revisiones para evitar pisar cambios de otro operador. La creación se bloquea por cuenta Meta, nombre e idioma, incluso entre sucursales. Si hay un timeout, la solicitud queda **Por confirmar** y se busca por nombre/idioma y contenido: nunca se repite automáticamente el POST. Los errores de consulta no equivalen a un rechazo. Si cambia la cuenta Meta, se bloquea la consulta de esa solicitud.

**Despliegue:** respaldar la base central y ejecutar `actualizar_produccion.cmd` o `php migrate.php`. La migración `20261214-1` agrega `SendMail_WhatsAppTemplateCreates` y registra el permiso de creación; no crea plantillas en Meta ni agrega tareas programadas o dependencias de producción. Conservar activo el worker existente y revisar los límites PHP de carga de imágenes.

**Validación:** `php tests/whatsapp_template_create_validation.php` comprueba formatos y compatibilidad con el envío; `php tests/whatsapp_template_create_permissions.php` comprueba permisos del servidor. `tests/run.ps1 -TemplateCreateOnly` ejecuta además la integración con SQL temporal y Meta simulado. `node tests/browser_whatsapp_template_create.cjs` prueba el editor real con API simulada, sin SQL ni Meta; requiere Playwright y Edge, y permite indicar Playwright con `SENDMAILS_PLAYWRIGHT`. Estas pruebas no validan credenciales, revisión ni aprobación reales de Meta. [Referencia de creación de plantillas de Meta](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/message_templates/).

Sistema PHP para administrar plantillas HTML, clientes desde SQL Server, campanas de correo, facturas y cola de envios por sucursal.

Guia de los nuevos flujos, actualizacion y pruebas: [MEJORAS_Y_DESPLIEGUE.md](MEJORAS_Y_DESPLIEGUE.md).

## Requisitos

- PHP 8.2 o superior (64 bits).
- Extensión `pdo_sqlsrv` habilitada. Para Excel: `gd`, `zip`, `mbstring`, `dom`, `simplexml`, `xmlreader`, `xmlwriter` y las demás extensiones verificadas por Composer.
- Composer.
- SQL Server para la base central y las bases de origen. La paginacion usa ROW_NUMBER, sin depender de OFFSET/FETCH.
- Acceso a la base central `SendMails`.
- Acceso a las bases operativas de cada sucursal. Para clientes se usa `dbo.v_sendmail_clientes` cuando existe; si no existe, se usa `dbo.clientes` con columnas compatibles.

## Primer uso

1. Abrir `config_db.php`.
2. Cargar servidor, base de datos central `SendMails`, usuario y contrasena.
3. Usar `Probar conexion`.
4. Usar `Guardar conexion`.
5. Ejecutar `php migrate.php` en la carpeta del sistema para inicializar la estructura.
6. Ingresar con el usuario Admin inicial.

La conexion central se guarda en `storage/db_config.json`. Esa conexion debe apuntar a `SendMails`, donde quedan las tablas propias del sistema:

- `SendMail_Drafts`
- `SendMail_Settings`
- `SendMail_Branches`
- `SendMail_UserBranches`
- `SendMail_Templates`
- `SendMail_Campaigns`
- `SendMail_Queue`
- `SendMail_Log`
- `SendMail_Unsubscribes`
- `SendMail_EmailExclusions`
- `SendMail_Users`
- `SendMail_PasswordResets`
- `SendMail_InvoiceTemplates`
- `SendMail_InvoiceBatches`
- `SendMail_InvoiceQueue`
- `SendMail_InvoiceLog`
- `SendMail_WhatsAppTemplates`
- `SendMail_WhatsAppBatches`
- `SendMail_WhatsAppQueue`
- `SendMail_WhatsAppEvents`
- `SendMail_WhatsAppOptOuts`

Las bases de las sucursales se cargan desde `branches.php`. Esas conexiones se usan para consultar clientes/facturas y para actualizar `FacturasTel.mail_enviado` cuando corresponde. Plantillas, SMTP, colas, logs y usuarios quedan en `SendMails`, asociados a `branch_id` cuando aplica.

## Seguridad

Usuario inicial:

- usuario: `admin`
- email: `demattij@infracom.com.ar`
- rol: `Admin`

El login acepta usuario o email. Los roles disponibles son:

- `Admin`: acceso completo.
- `Usuario`: acceso a Dashboard, Clientes, Plantillas, Campanas, Cola y Logs. No puede acceder a Configuracion ni tipeando la URL.

Los usuarios nuevos creados por Admin deben cambiar su contrasena temporal al ingresar. Cada usuario tiene permisos sobre una o mas sucursales. Si tiene una sola sucursal asignada, entra directo; si tiene varias, el sistema pide seleccionar con cual trabajar. La recuperacion de contrasena usa el SMTP disponible y links con vencimiento de 60 minutos.

## Sucursales

Abrir `branches.php` para cargar o editar:

- nombre de sucursal
- servidor
- puerto
- base de datos
- usuario DB
- contrasena DB
- encriptacion y confianza de certificado
- estado activo/inactivo

Las contrasenas de sucursal se guardan cifradas en `SendMails`. El archivo `storage/branch_secret.key` contiene la clave local usada para ese cifrado y debe conservarse junto con la instalacion.

## SMTP

Abrir `smtp.php` y cargar:

- servidor
- puerto
- usuario
- contrasena
- seguridad TLS, SSL o ninguna
- email remitente
- nombre remitente
- email de respuesta
- URL publica del sistema para generar links de baja
- segundos entre cada envio

La configuracion SMTP es por sucursal activa. La fecha de la prueba SMTP y de los registros nuevos usa la zona horaria local del servidor. En Windows se toma el identificador del sistema operativo, por ejemplo `Argentina Standard Time`.

## Variables de plantillas

Las plantillas soportan:

- `{{codigo_cliente}}`
- `{{razon_social}}`
- `{{plan}}`
- `{{email}}`
- `{{telefono_movil}}`
- `{{localidad}}`
- `{{provincia}}`
- `{{url_baja}}`
- `{{unsubscribe_url}}`

Los clientes se leen desde la base de la sucursal activa. El origen preferido es `dbo.v_sendmail_clientes`; si no esta disponible, se usa `dbo.clientes`. El sistema reconoce nombres comunes de columnas como `codigo_cliente`, `razon_social`, `plan_contratado`, `email`, `telefono_movil`, `localidad` y `provincia`.

Si una plantilla de campana no incluye `{{url_baja}}` ni `{{unsubscribe_url}}`, el sistema agrega automaticamente un pie con el link de baja.

## Campanas

### Archivos adjuntos

En `Plantillas > Campañas`, al crear o editar una plantilla, la sección `Archivos adjuntos` permite seleccionar hasta 5 archivos, con un máximo de 10 MB en total. Se pueden quitar archivos existentes marcando `Quitar` y guardando la plantilla. También se respetan los límites de carga de PHP.

Los adjuntos se guardan junto con la plantilla en la base central y se copian al crear una plantilla desde otra. Se incluyen en cada email de campaña procesado por el worker. Cada lote conserva su propia copia: editar los adjuntos de la plantilla no altera los envíos pendientes ya confirmados.

`Enviar prueba` guarda primero el borrador compartido con los archivos nuevos y las bajas seleccionadas. Así se conservan los adjuntos al volver al editor, sin publicar la plantilla. Estos adjuntos corresponden al canal email.

La migración por consola incorpora la columna nullable `SendMail_Templates.attachments_json` cuando falta; las plantillas existentes siguen funcionando sin adjuntos. Para comprobar validación y composición MIME sin enviar correos ni conectar a la base: `php tests/campaign_attachments_test.php`.

Desde `send.php` se crea una campana:

- La seleccion se conserva al paginar. Se puede seleccionar la pagina o todos los resultados.
- Guardar borrador permite a otro usuario de la sucursal continuar la preparacion.
- La revision muestra destinatarios validos, exclusiones, duplicados, mensaje y adjuntos antes de confirmar.
- No se encolan clientes que ya cancelaron la suscripcion.
- Solo se encolan clientes con email valido.

Crear una campana no envia mails inmediatamente; solo deja registros pendientes en `SendMail_Queue` para la sucursal activa.

## Bajas de suscripcion

Los correos de campana incluyen un link a `unsubscribe.php` firmado por token. La pantalla es publica y pide confirmacion antes de guardar la baja en `SendMail_Unsubscribes`.

Cuando un destinatario cancela la suscripcion:

- queda excluido al revisar y confirmar nuevas campanas;
- si ya estaba pendiente en la cola, el envio se marca como `skipped`;
- la baja se aplica por email normalizado dentro de la sucursal del envio.

Para envios desde `worker.php` o tareas programadas, configurar la `URL publica del sistema` en `smtp.php`.

## Facturas

Desde `invoices.php` se listan facturas de `FacturasTel` por vencimiento, estado, SNB, email y nombre. La pantalla limita los resultados iniciales para evitar generar enlaces y tokens para miles de facturas de una vez. El sistema genera un link compatible con KratosWeb usando el cifrado de `mcript.php`, crea un envio de facturas en `SendMail_InvoiceBatches`, encola los items y permite gestionarlos desde `invoice_sends.php`.

La plantilla de facturas se edita desde el boton `Plantilla` del modulo Facturas. Soporta:

- `{{nombre}}`
- `{{email}}`
- `{{importe}}`
- `{{snb}}`
- `{{vencimiento}}`
- `{{url_factura}}`
- `{{web}}`
- `{{domicilio}}`
- `{{facebook}}`
- `{{instagram}}`
- `{{whatsapp}}`

La plantilla de facturas y el SMTP usado son los de la sucursal activa. El remitente, reply-to, BCC, dominio web, prefijo de localidad y modo test se configuran en la plantilla de facturas. Cuando un envio real finaliza correctamente se actualiza `FacturasTel.mail_enviado` y `FacturasTel.fecha_mail_enviado` en la base operativa de esa sucursal.

La clave compatible con el sistema externo de facturas se configura mediante la variable de entorno `INVOICE_CRYPTO_KEY` o el archivo local `storage/invoice_crypto.key`. Debe ser la misma clave que utiliza el sistema que abre los enlaces; no generar una nueva al instalar. Este archivo, `storage/db_config.json` y `storage/branch_secret.key` quedan excluidos de Git y deben conservarse en el respaldo privado de la instalacion. En una instalacion nueva, ejecutar `composer install` para obtener las dependencias de `composer.lock`.

El modo test de email no marca facturas reales como enviadas.

## WhatsApp Business Platform

La integracion utiliza la Cloud API oficial de Meta y una configuracion independiente por sucursal. No registra ni migra el numero existente: el alta o coexistencia del numero que ya funciona con WhatsApp Business se completa primero en Meta Business.

En `whatsapp.php`, con la sucursal activa seleccionada, cargar:

- WhatsApp Business Account ID (WABA ID)
- Phone Number ID
- token de acceso permanente
- App Secret
- Verify Token del webhook
- version de Graph API
- numero receptor de prueba

El token de acceso, App Secret y Verify Token se guardan cifrados. La pantalla informa el Callback URL que debe registrarse en Meta. La URL debe ser publica y HTTPS. Despues de probar la conexion, sincronizar las plantillas aprobadas desde Meta y configurar en `whatsapp_templates.php` el orden de sus variables.

Las plantillas `MARKETING` se ofrecen en campañas y las `UTILITY` en facturas. Para facturas, la variable `invoice_url` envia inicialmente el enlace generado por el flujo actual. El estado inicial `accepted` solo indica que Meta acepto la solicitud; `sent`, `delivered`, `read` y `failed` se actualizan con el webhook firmado.

Los celulares argentinos se normalizan al formato `549` seguido del codigo de area y numero, sin `0` ni `15`. Una respuesta `BAJA`, `STOP`, `CANCELAR`, `CANCELACION`, `NO RECIBIR` o `NO QUIERO RECIBIR` bloquea futuras campañas de WhatsApp para ese celular dentro de la sucursal. No bloquea facturas transaccionales.

## Worker

Para procesar pendientes de campanas y facturas, tanto por email como por WhatsApp, desde consola:

```powershell
php worker.php --limit=100
```

El seguimiento se consulta en `activity.php`; `queue.php` redirige alli. El worker procesa las sucursales activas alternando canales, toma el SMTP o Meta correspondiente a cada `branch_id` y conserva los intervalos entre ejecuciones. No requiere navegador ni sesion de Windows. Los endpoints antiguos de procesamiento web informan que el envio ahora es automatico.

## Actualizar produccion con doble clic

Si la instalacion existente todavia no tiene Git inicializado, copiar `inicializar_produccion.cmd` a su carpeta y ejecutarlo una sola vez. Requiere Git instalado y acceso al repositorio de GitHub. Respalda todos los archivos en `%LOCALAPPDATA%\SendMails\backups`, conserva configuracion y claves privadas, sincroniza el codigo con `main` e instala los metadatos de Git con seguimiento de `origin/main`. Los archivos de codigo que difieran se reemplazan por la version del repositorio; quedan guardados en el respaldo. No modifica las bases de datos. Si Git reconoce un repositorio existente, se detiene para no reinicializarlo. Si hay una carpeta `.git` que Git rechaza con `not a git repository`, primero la incluye en el respaldo completo y luego la mueve a `git-invalido-original` dentro de ese respaldo, sin borrarla. No modifica archivos `.git` que apunten a worktrees ni intenta resolver errores de permisos automaticamente. Despues ejecutar el actualizador para instalar dependencias. El respaldo contiene credenciales y debe mantenerse privado.

Colocar `actualizar_produccion.cmd` en la carpeta del proyecto de produccion y abrirlo con doble clic. Requiere un repositorio Git ya configurado en `main` con remoto `origin`, acceso a ese remoto y PHP disponible. Si Composer no esta en PATH, descarga una copia local en `storage/tools/composer.phar` desde getcomposer.org y verifica su SHA-256 oficial antes de ejecutarla. No requiere instalar Composer globalmente; la primera descarga necesita acceso a Internet. Usa PHP de `C:\xampp\php` si existe, o el disponible en PATH.

El actualizador comprueba cambios locales, consulta el remoto y solo permite avanzar sin merges ni sobrescrituras forzadas. Conserva la clave de facturas de versiones antiguas en el archivo privado antes de actualizar, y ejecuta `composer install --no-dev`. Si la clave ya no esta en el codigo ni configurada localmente, hay que copiar `storage/invoice_crypto.key` desde el respaldo privado. La ventana permanece abierta mostrando el resultado. Las migraciones se ejecutan explicitamente con `php migrate.php`, incluidas en la nueva version del CMD. La aplicacion no ejecuta DDL al navegar. El actualizador solicita elevacion, activa mantenimiento, respalda archivos, espera a que no haya un worker activo y configura la tarea como SYSTEM cada minuto. Si falla, permanece en mantenimiento hasta completar los pasos. Para esta primera actualizacion hay que copiar el nuevo CMD antes de ejecutarlo; ver la guia enlazada al inicio.

## Tarea programada en Windows

En produccion, desde PowerShell:

```powershell
cd C:\xampp\htdocs\SendMails
powershell -ExecutionPolicy Bypass -File .\install_scheduled_task.ps1 -IntervalMinutes 1 -Limit 1000
```

La tarea se registra con permisos administrativos bajo SYSTEM y funciona sin sesion iniciada. Ejecuta `run_worker.ps1`, que llama a `worker.php --drain` hasta agotar los pendientes disponibles de las sucursales habilitadas, respetando los intervalos por sucursal y canal. En este modo no se aplica `-Limit` ni un limite de tiempo. Los pendientes programados para el futuro se procesan en una proxima ejecucion. El bloqueo exclusivo se conserva durante toda la corrida; la tarea usa `IgnoreNew` y no tiene limite de duracion. Mantenimiento o detener una sucursal siguen interrumpiendo el procesamiento despues del envio en curso. Es necesario volver a ejecutar `install_scheduled_task.ps1` como administrador en el servidor para quitar el anterior limite de 10 minutos. Se escriben logs en `storage\logs`; el estado reciente se guarda en `storage/worker-status.json` y se muestra en Inicio y Seguimiento. Para ejecuciones manuales acotadas siguen disponibles `php worker.php --limit=100 --max-seconds=55`.

Para ejecutar una corrida manual:

```powershell
powershell -ExecutionPolicy Bypass -File .\run_worker.ps1 -Limit 1000
```
"# SendMails" 


## Roles configurables y excepciones por usuario

Desde la versión de esquema `20261209-3`, **Configuración → Roles y permisos** permite crear, duplicar y editar roles. En **Usuarios → Editar**, se asigna un rol y se eligen excepciones por acción: **Heredar**, **Permitir** o **Denegar**. La pantalla muestra el permiso efectivo y su origen antes de guardar. El mismo perfil se aplica en todas las sucursales asignadas; tener un permiso no agrega acceso a otra sucursal.

Los permisos separan preparación, envío, programación y control de lotes; campañas/facturas y email/WhatsApp tienen controles independientes. Las comprobaciones se realizan en el servidor, incluso al confirmar borradores compartidos y al invocar directamente las APIs. Las rutas privadas nuevas quedan denegadas hasta incorporarlas al catálogo de acceso. Los permisos se vuelven a cargar en cada petición.

Los usuarios `Admin` actuales conservan su condición de administradores protegidos, con acceso total y sin excepciones. No se puede desactivar o degradar al último administrador activo. Los administradores delegados solo pueden gestionar permisos que poseen y usuarios de sus sucursales; no pueden modificar administradores protegidos. El permiso para administrar usuarios permite asignar roles existentes; administrar roles es un permiso separado.

La migración conserva los accesos actuales: asigna a los usuarios comunes un rol configurable `Usuario` con los permisos operativos existentes. No lo vuelve a completar al repetir una migración. A partir de esa base se pueden crear perfiles más restringidos. Las modificaciones de roles, asignaciones, excepciones y datos de usuario se registran en `dbo.SendMail_AccessAudit`, sin contraseñas ni hashes. La auditoría almacena actor, fecha y valores anteriores/nuevos.

Para activar la actualización, ejecutar `php migrate.php` con `pdo_sqlsrv` habilitado, o el actualizador habitual. Respaldar la base antes de actualizar; una reversión del código requiere restaurar también una versión compatible del esquema. La implementación no ejecuta migraciones automáticamente desde la web.

Validación: `tests/run.ps1 -AccessOnly` comprueba las reglas con una base temporal; `tests/run.ps1 -AccessBrowser` ejecuta integración, compatibilidad de pantallas, roles/excepciones y los flujos de worker/WhatsApp; `tests/run.ps1 -Smoke` incluye el recorrido de roles, excepciones, bloqueo por URL/API y actualización de una sesión existente en `tests/browser_access.cjs`. El entorno de pruebas deshabilita transportes externos. Si PHP CLI no tiene SQL Server habilitado, configurar la extensión compatible con su versión antes de ejecutar la suite; `SENDMAILS_PLAYWRIGHT` acepta la ruta de un paquete Playwright externo al repositorio.

Corrección de compatibilidad `20261209-2`: si una instalación antigua no tiene clave primaria ni índice único sobre `SendMail_Users.id`, la migración valida los IDs y crea un índice único antes de agregar las claves externas de permisos. Conserva los IDs, usuarios y contraseñas. Si encuentra IDs duplicados o nulos, se detiene sin corregirlos automáticamente. Si falló la actualización por falta de clave candidata en usuarios, volver a ejecutar `actualizar_produccion.cmd` después de descargar esta corrección; el actualizador obtiene los cambios incluso con mantenimiento activo.


### Lectura compartida de WhatsApp por sucursal

Desde el esquema `20261209-3`, abrir una conversación con la pestaña visible marca sus mensajes como leídos para todos los usuarios con acceso a esa sucursal. Se actualizan el contador del chat y el contador general; las demás sesiones lo reflejan en el siguiente refresco automático, normalmente dentro de 8 segundos mientras están visibles. Un mensaje nuevo vuelve a quedar pendiente para todos. La lectura no modifica otras sucursales, aunque compartan el mismo teléfono, ni equivale a tomar o cerrar la conversación.

La migración crea `SendMail_WhatsAppBranchReads` y toma, por sucursal/teléfono, el mayor mensaje leído del historial individual. Conserva la tabla histórica y no vuelve a importarla en migraciones posteriores. Los permisos y asignaciones de sucursales se mantienen. Publicar con el actualizador habitual; requiere migración. Verificación focalizada: `tests/run.ps1 -InboxOnly` (base temporal, sin envíos externos).


## Contactos potenciales y campañas (esquema 20261209-4)

La página **Contactos potenciales** del menú mantiene una agenda central separada de los clientes de las bases operativas. Cada contacto pertenece a una sucursal y puede tener nombre (opcional), teléfono, email, etiquetas, origen, observaciones, estado activo y autorización independiente para email/WhatsApp. Se requiere al menos teléfono o email. Los teléfonos se guardan en formato internacional con `+`; para otro país se debe indicar su código explícitamente. Los emails se normalizan a minúsculas. No se permite repetir email ni teléfono entre potenciales de la misma sucursal; la importación omite duplicados y no actualiza ni reactiva registros existentes.

**Permisos:** `prospects.view` permite consultar y seleccionar; `prospects.create`, crear manualmente; `prospects.edit`, editar datos/autorizaciones/estado; `prospects.import`, importar. Las páginas requieren además consulta. Los permisos nuevos no se conceden automáticamente a los roles existentes ni al rol Usuario inicial; Admin protegido conserva acceso total. Un administrador debe habilitarlos en **Roles y permisos** o mediante excepciones por usuario. Preparar y enviar siguen requiriendo los permisos de campaña/canal existentes.

**Carga manual:** abrir Nuevo contacto, completar teléfono o email, registrar origen y autorizaciones y guardar. Sin nombre se usa teléfono/email. Desactivar conserva el contacto y lo excluye de nuevas campañas. La edición detecta cambios concurrentes. No se permite eliminar una sucursal con potenciales asociados.

**Importación:** admite CSV (coma, punto y coma o tabulador), XLSX y XLS. Máximo 5 MB y 5.000 filas de datos; también aplica el límite de carga de PHP. Excel usa la primera hoja (hasta 52 columnas), no evalúa ni acepta fórmulas y limita el tamaño descomprimido. Los teléfonos deben guardarse como texto para no perder códigos/ceros. Encabezados recomendados: `nombre,email,telefono,etiquetas,origen,observaciones,autoriza_email,autoriza_whatsapp`. Solo una columna de teléfono o email es obligatoria. Las autorizaciones aceptan sí/no, 1/0, true/false; sin autorización el canal queda deshabilitado. Los valores globales del formulario solo se usan si falta la columna correspondiente.

La vista previa muestra nuevos válidos, duplicados y errores por fila (hasta 100 errores y 30 contactos de muestra). No escribe contactos. La confirmación guarda todos los válidos en una transacción; la vista previa está vinculada a sesión, usuario y sucursal y vence en 15 minutos. Los duplicados sobrevenidos al confirmar se omiten. Los archivos subidos no se conservan en la aplicación. El lector Excel es [PhpSpreadsheet](https://phpspreadsheet.readthedocs.io/en/stable/topics/reading-files/), fijado en Composer con plataforma PHP 8.2.12.

**Campañas:** desde la agenda, Crear campaña con potenciales conserva los filtros de búsqueda/etiqueta. También se puede elegir Contactos potenciales en Destinatarios del compositor. La búsqueda muestra activos habilitados para el canal elegido. Al cambiar de origen se vacía la selección; no se mezclan IDs de clientes y potenciales. Se admite selección por página o todos los resultados (hasta 20.000). Para esta fuente no se agregan emails manuales. La revisión descuenta contactos sin autorización, bajas/exclusiones y duplicados, y permite los envíos de email, WhatsApp o ambos con las plantillas y programación existentes.

Se revalidan permisos, sucursal, estado y versión de contactos al confirmar. Si cambió un contacto o una autorización después de revisar, se debe revisar otra vez. El worker vuelve a comprobar autorización, estado y dirección de los potenciales antes de entregar cada pendiente; una revocación también omite los pendientes ya encolados. Los destinatarios conservan `prospect:<id>` y sus datos en el historial/snapshot del envío. No se consulta la base operativa de clientes al abrir o buscar campañas de potenciales.

**Actualización:** respaldar la base y ejecutar `actualizar_produccion.cmd`; incluye Composer y la migración `20261209-4`, que crea `SendMail_Prospects` y sus índices sin modificar clientes ni usuarios existentes. Si faltan extensiones PHP, Composer lo indicará y el sitio permanecerá en mantenimiento hasta completar el actualizador. Las pruebas usan datos temporales y transportes deshabilitados: `tests/run.ps1 -ProspectsOnly`, `-AccessBrowser` o la suite `-Smoke`.

PHPMailer se actualizó de 6.10.0 a 7.5.0 para resolver los ocho avisos detectados. `composer.json` requiere `^7.4` y el lock fija 7.5.0. La auditoría de Composer posterior a esta actualización no informa avisos de seguridad.


## Actualización de PHPMailer (2026-12-09)

La actualización conserva el transporte SMTP, sus opciones y las credenciales existentes; no requirió cambios de compatibilidad en `MailerService` ni cambios de esquema. Publicar con `actualizar_produccion.cmd`, que instala las dependencias del lock. No es necesario ejecutar `composer update` en producción.

Validación focalizada: `tests/run.ps1 -MailOnly`. Comprueba MIME y adjuntos, aislamiento al reutilizar el mailer, integración con base temporal, campañas de clientes/potenciales, facturas (incluido modo prueba), worker y compatibilidad WhatsApp. `python tests/smtp_transport_test.py` prueba además SMTP real contra un receptor efímero en `127.0.0.1`: autenticación ficticia, UTF-8, BCC, Reply-To, List-Unsubscribe, adjuntos e imágenes inline, conexión persistente, rechazo sin reintento y recuperación. El receptor no reenvía correo ni consulta credenciales de la aplicación. Estas pruebas no validan la entrega a un proveedor externo ni su negociación TLS real.


## Vista previa de WhatsApp e imagen por campaña (2026-12-09)

En una campaña solo WhatsApp, la revisión no carga ni muestra asunto, HTML, adjuntos o datos de prueba de email. Los envíos mixtos conservan las dos revisiones. La vista previa de WhatsApp representa una burbuja con imagen, encabezado, cuerpo personalizado para el primer destinatario, pie, hora programada de ejemplo y botones no interactivos. El texto se construye con los mismos parámetros que el payload de Meta y se muestra sin ejecutar HTML; admite formato básico de WhatsApp. La representación es orientativa y puede variar según el dispositivo.

Para cambiar la imagen en cada campaña:

1. Usar en Meta una plantilla aprobada con encabezado de tipo **Imagen** y sincronizarla en SendMails. La imagen de muestra usada al aprobar la plantilla no se toma automáticamente como imagen del envío.
2. En el paso Mensaje, seleccionar el archivo desde la computadora en **Imagen de esta campaña de WhatsApp**: JPG/PNG de hasta 5 MB (también rigen los límites de carga de PHP). Se conserva al guardar el borrador y se muestra en la revisión. No necesita una URL pública. Como alternativa, se puede desplegar el campo de URL HTTPS; no se pueden combinar ambas opciones.
3. Revisar y confirmar. La imagen local queda guardada en la base central y vinculada a la sucursal y al tipo de envío. El worker la sube a Meta al enviar, reutilizando el identificador durante 24 horas para la misma cuenta. La vista previa privada requiere sesión y permiso de preparación; no publica el archivo.

La imagen local y los valores del texto quedan fijados en el snapshot del lote confirmado. Se conserva el archivo para borradores, pendientes e historial; los respaldos de la base central incluyen estas imágenes. Los envíos anteriores y la alternativa de URL mantienen su compatibilidad; una imagen remota debe seguir disponible sin reemplazarse hasta terminar el envío.

### Texto personalizable por campaña

En el modo de variables se conserva el texto fijo aprobado. Para reutilizar esa estructura sin nuevas revisiones, crear y aprobar una vez en Meta una plantilla MARKETING reutilizable con encabezado Imagen y variables con nombre, por ejemplo `promocion`, `detalle`, `precio` y `vigencia`, dentro de un texto fijo adecuado. Luego sincronizar las plantillas en SendMails. En el compositor se muestran los campos variables de la plantilla elegida y se pueden completar para cada campaña; los campos vacíos conservan el dato automático del destinatario cuando exista. Los valores admiten hasta 1.024 caracteres, sin saltos de línea. Si se cambia la estructura de una plantilla existente, revisar también su mapeo de variables en Plantillas WhatsApp. La aprobación depende de Meta.

**Publicación:** respaldar la base central y ejecutar `actualizar_produccion.cmd`. La migración `20261209-5` crea `SendMail_CampaignMedia`; no modifica mensajes ya confirmados. No requiere instalar dependencias nuevas. Verificar que los límites `upload_max_filesize` y `post_max_size` de PHP permitan la carga deseada.

Pruebas: `tests/run.ps1 -CampaignMediaOnly` valida archivos, aislamiento por sucursal/permisos, snapshots y subida/caché de Meta simulada. `-AccessBrowser` agrega carga local real en navegador, borradores, texto variable y vista previa privada, además de la compatibilidad de canales. No envía mensajes reales a Meta. Referencia: [plantillas con medios de Meta](https://www.postman.com/meta/whatsapp-business-platform/request/2qbotrb/send-message-template-media).

## Editar el texto completo de WhatsApp y solicitar aprobación (esquema 20261209-6)

Se conservan dos modos en Mensaje: **Usar plantilla y completar variables**, y **Editar texto completo y solicitar aprobación en Meta**. El segundo admite un cuerpo final de hasta 1.024 caracteres, con párrafos y saltos de línea, sin marcadores de variables. No cambia el nombre, idioma, encabezado, pie ni botones de la plantilla. Para encabezado Imagen se exige un archivo local como muestra de revisión y el App ID configurado en WhatsApp / Meta. La imagen elegida se sigue enviando con el mecanismo privado de campañas.

1. Seleccionar la plantilla de marketing, elegir el modo de texto completo y escribir el mensaje final. Guardar el borrador.
2. Pulsar **Solicitar aprobación en Meta**. El token necesita el permiso de Meta `whatsapp_business_management`, además de los permisos usados para envíos/carga de medios. En SendMails se exige el nuevo permiso **Plantillas WhatsApp → Modificar texto en Meta** (`templates.whatsapp.publish`), no concedido automáticamente a roles existentes. Admin protegido lo posee.
3. La solicitud y el borrador quedan guardados. Se puede cerrar el navegador y continuar el borrador luego. El estado se consulta automáticamente; **Consultar aprobación** permite actualizarlo de inmediato. El estado no se supone aprobado por haber recibido éxito al editar; se consulta a Meta y se compara el contenido completo.
4. Cuando figure aprobado, pulsar **Revisar envío** y después **Confirmar y programar**. Mientras esté pendiente, rechazado, bloqueado o tenga otro texto, no se puede confirmar ni crear la cola. No se confirma automáticamente tras la aprobación. Esto también evita que un envío mixto entregue email antes de que se apruebe WhatsApp.

**Alcance compartido:** se edita la misma plantilla remota. Puede afectar a otras sucursales que usen esa cuenta/plantilla; se bloquea la edición si tiene campañas pendientes, programadas, en procesamiento o pausadas en cualquier sucursal de esta instalación. Se usan bloqueos comunes para edición, confirmación y envío. El worker vuelve a comprobar aprobación y contenido para las plantillas gestionadas por este flujo; si Meta cambió externamente, el mensaje falla sin enviarse. La instalación no puede bloquear modificaciones hechas directamente en Meta u otras aplicaciones.

Las solicitudes conservan historial y una versión vigente. Repetir una solicitud pendiente con el mismo texto recupera la anterior sin volver a editar Meta. Si hay un timeout incierto, consultar el estado antes de reintentar. **Descartar solicitud local** permite abandonar el seguimiento local; no revierte el texto ni cancela la revisión en Meta. Una nueva edición sigue sujeta al estado y límites que imponga Meta. Los formatos especiales de plantilla se deben editar desde Meta.

**Publicación:** respaldar la base central y ejecutar `actualizar_produccion.cmd`. La migración `20261209-6` agrega `SendMail_WhatsAppTemplateEdits` y registra el nuevo permiso; no crea ni modifica plantillas remotas al migrar. No hay dependencias nuevas. Asignar el permiso de publicación a los roles autorizados y comprobar App ID/permisos del token.

Validación: `tests/run.ps1 -TemplateEditOnly` usa SQL temporal y Meta simulado para solicitud, aprobación/rechazo, timeout, permisos, snapshots y protección de campañas. `-WhatsAppBrowserOnly` comprueba el compositor, borradores, ambos modos y worker; `-AccessBrowser` suma el recorrido general de permisos y pantallas. La aceptación de una plantilla y los límites de edición dependen de Meta; no se realiza publicación ni envío real en estas pruebas. [Documentación de edición de plantillas](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/template-management).

## Consulta automática y avisos de plantillas Meta (esquema 20261209-7)

SendMails consulta automáticamente las solicitudes vigentes en estado pendiente, enviándose o incierto. El navegador comprueba los avisos cada 30 segundos en las pantallas con sucursal seleccionada y permiso `campaign.prepare`; también actualiza el estado del compositor sin guardar ni cambiar el borrador. El servidor limita las consultas automáticas de Meta a una por solicitud cada 60 segundos y atiende una solicitud vencida por sucursal/ciclo, dando prioridad a las menos recientemente consultadas. Varias pestañas comparten ese límite y los bloqueos de plantilla.

El worker existente consulta también antes de comprobar si están habilitados los envíos. Así puede detectar aprobaciones/rechazos aunque el proceso de envíos de esa sucursal esté detenido y no haya navegadores abiertos; la tarea programada del worker debe seguir ejecutándose. Sin worker, la consulta se retoma al abrir SendMails. El mantenimiento del sistema suspende ambos mecanismos.

Al confirmar Meta el resultado del contenido solicitado, se muestra un aviso persistente con el nombre de la plantilla y el resultado. Solo lo ven usuarios con permiso para preparar campañas de esa sucursal. Cada usuario puede **Descartar aviso** sin ocultárselo a otros; el descarte se conserva al cerrar sesión y una nueva transición genera otro aviso. El botón permite volver al compositor y continuar el borrador. Una aprobación no confirma ni envía la campaña: todavía se requiere revisar y confirmar. Los errores de conexión/configuración mantienen la solicitud pendiente y se reintentan; nunca se interpretan como rechazo.

Publicación: respaldar la base y ejecutar `actualizar_produccion.cmd`. La migración `20261209-7` agrega versión de aviso a las solicitudes y `SendMail_WhatsAppTemplateNoticeReads` para los descartes por usuario. No agrega dependencias ni tareas programadas nuevas. Conservar activa la tarea existente SendMails Worker y los permisos de Meta configurados para consultar plantillas.

Validación: `tests/run.ps1 -WhatsAppBrowserOnly` cubre consulta automática, reintentos, frecuencia, avisos por usuario, aprobación/rechazo en navegador, ambos modos de texto y worker, con SQL temporal y Meta simulado. No valida un cambio de estado real en Meta.
