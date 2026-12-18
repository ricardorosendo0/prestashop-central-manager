# Fase 1

## Arquitectura y permisos

Symfony 7.4 LTS sirve la API y la compilación Vue 3 desde el mismo origen. Doctrine ORM mantiene usuarios, organizaciones, clientes, tiendas, conexiones y actividad en MariaDB. La primera migración crea el esquema. Messenger y Scheduler quedan habilitados en el contenedor para la evolución del proyecto. El inventario inicial se procesa en la solicitud de la tienda.

La instalación del panel se completa por HTTPS desde una carpeta protegida temporalmente por el servidor web. Tras crear el primer administrador, se puede desactivar esa protección para que el panel y los conectores usen sus credenciales propias. [Guía de instalación del panel](PANEL_INSTALLATION.md)

- Un administrador opera dentro de su organización. Puede crear, editar y eliminar clientes y tiendas, gestionar cuentas de cliente, emitir códigos y revocar conexiones.
- Las cuentas de cliente solo pueden consultar las tiendas, el inventario y la actividad de su cliente. Las respuestas de gestión no contienen hashes ni credenciales.
- Las contraseñas se almacenan con el hasher de Symfony. El inicio de sesión tiene protección CSRF y límites de intentos. Las escrituras del panel requieren autorización y un token CSRF de la sesión.
- La actividad registra altas, ediciones, eliminaciones, gestión de cuentas, emisión de códigos, emparejamiento, revocación y cambios de inventario. Los ejemplos de la vista de resumen aparecen marcados como simulados y las métricas del panel usan los registros guardados.

## Piloto del conector

El módulo requiere una instalación de tienda única, PHP 7.1 o superior compatible con esa versión de PrestaShop, cURL y OpenSSL con AES-GCM. Programa el sondeo en el scheduler del alojamiento o en cron mediante el PHP de la tienda y una cuenta local con acceso a su caché. Por ejemplo, cada cinco minutos:

```cron
*/5 * * * * /usr/bin/php /ruta/tienda/modules/pcmconnector/bin/poll.php
```

1. Descarga `pcmconnector.zip` de GitHub o genera el paquete localmente con `bin/package-connector`. Sube ese ZIP al gestor de módulos de la tienda de pruebas. El módulo selecciona su adaptador según la versión de PrestaShop. [Paquete del conector](../dist/pcmconnector.zip)
2. Crea una tienda en el panel y pulsa **Emitir código**. Copia la URL HTTPS, el ID y el código que muestra el panel. Usa el conector 0.1.2 para emparejar desde el formulario del back office de PrestaShop 9. El código dura diez minutos. El conector genera su propia credencial aleatoria y la cifra localmente con una clave derivada de la tienda. El panel conserva solo hashes.
3. Pulsa **Send inventory now**. Comprueba las versiones de PrestaShop y PHP, los módulos instalados, su estado y la hora del último reporte en el panel. La conexión pasa a «Sin señal reciente» tras quince minutos sin un reporte nuevo.
4. Revoca desde el panel y confirma que el siguiente sondeo recibe HTTP 401. Después usa **Forget local credential** en la tienda antes de emparejarla de nuevo o desinstalar el módulo. Para restaurar una copia de seguridad antigua del módulo, revoca y vuelve a emparejar para reiniciar la secuencia de reportes.

La comunicación la inicia la tienda hacia el panel. El cliente valida TLS, limita los tiempos de conexión y repite una vez los fallos de transporte o errores transitorios del servidor. Las repeticiones de un emparejamiento aceptado requieren la misma credencial y se admiten hasta el primer reporte o el vencimiento del código. El panel descarta reportes repetidos o anteriores mediante una secuencia persistente. La respuesta de sondeo se limita a una confirmación y una lista vacía de trabajos.

## Compatibilidad y validación

| PrestaShop | PHP en el laboratorio | Módulos reportados | Validación del conector |
| --- | --- | --- | --- |
| 1.7.8.11 | 7.4.33 | 55 | Instalación, emparejamiento HTTPS, sondeo y revocación aprobados |
| 8.2.6 | 8.1.34 | 67 | Instalación, emparejamiento HTTPS, sondeo y revocación aprobados |
| 9.0.0 | 8.4.28 | 77 | Instalación, emparejamiento HTTPS, sondeo y revocación aprobados |

Las tres variantes consultan las APIs públicas `Module::getModulesInstalled()` e `isEnabled()`. Los adaptadores se seleccionan por línea de PrestaShop y los juegos de prueba se ejecutan por separado. El módulo piloto solo admite una tienda por instalación; multitienda y los trabajos de actualización se reservan para fases posteriores.

El laboratorio de Codex Cloud usó las imágenes oficiales de PrestaShop, una base MariaDB 11.8 por tienda y un panel Symfony servido por Apache con TLS. Como el entorno restringía el acceso al servidor de traducciones, las tiendas se instalaron con el catálogo inglés incluido en las imágenes. Se extrajo el ZIP y se instaló con `bin/console prestashop:module install pcmconnector`. La prueba llamó al controlador de configuración del módulo para emparejar y ejecutó `modules/pcmconnector/bin/poll.php` dos veces con un certificado de laboratorio verificado.

El panel mostró el estado en línea, las versiones y el inventario. Dos sondeos con inventario idéntico generaron una sola entrada de actividad. Tras la revocación, el siguiente sondeo recibió HTTP 401 y el panel retiró el inventario. En PrestaShop 8 también se comprobó que la desinstalación eliminaba la credencial local.

La suite de PHPUnit pasó 8 pruebas con 91 aserciones contra MariaDB. Abarca autenticación, CSRF, CRUD, separación entre organizaciones y clientes, emparejamiento, inventario, reintentos y revocación. También valida los adaptadores con una API simulada, el cifrado local y el rechazo de una URL de panel HTTP.

### Validación conjunta con el panel 0.1.5

Los dos ZIP publicados se verificaron tras descargarlos de GitHub. El panel se instaló desde Chromium en Apache con PHP-FPM 8.4 y MariaDB 11.8 bajo `/Data-test/index.php`. El conector 0.1.1 se instaló desde el ZIP actualizado en tiendas de laboratorio separadas.

| PrestaShop | PHP | Módulos recibidos por el panel 0.1.5 |
| --- | --- | --- |
| 1.7.8.11 | 7.4.33 | 55 |
| 8.2.6 | 8.1.34 | 67 |
| 9.0.0 | 8.4.28 | 77 |

En cada tienda se comprobó el emparejamiento HTTPS. Repetir el reporte generó una sola entrada de actividad. Tras revocar la conexión, el inventario dejó de mostrarse y el siguiente sondeo recibió HTTP 401.

Se probó además el conector empaquetado contra el panel 0.1.5 con las APIs de PrestaShop 1.7, 8 y 9 simuladas. En Apache con PHP-FPM se reprodujo un HTTP 401 durante el emparejamiento cuando PHP no recibía la cabecera `Authorization`. Al habilitar `CGIPassAuth On` para el directorio del panel se completó el flujo. [Diagnóstico de instalación](PANEL_INSTALLATION.md#si-el-conector-recibe-http-401-al-emparejar)

### Configuración del conector 0.1.2 en PrestaShop 9.2.1

En el back office de PrestaShop 9.2.1 con PHP 8.5.13 se reprodujo el aviso «The form session has expired» en el conector 0.1.1. Tras actualizar a 0.1.2, Chromium comprobó la disposición del formulario a 1366 y 390 píxeles, el rechazo de un token inválido con un formulario nuevo para reintentar y el emparejamiento HTTPS. El panel 0.1.5 recibió 81 módulos. Se verificaron la revocación y la eliminación de la credencial local desde el back office. PHPUnit completó 15 pruebas y 144 aserciones.

Queda por validar el flujo en el alojamiento de una tienda piloto autorizada con una URL HTTPS del panel accesible desde ella.
