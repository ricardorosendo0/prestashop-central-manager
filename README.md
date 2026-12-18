# PrestaShop Central Manager

Panel para gestionar clientes, tiendas, conexiones e inventario de módulos de PrestaShop. La fase 1 incluye una aplicación Symfony con MariaDB, un frontend Vue y un conector para tiendas piloto. Consulta el [contexto del proyecto](docs/PROJECT_CONTEXT.md), las [instrucciones para agentes](AGENTS.md) y el [alcance de la fase 1](docs/PHASE_1.md).

Las actualizaciones de módulos por ZIP pueden gestionarse desde el panel con una tarea programada por tienda de pruebas. Consulta la [guía de actualizaciones centralizadas](docs/PHASE_2.md#ejecución-sin-pestaña-abierta).

## Instalación del panel en un alojamiento

Descarga y extrae `pcm-panel.zip` en el directorio del alojamiento. Protege temporalmente esa carpeta con la autenticación del alojamiento, abre su URL HTTPS y completa el asistente para conectar una base MySQL o MariaDB existente y crear la primera cuenta administradora. El paquete incluye las dependencias PHP y el frontend compilado. [Paquete del panel](dist/pcm-panel.zip) · [Guía de instalación](docs/PANEL_INSTALLATION.md)

## Arranque local para desarrollo

Para trabajar con el código fuente se usan PHP 8.4 con PDO MySQL, Composer 2, Node.js 22.12+ de la rama 22 o Node.js 24+, npm y MariaDB. Composer, Node.js, npm y los comandos de esta sección son herramientas de desarrollo. El paquete que se sube al alojamiento se ejecuta con PHP y PDO MySQL. En el entorno Codex Cloud ya preparado:

```bash
cd /workspace/prestashop-central-manager
source /workspace/.prestashop-dev/activate.sh
/workspace/.prestashop-dev/start-db.sh
```

En una instalación propia, crea la base de datos `prestashop_central_manager` con `utf8mb4` y concede permisos sobre ella a la cuenta de aplicación. Configura `DATABASE_URL` con un DSN válido de Doctrine DBAL y `APP_SECRET` con un valor aleatorio. Puedes usar un archivo `.env.local` ignorado por Git o inyectar las variables en el proceso. En el entorno Cloud con MariaDB por socket, este comando crea el archivo si aún no existe:

```bash
if [ ! -e .env.local ]; then
  (umask 077; printf 'APP_SECRET=%s\nDATABASE_URL=mysql://%s@localhost/prestashop_central_manager?charset=utf8mb4\n' \
    "$(php -r 'echo bin2hex(random_bytes(32));')" "$(id -un)" > .env.local)
fi
```

```bash
composer install --no-interaction
npm --prefix frontend ci
npm --prefix frontend run build
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:admin:create admin@example.test 'Mi organización'
php -S 127.0.0.1:3000 -t public
```

Abre `http://127.0.0.1:3000/`. El comando de alta solicita la contraseña de forma interactiva. Desde el panel, crea un cliente, registra una tienda y, si es necesario, crea un usuario de lectura desde **Usuarios**. Cada ejecución de `app:admin:create` crea una organización. El servidor PHP integrado es para desarrollo local. Para una tienda piloto usa un despliegue HTTPS con raíz web en `public/`, `APP_ENV=prod` y configura `TRUSTED_PROXIES` con las direcciones de tus proxies de confianza si terminas TLS en un proxy inverso. El conector exige TLS válido y envía la credencial en la cabecera `Authorization`, que el servidor debe pasar a PHP.

## Descargar e instalar el conector

El archivo `pcmconnector.zip` se instala desde el gestor de módulos de una tienda de pruebas autorizada. El mismo ZIP contiene los adaptadores para PrestaShop 1.7, 8 y 9 y admite las URL del panel que terminan en `index.php`. Usa la versión 0.1.2 para emparejar desde el formulario del back office de PrestaShop 9. [Paquete instalable](dist/pcmconnector.zip)

Consulta los pasos para emparejar la tienda, verificar el inventario y revocar la conexión, junto con las versiones exactas que se probaron. [Guía del piloto](docs/PHASE_1.md#piloto-del-conector)

## Pruebas y compilación del módulo

Concede a la cuenta de prueba permiso para crear y borrar bases temporales con el prefijo `prestashop_central_manager_test_`. PHPUnit crea una base vacía con sufijo aleatorio, ejecuta las migraciones y elimina esa base al terminar. Usa un DSN de pruebas dedicado terminado en `_test`. Ejemplo para el socket de Codex Cloud:

```bash
TEST_DATABASE_URL="mysql://$(id -un)@localhost/prestashop_central_manager_test?charset=utf8mb4" vendor/bin/phpunit
php bin/console doctrine:schema:validate
npm --prefix frontend run build
bin/package-connector
unzip -t dist/pcmconnector.zip
```

La compilación local genera `dist/pcmconnector.zip`. Para verificar una descarga, compara el resultado de `sha256sum pcmconnector.zip` con el SHA-256 anotado en la versión de GitHub.
