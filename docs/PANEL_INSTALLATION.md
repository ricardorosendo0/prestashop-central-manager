# Instalación web del panel central

## Preparar el alojamiento

El paquete se ejecuta con PHP 8.4 y PDO MySQL, una base vacía existente de MySQL o MariaDB y HTTPS. El usuario de la base debe poder crear y modificar tablas e índices en esa base y operar con sus datos. El proceso PHP necesita escribir fuera de la raíz web para guardar la configuración, las sesiones y el código del panel.

El flujo funciona en la raíz del dominio y en un subdirectorio como `/central-manager/`. El panel usa `index.php` para atender la API aunque el servidor tenga la reescritura desactivada.

## Instalar desde el navegador

1. Descarga y extrae el ZIP en el directorio que publicará el panel. En GitHub, abre el archivo y pulsa **Download raw file**. [Paquete del panel](../dist/pcm-panel.zip)
2. Abre la URL HTTPS del panel, por ejemplo `https://panel.example/central-manager/index.php`. El asistente indica la ruta a la clave de instalación. Abre ese archivo privado desde el gestor de archivos del alojamiento y copia la clave. Así se acredita el control del alojamiento antes de habilitar el primer administrador.
3. Introduce el servidor, puerto, nombre de la base y credenciales. Crea la organización inicial y su administrador en el mismo formulario.
4. Pulsa **Instalar panel**. Se comprueba la conexión, se aplican las migraciones y se abre el inicio de sesión. La instalación elimina la clave y cierra el asistente.
5. Inicia sesión. Para conectar una tienda, emite un código y copia la URL HTTPS que muestra el panel. Usa el conector 0.1.1 si la URL termina en `/index.php`. [Guía del piloto](PHASE_1.md#piloto-del-conector)

La instalación se realiza con el gestor de archivos y el navegador. El ZIP ya incluye las dependencias PHP y el frontend compilado.

## Directorio privado y recuperación

Por defecto, el instalador crea `.pcm-panel-…` junto a la raíz pública, dentro de su directorio padre. En alojamientos donde ese directorio no es escribible, el proveedor puede configurar `PCM_STORAGE_PARENT` para PHP con la ruta de un directorio privado escribible fuera de la raíz pública. Si el proxy del alojamiento termina TLS, el servidor debe indicar a PHP que la solicitud usa HTTPS.

Si la instalación falla antes de preparar la base, corrige la conexión y reintenta. Si se interrumpe después, vuelve a introducir los mismos datos de conexión y de administrador. Las migraciones de MySQL y MariaDB pueden dejar cambios parciales si hay un fallo durante la creación de tablas. Si el reintento falla por un esquema parcial, conserva los archivos existentes, consulta el registro de PHP y restaura una base vacía destinada al panel antes de empezar de nuevo. El asistente protege las bases con tablas o vistas que ya existían.

El paquete está destinado a instalaciones nuevas. Las actualizaciones sobre una instalación existente requieren un procedimiento de actualización.

## Preparar el ZIP desde el código fuente

En el entorno de desarrollo, ejecuta `bin/package-panel` para generar `dist/pcm-panel.zip`. Ese proceso instala las dependencias de producción desde `composer.lock`, compila el frontend desde el archivo de bloqueo de npm y verifica el ZIP. Las herramientas de compilación quedan en el entorno de desarrollo.
