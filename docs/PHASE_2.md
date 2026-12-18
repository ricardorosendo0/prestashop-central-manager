# Actualizaciones desde el panel central

La fase 2 comprende actualizaciones de módulos y temas con dos fuentes aprobadas. Se usará el catálogo oficial de PrestaShop cuando ofrezca el componente y la versión requeridos. También se admitirán ZIP de procedencia autorizada.

## Inventario

El conector comunica el nombre técnico y la versión del tema activo junto con los módulos instalados. Si el tema carece de una versión declarada, el panel la muestra como «Versión sin informar». Los informes de conectores anteriores siguen siendo válidos.

## Planificación y seguimiento

En **Tiendas → Actualizaciones**, un administrador puede seleccionar un módulo inventariado o el tema activo, registrar la versión de destino y elegir la fuente prevista. Para crear un plan se requiere una tienda en línea con una versión instalada conocida y una versión de destino superior. Cada componente puede tener un plan pendiente. El historial registra el alta, la cancelación y la primera vez que un informe de esa tienda muestra exactamente la versión de destino.

En **Tiendas → Inventario**, cada módulo muestra su versión instalada. Si la consulta del gestor devuelve una versión más reciente, la fila muestra **Disponible** y el botón **Actualizar** abre el formulario con esa versión y el módulo ya seleccionados. Puedes autorizar el ZIP desde ese formulario en las tiendas del piloto. Tras preparar el paquete en la tienda, pulsa **Recargar** en el inventario. En cuanto la fila muestre **Tienda lista**, **Actualizar** envía la orden directamente para ese módulo. Usa **Ver plan** para revisar el progreso y **Tiendas → Actualizaciones** para registrar manualmente un destino cuando el gestor no proporciona sugerencias.

«Versión de destino observada» indica que un informe coincide con el plan de seguimiento. Para ejecutar el primer piloto usa el flujo de ZIP descrito a continuación. La confirmación de procedencia y la ejecución desde el catálogo oficial, así como la ejecución de temas, siguen pendientes.

## Consultar versiones sugeridas de módulos

Con el conector 0.2.5, un operador puede pulsar **Check module updates and send inventory** en la configuración de Central Manager de una tienda emparejada. El conector lee las versiones sugeridas para los módulos instalados desde el repositorio que usa el gestor de PrestaShop. En el panel, **Tiendas → Inventario** muestra la fecha de consulta y la versión disponible en cada fila.

El gestor puede combinar datos de Addons, disco y otros módulos. Una sugerencia sirve para planificar. La procedencia oficial, la compatibilidad y la disponibilidad de descarga se deben confirmar por separado. Una consulta vacía indica que el gestor no devolvió sugerencias para el inventario. El sondeo normal reutiliza los resultados durante 24 horas y deja de ofrecer una sugerencia si cambia la versión instalada del módulo.

## Piloto de módulos por ZIP en PrestaShop 1.7.8.11, 8.2.6, 9.2.1 y 9.2.2

1. Instala el panel de la rama de fase 2 y el conector 0.2.4 en una tienda de pruebas. Empareja la tienda y envía un inventario.
2. En **Tiendas → Actualizaciones**, crea un plan de módulo con fuente **ZIP autorizado**. En ese plan, selecciona el archivo en **Autorizar ZIP**. El navegador calcula su SHA-256 y el panel registra la autorización durante 30 minutos. El archivo permanece en el equipo del operador.
3. Haz una copia de la base de datos y los archivos de la tienda de pruebas. Pon la tienda en mantenimiento. Desde **Gestor de módulos → Central Manager → Configurar**, un superadministrador introduce el ID del plan, selecciona el mismo ZIP y confirma que dispone de la copia. Con el conector 0.2.6 puede pulsar **Wait for the central panel** y dejar esa pestaña abierta.
4. En el panel, recarga el historial de la tienda. Cuando el plan indique **Tienda lista**, pulsa **Ejecutar**. El conector comprueba el nombre, la versión, la huella del ZIP y la sesión de la tienda antes de invocar al gestor nativo. El panel marca **Actualizada** al confirmar la versión instalada.

El inicio se controla desde el panel en este modo. El navegador de la tienda mantiene el archivo seleccionado y la sesión del operador. Si se cierra la pestaña o vence la espera, cancela el plan y prepara uno nuevo. El botón **Apply module update** del conector conserva el flujo de confirmación local del piloto.

### Ejecución sin pestaña abierta

El conector 0.2.9 permite configurar **una tarea programada por tienda** para atender varios planes desde el panel. El proceso de consola está disponible para instalaciones de una sola tienda en PrestaShop 1.7.8.11, 8.2.6 y 9.2.2. Requiere que la tienda esté emparejada y en mantenimiento, y que tengas una copia actual. Actualiza el panel y el conector a los ZIP de esta fase antes de habilitar la tarea. La tarea se ejecuta con la cuenta del sistema que administra los archivos de PrestaShop.

1. Crea una carpeta privada fuera del directorio web y de la instalación de PrestaShop.
2. En el alojamiento de la tienda, configura la tarea una sola vez. En cPanel puedes hacerlo en **Tareas cron**. Usa la ruta del PHP correspondiente a esa tienda y sustituye las dos rutas del ejemplo.

   ```sh
   /usr/bin/php /ruta/tienda/modules/pcmconnector/bin/module-worker.php --directory /ruta/privada/paquetes --backup-ready
   ```

3. Con la tienda en línea y un inventario reciente, entra en **Tiendas → Actualizaciones**, crea los planes de módulos y autoriza sus ZIP. Activa el mantenimiento antes de ejecutar la tarea. Sube ese mismo archivo a la carpeta privada con el nombre que muestra el panel, formado por su SHA-256 y la extensión `.zip`.
4. Cuando el próximo ciclo marque **Tienda lista**, pulsa **Ejecutar**. El siguiente ciclo aplica el plan y publica el resultado. El panel y el conector comprueban la huella y el conector ejecuta como máximo un plan por ciclo.
5. Repite desde el paso 3 para cada actualización. Puedes retirar los ZIP de los planes terminados. Detén la tarea al salir de mantenimiento y vuelve a comprobar la copia antes de reanudarla.

Si la tarea detecta un ZIP cuyo contenido no coincide con su nombre, revisa su salida y reemplaza el archivo. La orden queda pendiente de un ZIP válido y de una autorización vigente. Un ciclo sin ZIP disponible solo envía el inventario. El proceso omite planes vencidos y espera mientras la tienda tenga una ejecución o revisión pendiente.

El modo anterior sigue disponible para ejecutar la tarea con un solo plan y su ZIP explícito.

```sh
/usr/bin/php /ruta/tienda/modules/pcmconnector/bin/module-worker.php ID_DEL_PLAN /ruta/privada/modulo.zip --backup-ready
```

En el laboratorio, con PrestaShop 9.2.2 y PHP 8.5.13, se cerró el back office tras emparejar. El proceso rechazó un ZIP distinto, no ejecutó el paquete aprobado hasta recibir la orden del panel y verificó la migración de 1.0.0 a 1.1.0. Un nuevo ciclo reportó la versión sin volver a instalar el módulo. PHPUnit pasó 22 pruebas y 450 aserciones.

El mismo flujo se verificó con el conector 0.2.8 en 1.7.8.11 con PHP 7.4.33 y en 8.2.6 con PHP 8.1.34. En las dos tiendas se cerró el back office, se rechazó un ZIP distinto, se esperó la orden del panel y se verificó la migración de 1.0.0 a 1.1.0. Un reintento reportó el estado sin instalar otra vez.

Con el conector 0.2.9, una sola tarea en PrestaShop 8.2.6 con PHP 8.1.34 completó dos planes consecutivos del módulo de pruebas, de 1.0.0 a 1.1.0 y después a 1.2.0. El laboratorio comprobó el rechazo de un ZIP con otra huella, la espera hasta la orden del panel, los dos resultados en el panel y el reintento sin repetir la instalación. La suite de MariaDB pasó 22 pruebas y 470 aserciones e incluye el aislamiento de la cola entre tiendas. El modo por carpeta queda pendiente de una prueba completa en 1.7.8.11 y 9.2.2.

El piloto acepta ZIP de hasta 20 MiB con una sola carpeta de módulo y un `config.xml` que declara su versión. Excluye el propio conector y las instalaciones multitienda. Si transcurren más de 15 minutos desde el inventario, envía uno nuevo antes de ejecutar. Revocar la conexión cancela las autorizaciones ZIP que aún esperan ejecución.

Una ejecución que falla o instala una versión distinta requiere revisión antes de iniciar otra en esa tienda. Comprueba el estado del módulo, restaura la copia si corresponde y cierra la revisión en el panel. Si el proceso se interrumpió y el panel quedó en **En ejecución**, la revisión se puede cerrar manualmente 15 minutos después de vencer la autorización. Comprueba primero que el proceso haya terminado. Los resultados pendientes de confirmación se reenvían en el siguiente sondeo. El conector conserva el modo de mantenimiento que configuró el operador.

## Actualizar el panel existente en un alojamiento

Haz una copia de la base de datos y de los archivos del panel. Extrae el ZIP de la versión de prueba en el mismo directorio y abre la URL habitual. El panel conserva el directorio privado y aplica las migraciones pendientes de la base existente al acceder al nuevo paquete. La cuenta de base de datos necesita permiso para crear y modificar las tablas del panel. [Instalación web](PANEL_INSTALLATION.md)

El conector 0.2.0 amplía el inventario con el tema activo. Para probarlo, actualiza el conector en una tienda de laboratorio y envía un inventario nuevo desde su configuración.

## Validación del incremento

En Chromium, Apache con PHP-FPM 8.4 y MariaDB 11.8 se instaló el panel 0.1.5, se registró y emparejó una tienda de laboratorio y se reemplazó el ZIP del panel. El paquete aplicó la migración al abrir la URL habitual. Se volvió a iniciar sesión con el usuario existente y se conservaron el cliente, la tienda y la conexión. Desde la interfaz se creó un plan de módulo con fuente de catálogo y uno de tema con fuente ZIP. Ambos se verificaron con un informe simulado que incluía las versiones de destino.

Con el conector 0.2.1 se probó el piloto real desde Chromium en una tienda aislada de PrestaShop 9.2.1 con PHP 8.5.13. Se autorizó un ZIP desde el panel, se rechazó un archivo distinto con la misma versión declarada y se aplicó la actualización nativa de un módulo de prueba de 1.0.0 a 1.1.0. Se comprobó la ejecución de su migración, la versión instalada y el estado **Actualizada** en el panel. PHPUnit completó 18 pruebas y 230 aserciones, incluidos los reintentos de una autorización y el cierre de un resultado que requiere revisión.

Con el conector 0.2.2 se repitió el flujo en la imagen oficial de PrestaShop 9.2.2 con PHP 8.5.13. Chromium comprobó el rechazo del ZIP con huella distinta, la migración del módulo de 1.0.0 a 1.1.0 y el resultado en el panel. PHPUnit pasó 19 pruebas y 278 aserciones, incluida la planificación en 1.7.8.11 y la ejecución simulada del protocolo de aprobación para 9.2.1 y 9.2.2.

PrestaShop 9.2.1 incluye un método `ThemeManager::upgrade()` que devuelve éxito sin cambiar el tema. El ejecutor de temas debe usar un procedimiento que compruebe la versión final y cubra archivos personalizados, tema activo, caché y recuperación. [Código de PrestaShop 9.2.1](https://github.com/PrestaShop/PrestaShop/blob/9.2.1/src/Core/Addon/Theme/ThemeManager.php#L144-L147)

Con el conector 0.2.3 se verificó en Chromium la actualización ZIP de 1.0.0 a 1.1.0 en PrestaShop 1.7.8.11 con PHP 7.4.33. Se rechazaron un destino enlazado y un ZIP con otra huella antes de iniciar la actualización. Se comprobó la migración nativa y la versión instalada en el panel. PHPUnit pasó 20 pruebas y 322 aserciones.

Con el conector 0.2.4 se repitió el piloto en PrestaShop 8.2.6 con PHP 8.1.34. Chromium comprobó el rechazo de un destino enlazado y de otro ZIP antes de la ejecución, la migración de 1.0.0 a 1.1.0 y la confirmación de la versión en el panel. PHPUnit pasó 21 pruebas y 366 aserciones.

## Compatibilidad desde PrestaShop 1.7.8.11

El emparejamiento y el inventario ya se probaron en 1.7.8.11, 8.2.6 y 9.0.0. Las operaciones que modifican la tienda se validan por versión. El adaptador de 1.7.8.11 usa la firma nativa que recibe la versión como segundo parámetro y el archivo como tercero. El piloto en 1.7.8.11 y 8.2.6 se habilita en sistemas con rutas Unix. Antes de copiar el paquete comprueba los destinos existentes en el módulo y rechaza enlaces simbólicos y archivos con más de un enlace físico. El adaptador de 8.2.6 usa el gestor nativo con el ZIP como segundo parámetro y aplica la misma comprobación de destinos que 1.7.8.11. [Gestor de módulos 1.7.8.11](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.11/src/Core/Addon/Module/ModuleManager.php#L363-L387) · [Extracción ZIP en 8.2.6](https://github.com/PrestaShop/PrestaShop/blob/8.2.6/src/Core/Module/SourceHandler/ZipSourceHandler.php)

## Secuencia de trabajo

1. Identificar el componente y su versión actual a partir de un informe de la tienda.
2. Elegir la fuente y la versión de destino. El catálogo oficial requiere resolver la disponibilidad y compatibilidad para esa tienda. Los ZIP requieren verificar identidad, procedencia e integridad antes de ser elegibles para ejecutar.
3. Registrar el plan y el resultado de la comprobación. Para la ejecución remota se requiere una tienda de pruebas, un ejecutor compatible con su versión de PrestaShop y un procedimiento de recuperación comprobado.
4. Verificar el resultado con el inventario que devuelve el conector. El estado debe distinguir entre planificación, ejecución y versión observada.

La validación inicial usa entornos de laboratorio. Las tiendas de producción requieren autorización explícita antes de modificarse.

Con el conector 0.2.6 se verificó en Chromium el inicio desde el panel en una tienda aislada de PrestaShop 8.2.6. El módulo permaneció en 1.0.0 hasta pulsar **Ejecutar**. Después se confirmó su migración a 1.1.0 y el estado **Actualizada**. PHPUnit pasó 22 pruebas y 438 aserciones. El protocolo se probó también con informes simulados de 1.7.8.11, 9.2.1 y 9.2.2.
