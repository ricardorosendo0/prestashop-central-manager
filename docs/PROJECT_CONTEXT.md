# PrestaShop Central Manager — contexto maestro para agentes de IA

Fecha de referencia: 2026-12-16. Este documento recoge decisiones conversadas con el propietario. Leer junto con `AGENTS.md` y GitHub Issue #1. Si el código contradice este documento, inspeccionar y comunicar la discrepancia; no asumir que una función está implementada.

## Propósito
Panel central para administrar inicialmente **81 tiendas PrestaShop** de varios clientes, ampliable en el futuro. Gestionar clientes, tiendas, estado de conexiones, inventario de módulos y posteriormente actualizaciones centralizadas con auditoría.

## Decisiones aprobadas
- Backend: **Symfony**, Doctrine ORM/Migrations, Symfony Security, Messenger y Scheduler. No Laravel.
- Frontend: **Vue 3 + Tailwind CSS**.
- Persistencia: MariaDB/MySQL.
- Conector: módulo PHP ligero instalable en cada tienda, compatible desde **PrestaShop 1.7.8.11**, con adaptadores y pruebas separadas para las ramas 1.7, 8 y 9.
- Comunicación: **HTTPS**, preferiblemente polling saliente del conector para recoger trabajos; no depender de SSH, Plesk ni cPanel.
- Repositorio: `ricardorosendo0/prestashop-central-manager`.
- Desarrollo: **Codex Cloud de OpenAI**; trabajar en rama de funcionalidad, pruebas y Pull Request para revisión antes de fusionar a `main`.

## Entorno de Codex Cloud (reportado por el usuario, pendiente de verificar en repositorio)
El usuario leyó un informe de preparación con PHP 8.4, Composer 2.8, Node.js 28 y MariaDB 11.8 vía socket local. Según ese informe se probó una escritura/lectura de Symfony en MariaDB. **Esto no confirma que la aplicación completa esté implementada, ni que esas versiones estén publicadas en el repositorio.** Reutilizar el entorno si existe y comprobar compatibilidad real de las versiones antes de instalar dependencias.

## Primera entrega (fase 1)
1. Estructura reproducible de Symfony con Doctrine y MariaDB, autenticación y autorización.
2. Modelo multi-cliente / aislamiento de datos; entidades y migraciones para usuarios, clientes, tiendas y conexiones.
3. Dashboard con indicadores de estado y datos simulados claramente identificados hasta disponer de conexiones reales.
4. Gestión CRUD de clientes y tiendas, actividad y auditoría.
5. Frontend Vue 3 + Tailwind.
6. Conector PrestaShop instalable con emparejamiento seguro, credenciales revocables, heartbeat/estado, versiones de PrestaShop/PHP e inventario de módulos instalados.
7. Pruebas unitarias/integración, documentación de instalación, reporte de resultados y limitaciones.

## Instalación del panel central en el alojamiento

El panel debe distribuirse como un paquete listo para subir a un directorio del alojamiento, con las dependencias PHP y el frontend compilado incluidos. La instalación debe poder completarse desde el navegador, sin SSH, terminal, Composer ni npm en el servidor.

1. Subir y extraer el paquete en el directorio elegido, proteger temporalmente esa carpeta con la autenticación del alojamiento y abrir su URL HTTPS. El panel debe funcionar también bajo una ruta como `/central-manager/`.
2. Introducir los datos de conexión a una base MariaDB o MySQL ya creada. El asistente debe comprobar la conexión y aplicar las migraciones.
3. Crear la primera cuenta administradora desde el asistente e iniciar sesión en el panel. Tras completarse la instalación, el asistente debe quedar cerrado y la configuración privada debe quedar fuera del acceso web.

La prueba de aceptación es completar ese flujo con el paquete publicado y una base vacía. El paquete incluye el instalador web, las dependencias PHP y el frontend compilado. Composer, Node.js y npm se usan al preparar la distribución. El alojamiento necesita PHP con PDO MySQL, HTTPS y un directorio escribible fuera de la raíz pública. El paquete admite rutas por el propio `index.php`, con independencia de las reglas de reescritura del servidor. [Guía de instalación](PANEL_INSTALLATION.md)

## Restricciones de seguridad
- No conectar ni modificar tiendas de producción sin autorización explícita.
- **No ejecutar actualizaciones reales de módulos durante fase 1**.
- No subir contraseñas, tokens ni secretos al repositorio.
- HTTPS, validación de firmas/credenciales, aislamiento de tenants, registro de acciones sensibles, idempotencia, reintentos limitados y timeouts.
- No ejecutar comandos arbitrarios recibidos del conector o de la red.
- La compatibilidad con cada versión de PrestaShop debe verificarse; no presumir APIs idénticas.

## Desarrollo posterior, no incluido en fase 1
Orquestación de actualizaciones de módulos y temas con sondeo del conector, historial, compatibilidad y recuperación. Las fuentes aprobadas son el catálogo oficial de PrestaShop y archivos ZIP de procedencia autorizada. El desarrollo y la validación se realizan por incrementos en tiendas de prueba. Consulta el [estado de la fase 2](PHASE_2.md).

## Protocolo para Codex Cloud
1. Leer `AGENTS.md`, este documento, `README.md` e Issue #1 antes de programar.
2. Inspeccionar ramas, PRs y código existente para evitar duplicar trabajo.
3. Confirmar qué parte del entorno está realmente lista; no reinstalar sin necesidad.
4. Implementar por incrementos en rama nueva y ejecutar pruebas reales.
5. Publicar PR con archivos cambiados, comandos de prueba, resultados y bloqueos.
6. No fusionar a `main` sin revisión.

## Continuidad de contexto
Este archivo es la referencia persistente compartida entre conversaciones de ChatGPT y tareas de Codex que lean el repositorio. **No crea por sí solo un agente conectado ni inicia tareas de Codex Cloud.** Actualizarlo mediante PR cuando se aprueben nuevas decisiones de arquitectura.
