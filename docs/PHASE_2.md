# Actualizaciones desde el panel central

La fase 2 comprende actualizaciones de módulos y temas con dos fuentes aprobadas. Se usará el catálogo oficial de PrestaShop cuando ofrezca el componente y la versión requeridos. También se admitirán ZIP de procedencia autorizada.

## Inventario

El conector comunica el nombre técnico y la versión del tema activo junto con los módulos instalados. Si el tema carece de una versión declarada, el panel la muestra como «Versión sin informar». Los informes de conectores anteriores siguen siendo válidos.

## Secuencia de trabajo

1. Identificar el componente y su versión actual a partir de un informe de la tienda.
2. Elegir la fuente y la versión de destino. El catálogo oficial requiere resolver la disponibilidad y compatibilidad para esa tienda. Los ZIP requieren verificar identidad, procedencia e integridad antes de ser elegibles para ejecutar.
3. Registrar el plan y el resultado de la comprobación. Para la ejecución remota se requiere una tienda de pruebas, un ejecutor compatible con su versión de PrestaShop y un procedimiento de recuperación comprobado.
4. Verificar el resultado con el inventario que devuelve el conector. El estado debe distinguir entre planificación, ejecución y versión observada.

La validación inicial usa entornos de laboratorio. Las tiendas de producción requieren autorización explícita antes de modificarse.
