# Actualizaciones desde el panel central

La fase 2 comprende actualizaciones de módulos y temas con dos fuentes aprobadas. Se usará el catálogo oficial de PrestaShop cuando ofrezca el componente y la versión requeridos. También se admitirán ZIP de procedencia autorizada.

## Inventario

El conector comunica el nombre técnico y la versión del tema activo junto con los módulos instalados. Si el tema carece de una versión declarada, el panel la muestra como «Versión sin informar». Los informes de conectores anteriores siguen siendo válidos.

## Planificación y seguimiento

En **Tiendas → Actualizaciones**, un administrador puede seleccionar un módulo inventariado o el tema activo, registrar la versión de destino y elegir la fuente prevista. Para crear un plan se requiere una tienda en línea con una versión instalada conocida y una versión de destino superior. Cada componente puede tener un plan pendiente. El historial registra el alta, la cancelación y la primera vez que un informe de esa tienda muestra exactamente la versión de destino.

En este incremento el cambio del componente se realiza desde el back office de la tienda. «Versión de destino observada» indica que el informe de la tienda coincide con el plan. El panel está pendiente de resolver las versiones disponibles en el catálogo, recibir ZIP y ejecutar las operaciones desde el conector.

## Actualizar el panel existente en un alojamiento

Haz una copia de la base de datos y de los archivos del panel. Extrae el ZIP de la versión de prueba en el mismo directorio y abre la URL habitual. El panel conserva el directorio privado y aplica las migraciones pendientes de la base existente al acceder al nuevo paquete. La cuenta de base de datos necesita permiso para crear y modificar las tablas del panel. [Instalación web](PANEL_INSTALLATION.md)

El conector 0.2.0 amplía el inventario con el tema activo. Para probarlo, actualiza el conector en una tienda de laboratorio y envía un inventario nuevo desde su configuración.

## Validación del incremento

En Chromium, Apache con PHP-FPM 8.4 y MariaDB 11.8 se instaló el panel 0.1.5, se registró y emparejó una tienda de laboratorio y se reemplazó el ZIP del panel. El paquete aplicó la migración al abrir la URL habitual. Se volvió a iniciar sesión con el usuario existente y se conservaron el cliente, la tienda y la conexión. Desde la interfaz se creó un plan de módulo con fuente de catálogo y uno de tema con fuente ZIP. Ambos se verificaron con un informe simulado que incluía las versiones de destino.

PrestaShop 9.2.1 incluye un método `ThemeManager::upgrade()` que devuelve éxito sin cambiar el tema. El ejecutor de temas debe usar un procedimiento que compruebe la versión final y cubra archivos personalizados, tema activo, caché y recuperación. [Código de PrestaShop 9.2.1](https://github.com/PrestaShop/PrestaShop/blob/9.2.1/src/Core/Addon/Theme/ThemeManager.php#L144-L147)

## Secuencia de trabajo

1. Identificar el componente y su versión actual a partir de un informe de la tienda.
2. Elegir la fuente y la versión de destino. El catálogo oficial requiere resolver la disponibilidad y compatibilidad para esa tienda. Los ZIP requieren verificar identidad, procedencia e integridad antes de ser elegibles para ejecutar.
3. Registrar el plan y el resultado de la comprobación. Para la ejecución remota se requiere una tienda de pruebas, un ejecutor compatible con su versión de PrestaShop y un procedimiento de recuperación comprobado.
4. Verificar el resultado con el inventario que devuelve el conector. El estado debe distinguir entre planificación, ejecución y versión observada.

La validación inicial usa entornos de laboratorio. Las tiendas de producción requieren autorización explícita antes de modificarse.
