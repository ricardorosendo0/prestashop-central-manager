# Instalación web del panel central

## Preparar el alojamiento

El paquete se ejecuta con PHP 8.4 y PDO MySQL, una base vacía existente de MySQL o MariaDB y HTTPS. El usuario de la base debe poder crear y modificar tablas e índices en esa base y operar con sus datos. El proceso PHP necesita escribir fuera de la raíz web para guardar la configuración, las sesiones y el código del panel.

El flujo funciona en la raíz del dominio y en un subdirectorio como `/central-manager/`. El panel usa `index.php` para atender la API aunque el servidor tenga la reescritura desactivada.

## Instalar desde el navegador

1. Descarga y extrae el ZIP en el directorio que publicará el panel. En GitHub, abre el archivo y pulsa **Download raw file**. [Paquete del panel](../dist/pcm-panel.zip)
2. En **cPanel → Privacidad del directorio**, edita la carpeta del panel, activa la protección por contraseña y crea un usuario temporal para esa carpeta. En otro alojamiento, usa la protección de directorios del servidor web. El servidor debe pasar a PHP la identidad autenticada como `REMOTE_USER` o `REDIRECT_REMOTE_USER`.
3. Abre la URL HTTPS del panel, por ejemplo `https://panel.example/central-manager/index.php`, e introduce en el cuadro del navegador el usuario temporal que creaste.
4. En el asistente, introduce los datos de la base existente y los de la primera cuenta administradora. Pulsa **Instalar panel**. El asistente comprueba la conexión, aplica las migraciones y abre el inicio de sesión.
5. Una vez que veas el inicio de sesión, desactiva la protección de la carpeta en **Privacidad del directorio**. El panel usa desde ese momento sus propias cuentas y las tiendas pueden comunicarse con el conector.
6. Inicia sesión. Para conectar una tienda, emite un código y copia la URL HTTPS que muestra el panel. Usa el conector 0.1.2 para emparejar desde el formulario del back office de PrestaShop 9. [Guía del piloto](PHASE_1.md#piloto-del-conector)

La instalación se realiza con el gestor de archivos y el navegador. El ZIP ya incluye las dependencias PHP y el frontend compilado.

## Si aparece el aviso de Privacidad del directorio

- Abre en una ventana privada la URL HTTPS exacta de `index.php`. Si el navegador no pide usuario y contraseña, revisa en cPanel que la protección esté guardada en la carpeta que contiene ese archivo. Por ejemplo, para una URL terminada en `/Data-test/index.php`, protege `Data-test` dentro de la raíz pública de ese dominio.
- Si el navegador acepta el usuario temporal pero aparece el mismo aviso, usa el ZIP actualizado. Si el aviso persiste, pide al proveedor que compruebe que Apache pasa la identidad autenticada a PHP en `REMOTE_USER` o `REDIRECT_REMOTE_USER` para esa ruta.

## Si la pantalla queda en blanco después de instalar

El ZIP 0.1.4 podía dejar los recursos de la interfaz con permisos de solo propietario. En ese caso el servidor devuelve la página, pero el navegador recibe HTTP 403 al pedir el JavaScript o el CSS.

1. Desde el **Administrador de archivos** de cPanel, reemplaza la carpeta pública `build` por la del ZIP del panel 0.1.5 o posterior. Conserva la base de datos y la carpeta privada `.pcm-panel-…`.
2. Si cPanel conserva los permisos de los archivos anteriores, usa **Cambiar permisos**. Comprueba que `build` y `build/assets` tengan `0755` y los archivos `.js` y `.css` tengan `0644`.
3. Abre de nuevo la URL del panel en una ventana privada. Si sigue en blanco, consulta **cPanel → Métricas → Errores** y revisa la solicitud a `build/assets/` en la pestaña **Red** del navegador.

## Si el asistente no abre en el computador

- Extrae el ZIP dentro de una carpeta servida por PHP. Abre `https://localhost/central-manager/index.php` o la URL HTTPS que corresponda a tu carpeta.
- Si ves «El panel requiere PHP 8.4 con PDO MySQL», revisa la versión de PHP que usa tu servidor web y comprueba que tenga habilitado el controlador PDO MySQL.
- Si ves el aviso del directorio privado, comprueba que PHP pueda escribir junto a la raíz web. En XAMPP para Windows, si la raíz web es `C:\xampp\htdocs`, el instalador crea su carpeta privada dentro de `C:\xampp`.
- Si un ZIP anterior dejó la instalación a medias, extrae el nuevo paquete en la misma carpeta y vuelve a abrir `index.php` después de activar la protección del directorio. El asistente reutiliza la configuración pendiente si vuelves a indicar la misma conexión.

## Probar dos tiendas en el mismo computador

Usa una base de datos para el panel y una para cada instalación de PrestaShop. Da de alta las dos tiendas en el panel y genera un código de emparejamiento para cada una. Sube `pcmconnector.zip` desde el gestor de módulos y usa **Send inventory now** en cada tienda para verificar su inventario.

Usa direcciones HTTPS al registrar las tiendas y configura la URL HTTPS del panel para que el PHP de ambas pueda acceder a ella y verificar su certificado. Si cada tienda corre en un contenedor, usa un nombre del panel que se pueda resolver desde ambos contenedores. Symfony requiere PHP 8.4 para el panel. Cada tienda usa la versión de PHP compatible con su propia versión de PrestaShop.

La prueba con el panel y el conector 0.1.1 conectó a la vez PrestaShop 8.2.6 con PHP 8.1.34 y PrestaShop 9.0.0 con PHP 8.4.28. El panel recibió 67 y 77 módulos respectivamente. Tras revocar la conexión de la primera tienda, la segunda siguió informando.

## Si el conector recibe HTTP 401 al emparejar

Comprueba que el ID y el código coincidan con los que muestra el panel y que el código siga vigente. Si falla con un código nuevo, pide al proveedor que compruebe que el servidor entrega la cabecera `Authorization` a PHP en la ruta del panel. En Apache con PHP-FPM, se verificó el emparejamiento al habilitar `CGIPassAuth On` para el directorio del panel.

## Si el módulo muestra «The form session has expired»

Actualiza el conector a 0.1.2, vuelve a abrir **Módulos → Gestor de módulos → Central Manager → Configurar** y completa los tres campos. Si el código de emparejamiento ya caducó, emite uno desde el panel. Puedes mantener una conexión existente al actualizar el módulo sobre la misma carpeta.

## Directorio privado y recuperación

Por defecto, el instalador crea `.pcm-panel-…` junto a la raíz pública, dentro de su directorio padre. En alojamientos donde ese directorio no es escribible, el proveedor puede configurar `PCM_STORAGE_PARENT` para PHP con la ruta de un directorio privado escribible fuera de la raíz pública. Si el proxy del alojamiento termina TLS, el servidor debe indicar a PHP que la solicitud usa HTTPS.

Si la instalación falla, corrige la conexión o vuelve a introducir los mismos datos de conexión y de administrador para reanudarla. Las migraciones de MySQL y MariaDB pueden dejar tablas parciales si se interrumpen. Si el reintento falla por un esquema parcial, selecciona otra base vacía dedicada al panel en el mismo asistente. Al cambiar la conexión, el asistente comprueba que la nueva base esté vacía antes de usarla y conserva los datos de la base anterior.

Los paquetes de la fase 2 aplican las migraciones pendientes al abrir la URL habitual tras extraer el ZIP sobre la instalación existente. Conserva el directorio privado y guarda una copia de la base y de los archivos antes de reemplazar el paquete. El inicio de sesión sigue usando la cuenta existente. [Fase 2](PHASE_2.md#actualizar-el-panel-existente-en-un-alojamiento)

## Preparar el ZIP desde el código fuente

En el entorno de desarrollo, ejecuta `bin/package-panel` para generar `dist/pcm-panel.zip`. Ese proceso instala las dependencias de producción desde `composer.lock`, compila el frontend desde el archivo de bloqueo de npm y verifica el ZIP. Las herramientas de compilación quedan en el entorno de desarrollo.

## Validación de la versión 0.1.5

Los ZIP del panel y del conector asignan permisos `0755` a los directorios y `0644` a los archivos. En Apache con PHP-FPM, los recursos estáticos de la versión 0.1.4 devolvieron HTTP 403 al conservar los permisos del ZIP. Los de la versión 0.1.5 devolvieron HTTP 200 y Chromium completó la instalación con MariaDB y el inicio de sesión tras retirar la protección temporal. PHPUnit completó 15 pruebas con 144 aserciones.

## Validación de las versiones 0.1.3 y 0.1.4

En Apache y MariaDB se comprobó el caso de una instalación anterior incompleta. Tras reemplazar el ZIP, el asistente solo abrió con la protección del directorio activa, completó el alta del administrador y permitió entrar con la cuenta del panel tras retirar la protección temporal. La suite de PHPUnit completó 15 pruebas y 142 aserciones.

Con Apache y PHP 8.4 mediante PHP-FPM se verificó el acceso de la versión 0.1.3 por autenticación de directorio y se reprodujo el rechazo al simular que el PHP recibe la identidad solo como `REDIRECT_REMOTE_USER`. Con la versión 0.1.4, Chromium completó la instalación con MariaDB y el inicio de sesión posterior a la retirada de la protección. El instalador siguió exigiendo autenticación del servidor y validando el formulario. PHPUnit completó 15 pruebas y 144 aserciones.

## Validación de la versión 0.1.1

- PHPUnit sobre MariaDB completó 13 pruebas y 123 aserciones. La suite cubre la migración inicial, el rechazo de una base ocupada, el cambio a una base vacía tras una instalación interrumpida y los límites de los cuerpos JSON.
- En Chromium se probó el ZIP por HTTPS bajo un subdirectorio. Se verificaron la recuperación del instalador, el bloqueo del acceso por HTTP, el inicio de sesión y la vuelta al formulario de acceso cuando el navegador perdió la sesión. Los datos del panel dejaron de mostrarse al perder la sesión y la escritura pendiente no se guardó.
- Esta revisión se hizo en el laboratorio. Sigue pendiente probar el despliegue en el alojamiento definitivo.
