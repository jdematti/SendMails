# Bot de WhatsApp para SendMails

## Saludo automático y aviso de audio

En **Bot WhatsApp → Configuración → Respuestas automáticas de la sucursal**, quienes administran Meta pueden editar y activar cada respuesta por separado. Guardá la configuración en cada sucursal. Ambos avisos vienen habilitados por defecto, incluso para sucursales sin configuración previa.

- **Saludo.** Se aplica con el bot apagado y a teléfonos fuera del piloto. No interrumpe chats tomados por un operador ni derivados a atención humana. Por defecto se envía como máximo una vez cada 24 horas por teléfono y sucursal. Se puede elegir cada mensaje u otro intervalo. La frecuencia se cuenta desde el último saludo registrado en la cola.
- **Horario de atención.** Escribí los días y el horario en el campo de la sucursal. El texto reemplaza {{horario}} en el saludo. Si el campo queda vacío, se omite la línea completa que contiene la variable. Mantenela en un renglón separado. El horario también se usa en la derivación del bot y no restringe las horas de envío.
- **Audios.** Cada nota de voz o audio recibe solo el aviso de texto, aun con el bot activo o un operador asignado. Si se desactiva este aviso, el audio queda en la bandeja sin respuesta automática. La sesión del bot se conserva.
- **Seguimiento.** Los avisos aparecen como Respuesta automática en el chat. Comparten la cola y la pausa del proceso, respetan la exclusión por comandos de baja y no reenvían el mismo evento de Meta. No se envían avisos para eventos de más de 15 minutos.

## Respuestas rápidas de la bandeja

En una conversación tomada y dentro de la ventana de respuesta, pulsá **⚡** junto al mensaje o escribí **/**. Buscá por texto o atajo. Las coincidencias con el último mensaje recibido aparecen primero. Revisá la respuesta, elegí **Insertar borrador** y ajustá el texto en el chat antes de enviar. Se inserta donde está el cursor o reemplaza la selección. Podés cerrar con Escape.

Los 13 atajos iniciales son /recibido, /factura, /pendiente, /comprobante, /acreditado, /reconexion, /soporte, /tercero, /linea, /recordatorio, /audio, /reclamo y /clave. Confirmá que un pago está acreditado o una orden fue ingresada antes de usar una respuesta que lo afirme.

Con permiso para gestionar conversaciones de otros, abrí **⚡ Respuestas** en el panel de chats. Elegí la sucursal, editá una respuesta o creá una nueva. Podés configurar el atajo, el título, las palabras para sugerirla, el texto, la activación y el aviso de PDF. Los cambios se guardan por sucursal en la configuración existente. Las ediciones de un borrador individual no cambian la plantilla.

**Consultar datos del cliente** requiere permisos para consultar clientes y facturas. Solo se ofrecen datos si el teléfono coincide con un único titular y una única línea activa, sin inconsistencias. Verificá que el destinatario esté autorizado. Elegí el comprobante correspondiente y pulsá **Aplicar datos**. {{periodo}} y {{periodo_pagado}} usan el mes de emisión de la factura pendiente y pagada respectivamente. {{vencimiento}} e {{importe}} corresponden al vencimiento aplicable según la consulta de deuda. {{referencia}} se completa manualmente. Si la consulta falla o hay varias líneas, editá los campos manualmente.

El envío se bloquea si quedan variables entre llaves. La opción de aviso de PDF pide confirmación si falta el adjunto. El archivo debe adjuntarse manualmente.

## Diagnóstico de envíos de WhatsApp

En **Seguimiento de envíos → Destinatarios y resultados**, filtrá por **Fallido**. Abrí **Ver detalle y recomendación** para consultar el motivo en español y el texto original de Meta. La descarga de destinatarios incluye los diagnósticos de todas las páginas filtradas. Los códigos 131026, 130472 y 131049 tienen recomendaciones específicas. Ante otros códigos se conserva el detalle disponible sin deducir una causa. Ver la [referencia de errores](https://docs.360dialog.com/docs/support/api-error-message-list).

**Historial de fallos** busca el mismo teléfono en campañas y facturas de la sucursal actual. Elegí **Todos** en el estado para revisar también entregas. Los conteos usan el historial conservado en SendMails, incluso si la vista está filtrada. La purga de registros puede reducirlos.

El aviso **Posible número sin WhatsApp** requiere 131026 en dos o más campañas distintas desde la última entrega o lectura confirmada. Varios mensajes de la misma campaña cuentan una vez. Una entrega posterior reinicia el conteo. El aviso es orientativo. No genera exclusiones, cambios de estado ni reenvíos. Los eventos anteriores se interpretan al consultar la grilla o descargar el archivo, sin migración.

## Alcance y activación

El bot empieza desactivado en cada sucursal. El despliegue no debe habilitarlo automáticamente. El webhook guarda el mensaje, devuelve el acuse a Meta e inicia la respuesta para ese chat en la misma petición PHP. Respeta la pausa del worker, el mantenimiento y la atención humana. Procesa hasta cinco entradas por chat y deja de iniciar nuevas tras 15 segundos. La tarea programada recoge los pendientes como respaldo. Enviar mensajes desde el bot requiere la misma configuración de Meta que responder desde la bandeja.

1. Respaldar la base central y desplegar todos los archivos juntos. Ejecutar la migración normal con `php migrate.php` en el entorno de destino. La versión es `20261219-1`. El control de versión de SendMails impide usar la aplicación con este código si falta la migración. Coordinar la actualización de todas las instancias que compartan la base central. El proceso agrega cuatro tablas centrales en instalaciones sin bot. No requiere cambios en las bases comerciales.
2. Verificar conectividad desde el servidor de producción con la base central, la sucursal y su portal HTTPS. Configurar un número receptor de Meta inequívoco por sucursal, firma del webhook, SMTP de la sucursal y claves de cifrado de SendMails. No copiar IP, contraseñas ni claves en los fuentes.
3. Mantener habilitado el worker y conservar la tarea programada. Para verificar el procesamiento inmediato, comparar la hora de entrada en la cola con la respuesta de la bandeja y el evento de entrega de Meta. El bot descarta el procesamiento automático de entradas de más de 15 minutos y las deja para revisión. La atención manual conserva la validación de ventana de la bandeja.
4. Seleccionar sucursal y entrar a **Bot WhatsApp**. La consulta del panel y del simulador exige `inbox.view`. La configuración exige además `admin.meta`. Asignar los permisos de toma, respuesta y cierre a los operadores. El acceso no se extiende a sucursales ajenas.
5. Configurar bienvenida, mensajes de derivación, horarios y medios de pago. Los horarios se comunican al derivar. La atención automática sigue disponible fuera de horario. El orden predeterminado es `1234567890`. Omitir un dígito oculta y deshabilita esa opción. Asesor y salida permanecen disponibles.
6. La vista inicial **WhatsApp real** usa los mensajes y botones de deuda y convenios de `WhatsAppBot::messages`. El resumen, cada factura y cada convenio de la página son mensajes independientes. **Descargar PDF** pide el documento en el chat. Cada envío se registra por separado. Si falla un envío posterior, revisar qué se entregó antes de reintentar. **Enriquecida** conserva las tarjetas y descargas directas. Cambiar de vista no reinicia la consulta. La fuente de datos se elige por separado. La presentación del teléfono puede variar.

   En **Demo**, el simulador inicia con «Hola». Probá 28.456.789 para un servicio, 30.123.456 para dos o 30-71234567-1 para 154 servicios en 39 domicilios. También podés tocar 123456 y «Ver opciones» para abrir la lista interactiva, o escribí el número de opción. Probá consultar deuda, volver al menú y descargar la última factura. Para informar un pago usá 2, 1 y «Adjuntar comprobante». Reiniciá para probar la línea 654321 sin deuda. Los accesos rápidos debajo del chat simulan texto del cliente. El PDF y el comprobante son representaciones sin archivos reales. La vista aproxima WhatsApp con datos ficticios al 16/12/2026, sin accesos comerciales ni envíos. La configuración se aplica después de guardar.
7. En **Datos de la sucursal**, ingresá un DNI, CUIT o línea de la sucursal activa, seleccioná el servicio si corresponde y tocá **Ver opciones**. Usá 1 para deuda, 5 para convenios y FACTURAS para seleccionar y descargar una factura real. Requiere `inbox.view`, `clients.view`, `invoice.view` e `invoice.prepare`. La descarga requiere además `invoice.export` y conectividad con el portal de facturas. Si la línea tiene más de un titular o no se encuentra, no se abre la cuenta.

   El operador usa sus permisos de consulta en la sucursal. En WhatsApp se valida el celular de cada ficha. Las consultas comerciales son de lectura. El simulador no encola mensajes, no envía códigos, no registra pagos ni solicita convenios. Los comprobantes y derivaciones siguen siendo simulados. Cada descarga revalida la línea, el titular y la factura autorizada. El chat se separa por usuario, sucursal y modo. Reiniciar invalida las descargas del chat. Cerrá sesión al terminar y protegé los PDF descargados.

8. Seleccionar **Piloto** con números autorizados separados por comas. El piloto sí usa transportes reales. Comenzar por Pehuajó. Comprobar identidad, entrega SMTP, recepción y lectura de PDF, conciliación de los importes con caja, comprobante y toma del chat. Verificar que otro número fuera de la lista siga con atención manual.
9. Pasar a **Activo** con la confirmación del formulario solo después de validar la sucursal. Para detenerlo elegir **Desactivado**. Cambiar de modo o lista descarta las entradas pendientes y reinicia las sesiones automáticas. Un envío ya iniciado puede terminar. Las derivaciones humanas permanecen hasta el cierre.

## Constructor de conversaciones

En **Bot WhatsApp → Constructor de conversaciones** elegí la sucursal de destino antes de editar. La versión central 20261219-1 suma `SendMail_BotFlows` y los permisos `bot.edit` y `bot.publish`. Ambos necesitan acceso a la sucursal e `inbox.view`. El administrador puede asignarlos por separado desde Roles o Usuarios. Sin publicación se conserva el menú anterior. Cambiar el flujo no activa WhatsApp. El modo, el piloto, la bienvenida, la derivación general, los horarios y medios de pago siguen en la configuración por sucursal con `admin.meta`.

### Crear un submenú de soporte

1. En el menú principal tocá **Insertar submenú** debajo de Estado del servicio. Así conservás la opción anterior dentro del submenú aunque el menú inicial tenga diez opciones.
2. Llamalo «Soporte técnico», agregá un ícono y escribí «Hola {{nombre}}, ¿qué necesitás para la línea {{linea}}?». Usá **Botones** para hasta tres destinos o **Menú** para hasta diez. Los nombres de destino incluyen su ícono y admiten 20 caracteres en botones o 21 en listas. Conservá 9 para asesor y 0 para finalizar en el inicio.
3. Con **Agregar bloque**, creá una condición «Tiene deuda vencida». Elegí la función de consulta de deuda si se cumple y un mensaje de diagnóstico en caso contrario. En el mensaje elegí el destino del botón Continuar. Volvé al submenú con Ir al bloque y usá **Conectar opción** para enlazar la condición. La flecha sube la opción y la cruz quita la conexión.
4. Arrastrá un encabezado para ubicar el bloque. **Ordenar mapa** recalcula posiciones. **Duplicar rama** crea una copia con sus destinos internos. Conectala y renombrala. Desactivar un destino lo oculta. Los bloques activos sin conexión deben conectarse o desactivarse antes de publicar.
5. **Solicitar información** guarda texto en la sesión, con un nombre de campo en minúsculas. Por ejemplo, para el campo `motivo`, usá `{{dato_motivo}}` en bloques posteriores y `{{respuesta}}` para la última respuesta. La condición «Respuesta igual a» compara el último texto sin distinguir mayúsculas. Evitá pedir secretos o información sensible. Los mensajes entrantes permanecen sujetos al historial de la bandeja.
6. **Consultar datos** obtiene la cuenta verificada. Los mensajes pueden usar {{deuda_vencida}}, {{deuda_a_vencer}}, {{deuda_total}}, {{servicio}} y {{convenios}}. Los importes provienen del cálculo del bot. Los casos inconsistentes se derivan. **Función del bot** reutiliza deuda, PDF, convenios, historial, medios de pago, comprobantes, estado de servicio y cambio de línea. Las integraciones nuevas requieren código. El constructor no ejecuta SQL ni PHP definidos por operadores.
7. **Mensajes y botones** permite editar los textos de las respuestas y los nombres de sus botones. Conservá las variables obligatorias de cada plantilla. El cálculo de importes, la identificación, los mensajes de seguridad, la verificación de titularidad y las restricciones de descarga se mantienen en código.

### Probar, publicar y volver atrás

- **Validar** detecta destinos inexistentes, referencias inactivas, límites, títulos o números repetidos, variables desconocidas y ciclos sin interacción. El máximo por flujo es 80 bloques. **Guardar borrador** admite conexiones incompletas y conserva la versión anterior.
- **Probar en simulador** abre una pestaña privada de prueba que usa el estado actual del editor, incluso antes de guardar. Por defecto usa datos ficticios. Usá 123456 con deuda o 654321 al día. Las vistas WhatsApp real y Enriquecida comparten el mismo recorrido. Cambiar a Datos de la sucursal requiere los permisos originales y realiza lecturas comerciales. La prueba no activa el worker ni envía mensajes. Solo se conserva una previsualización por usuario, sucursal y sesión.
- El publicador revisa el último borrador, valida y confirma **Publicar versión**. El servidor publica exclusivamente la revisión guardada que muestra el editor. Una edición concurrente obliga a recargar. La próxima interacción automática reinicia la identificación si cambió la versión. La atención humana se mantiene.
- **Versiones y copias** permite traer la última edición de otra sucursal habilitada o restaurar una versión de la sucursal actual. Ambas operaciones agregan un borrador, sin reemplazar la publicación ni copiar credenciales, conversaciones o el modo de operación. El historial registra fecha, usuario, versión y origen.
- Para pruebas aisladas ejecutar `tests/run.ps1 -SqlServer '(localdb)\SendMailsTests' -BotOnly -Browser` con PHP SQLSRV, Node, Edge y Playwright disponibles. Se puede indicar el módulo con SENDMAILS_PLAYWRIGHT. La prueba crea y descarta una base ficticia con transportes deshabilitados.

## Atención

| Opción | Comportamiento |
|---|---|
| 1 | Deuda y facturas. Separa vencido y a vencer, incluye cuotas vigentes y permite descargar facturas pendientes. |
| 2 | Ya pagué. Permite elegir una factura pendiente y enviar un comprobante para revisión humana. |
| 3 | Medios de pago configurados. Un asesor recibe las solicitudes de QR. |
| 4 | Reconexión. Consulta actividad, bloqueo de banda ancha, deuda vencida, historial de facturas pagadas y cuotas pagadas de convenios vigentes. Deriva con el motivo específico. |
| 5 | Fecha de pago o convenio. El asesor revisa la fecha enviada en el chat. En Convenios se ven las cuotas y SOLICITAR pide intervención humana. |
| 6 | Soporte técnico. Deriva el caso al operador. |
| 7 | Altas, cambios y bajas. Deriva al operador. Para una baja del servicio usá esta opción para distinguirla de la baja de mensajes. |
| 8 | Cambio de servicio cuando hay varias líneas autorizadas. |
| 9 y 0 | Derivación humana y salida. |

El menú nuevo corresponde al orden estándar. Las sucursales con un orden anterior personalizado conservan su numeración. Los flujos publicados conservan sus conexiones. En el constructor están disponibles las funciones combinadas **Deuda y PDF** y **Pago e historial**. Los atajos usan las acciones activas conectadas directamente al inicio.

El reconocimiento usa frases y palabras clave. Probá «pasame la boleta», «cuánto debo», «ya pagué», «ya pagué y sigo sin internet» y «sin wifi». La consulta de cuenta continúa después de identificar el celular y elegir servicio. FACTURAS permite buscar por ÚLTIMA, PENDIENTES, TODAS o mes AAAA-MM. HISTORIAL muestra las facturas pagadas. La orientación general de pago y el contacto comercial pueden pedirse sin abrir una cuenta.

Si llega un PDF, JPG o PNG fuera del paso que ya pide comprobante, el bot pregunta si el último archivo corresponde a un pago. Al confirmar, se valida el servicio y se elige la factura. El seguimiento referencia el mensaje original en la cola. Si no hay factura pendiente, se deriva a revisión. Comprobá el archivo en la bandeja. El bot no acredita pagos, modifica vencimientos ni desbloquea servicios. Un pago registrado puede corresponder a otro período.

**Consultas por otra persona.** Al elegir «Para otra persona», escribir TERCERO o reconocer expresiones como «soy la hija del titular», se descarta la selección anterior. Se ofrecen medios de pago generales, revisión de autorización o reinicio para consultar la propia cuenta. El operador debe validar la autorización antes de revelar información. El vínculo familiar o conocer el DNI no da acceso. Mantené los medios de pago configurados libres de datos particulares.

MENÚ y VOLVER regresan al inicio de las opciones. MÁS continúa listas largas. ASESOR y SALIR están disponibles antes de la autenticación. BAJA, STOP y los comandos de exclusión del webhook mantienen su significado original.

El ingreso principal acepta DNI de 7 u 8 dígitos y CUIT de 11 con dígito verificador. Se quitan espacios, puntos y guiones. La consulta por documento incluye líneas activas de la sucursal, incluso de fichas diferentes. Como alternativa se puede ingresar una línea de 3 a 6 dígitos para consultar su ficha, incluidas líneas inactivas con deuda histórica.

WhatsApp compara el número remitente con el celular normalizado de cada ficha antes de mostrar domicilios. El bot indica la cantidad de dígitos incorrecta, el formato inválido o el fallo del dígito verificador del CUIT antes de consultar la sucursal. Si el formato es correcto, se usa el mismo aviso de autorización para un celular sin permiso, un documento desconocido o la ausencia de servicios activos. Los cuatro mensajes se editan en el constructor. Conservá {{digitos}} en el aviso de longitud. Se puede elegir un asesor de inmediato y al tercer intento fallido se deriva la conversación. Se retiró el envío de códigos por correo. Las sesiones antiguas verificadas por correo o en espera de código vuelven al inicio. La sesión vence por inactividad, por defecto en 15 minutos. La bandeja enmascara los mensajes de texto del bot con seis o más dígitos, aun cuando el documento esté mal escrito.

Con un servicio se abre el menú. Con varios, **Mis servicios** ofrece dirección de instalación, línea y tipo de servicio. Podés escribir parte de la calle, un número de línea o TODOS para borrar la búsqueda. Cuando hay más de diez coincidencias y varias comparten domicilio, se agrupan por dirección antes de seleccionar la línea. Las listas largas reservan dos lugares para navegar. Cambiar de servicio reinicia el contexto de cuenta y las descargas de la conversación.

En **Constructor → Mensajes y botones** se editan el pedido de documento, el error de validación, el selector, la búsqueda, la respuesta sin coincidencias y los títulos de ambas listas. La acción de cambio de línea existente abre el nuevo selector. Los flujos publicados conservan sus textos y completan los nuevos con valores predeterminados. No se requieren migraciones para este cambio.

Al derivar, revisar **Seguimiento** en el panel y abrir la conversación. El motivo y la línea quedan visibles para el operador. Tomar el chat, comprobar la solicitud y cerrar al terminar. El siguiente mensaje abre una sesión nueva. El seguimiento conserva el número de referencia y el identificador del evento de Meta. El comprobante se consulta desde la bandeja y depende de la disponibilidad del medio en Meta. No se crea una segunda copia del adjunto. El panel reúne las últimas 100 derivaciones, comprobantes, incidencias y fallos. Los contadores son de mensajes procesados en 30 días, no de personas únicas.

## Decisiones de cálculo

- Consultas por sucursal, `IdCliente` y `SNB`. Se verifica la titularidad contra `Lineas.Oid_Cliente` y `Clientes.OId` antes de responder. Una línea inactiva puede tener obligaciones pendientes.
- Solo se suman facturas `I` con `Autorizada=1`. El recorte sigue el criterio de MC_Facturas. No prueba la cancelación de las históricas sin autorización. Hasta el primer vencimiento inclusive se usa V1 y desde el día siguiente V2, incluso después del segundo vencimiento. No se agregan punitorios ni intereses diarios. Redondeo a centavos por comprobante. El saldo informado es el de los registros consultados y debe validarse con caja antes del piloto.
- En convenios vigentes (2) se considera el estado de la cuota. Se suma el Monto de las I, aunque FPago tenga una fecha futura ficticia. Las P no suman. Una cuota futura se separa de las vencidas. Las facturas C nunca se suman por separado.
- Las tres sucursales usan la misma regla. Una factura C sin autorización no genera por sí sola una incidencia, saldo ni PDF. Sus referencias se conservan para validar convenios vigentes. Se sigue revisando un convenio generado (1) aunque las cuotas figuren pagadas.
- Los convenios cerrados (3) y caídos (4) no aportan cuotas. Las X son cuotas caídas. Las facturas que volvieron a I se evalúan una vez, sin multiplicarlas por convenios anteriores. Se usa FactsAfectadas y, si falta detalle, StrFacts. La lista del encabezado puede estar truncada.
- Una C autorizada sin convenio vigente queda resuelta si está vinculada inequívocamente a un cierre con todas las cuotas P, numeración completa y tantas facturas distintas como NFacts. Si el vínculo falta, es ambiguo, solo hay un convenio caído o el cierre está incompleto, se deriva para revisión. No se presupone que una C haya vuelto a I.
- Se mantienen los controles de superposición con I, referencias faltantes, cuotas incoherentes e importes inválidos en convenios vigentes. Una consulta fallida tampoco equivale a saldo cero. Las fechas ficticias 01/01/1900 y 01/01/2100 no acreditan pagos ni se muestran como fechas reales del historial. Una I autorizada sigue impaga aunque figure esa fecha.
- El PDF se vuelve a seleccionar a partir de la cuenta autorizada. Se exige una sola combinación de dominio y localidad entre las plantillas de la sucursal. Se utiliza InvoiceCrypto, HTTPS sin redirecciones, tipo PDF, firma, fin de archivo y límite de 12 MiB. Se elimina el archivo temporal tras la entrega o el error. Si el portal falla se deriva sin exponer el enlace cifrado.

## Operación y recuperación

La migración crea `SendMail_BotSettings`, `SendMail_BotSessions` y `SendMail_BotQueue`. Se aprovechan la bandeja, sus eventos y sus respuestas. El remitente interno 0 se rotula como Bot WhatsApp. La cola también lleva el seguimiento de comprobantes, incidencias y derivaciones. La carga transitoria se cifra y se borra al finalizar. Se conserva metadata operativa, por lo que la política de retención de la instalación debe contemplar estas tablas.

El identificador de mensaje y la sucursal impiden reenviar por reintentos normales del webhook. La reserva queda persistida antes del envío. El proceso comparte el bloqueo por chat con los operadores. Si el worker termina inesperadamente, el siguiente arranque marca su reserva interrumpida como fallida. Las reservas del webhook se revisan por separado al arrancar el worker cuando la entrada supera los 20 minutos de antigüedad. Verificar la entrega y el chat antes de cualquier respuesta manual. No hay reintento automático de un envío de resultado incierto.

## Verificación reproducible

Desde PowerShell en la raíz, con PHP con PDO SQLSRV, Node y sqlcmd disponibles, ejecutar:

```powershell
$env:Path = 'C:\xampp\php85-ts;' + $env:Path
./tests/run.ps1 -SqlServer '(localdb)\SendMailsTests' -BotOnly
./tests/run.ps1 -SqlServer '(localdb)\SendMailsTests'
```

Las pruebas crean y eliminan una base temporal local. La prueba HTTP utiliza el puerto de loopback 8794. Los transportes externos están deshabilitados. El simulador no sustituye la validación de entrega real de Meta o SMTP.

## Evidencia de validación hasta el 19/12/2026

Las pruebas de SERVERWEB fueron ejecutadas por el operador vía RDP. Consultó la base central y ambas bases de sucursal, seleccionó una factura impaga autorizada por sucursal y recuperó el PDF en memoria. Los dos portales respondieron HTTP 200 con tipo application/pdf y cabecera PDF válida. No hubo envío a Meta.

| Sucursal | Entorno | Resultado |
|---|---|---|
| Olavarría | SERVERWEB | ICOMOLA accesible y PDF de 46.883 bytes |
| INTERNETEAR | SERVERWEB | SQL accesible y PDF de 37.687 bytes. El dominio resolvió a 127.0.0.1 en ese servidor |
| Pehuajó | Desarrollo | SQL accesible y PDF de 64.631 bytes. Se eliminó el temporal |

El fallo anterior de INTERNETEAR se observó desde desarrollo. La descarga desde SERVERWEB fue satisfactoria. En Pehuajó el convenio 5695 dio $33.133,15 pendientes. El 5565 tenía cuotas saldadas y otras 28 facturas C sin convenio vigente identificado antes del ajuste. No se recalculó esa cuenta en producción.

### Olavarría

- Se verificaron las cinco tablas y las columnas de convenios. MC_Facturas y MC_Panel filtran I autorizadas para la deuda y mantienen V2 después del segundo vencimiento. Se eligió MC_Facturas para respetar todo el día del primer vencimiento. MC_Panel compara también la hora.
- Se contaron 20.828 I autorizadas, incluidas nueve con FPago 01/01/1900 y sin indicadores de pago efectivo. Las 13.441 I sin autorización se excluyen. El importe agregado obtenido en la investigación no constituye una liquidación de caja.
- Había tres convenios generados con cuotas P, ninguno vigente, 2.117 cerrados y 462 caídos. No se observó una cuota vigente real en esta sucursal.
- De 1.432 facturas C, 1.384 eran históricas sin autorización (2004–2015). Cuatro no tenían línea vinculada. Las otras 1.380 y las 48 autorizadas correspondían a líneas inactivas. Las 48 autorizadas se distribuían entre 30 asociadas solo a caídos, una a generado y caído, tres a generados, ocho a cerrados y seis sin vínculo identificado. Los ocho cierres requieren comprobar el detalle individual antes de considerarlos resueltos.

Las comprobaciones desde SERVERWEB preceden a este ajuste. Los ensayos de regresión utilizan exclusivamente datos ficticios locales. No se migró ni habilitó el bot en producción. Quedan pendientes el piloto real de Meta y SMTP y la conciliación con caja.
