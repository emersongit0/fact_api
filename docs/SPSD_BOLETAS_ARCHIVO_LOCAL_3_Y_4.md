# SPSD: archivo de boletas y resumen

28/11/2026. Complementa `SPSD_BOLETAS_ENTREGABLE_1_Y_2.md`.

El puente conserva una sola boleta por pedido y una sola operación. Ahora el listado y la descarga del puente incluyen PDF/XML de boleta y XML/CDR de su resumen, solamente cuando existen. No se crea CDR individual de boleta ni PDF de resumen.

`SpsdBoletaFiles` conserva las copias en disco privado `local`, registra tamaño y SHA-256 en la operación y comprueba su integridad antes de descargarlas. Un archivo registrado que falta o fue alterado produce un fallo; no se reemplaza silenciosamente. Los archivos anteriores se pueden leer desde su disco original. No se publican rutas privadas en la respuesta del listado.

El receptor y los datos legales del emisor/sucursal se congelan en la operación de boleta. Se utilizan para generar sus archivos; no se modifica la ficha maestra para construir el documento. El listado/descarga no envía nada a SUNAT. Los endpoints genéricos bloquean las mutaciones/descargas de boletas vinculadas al puente; debe utilizarse su operación y empresa autorizadas.

Migración nueva: `2026_11_28_100002_archive_spsd_boletas.php`. Aplicada a `fact_api_dev` con respaldo privado. No se modificaron migraciones anteriores.

Pruebas: 20 casos MySQL / 156 verificaciones correctas, con pruebas de archivo privado, idempotencia, cambio de ficha, alteración de copia, archivos de resumen, aislamiento de empresa y regresión de factura.

`tests/Support/SpsdControlledRouter.php` es solo un servidor CLI de pruebas HTTP: exige APP_ENV=testing, indicador de prueba y base con prefijo estricto `spsd_verificacion_it_`. Su modo controlado sustituye el transporte SUNAT, identifica su CDR como respuesta de prueba y no se registra como ruta de producción. El modo beta utiliza el transporte real únicamente en esas bases descartables. No instalarlo como entrada web pública.

Los resultados del recorrido completo y las comprobaciones de aceptación real están en el documento SPSD `docs/BOLETAS_ENTREGABLE_PASOS_3_Y_4_20261128.md` y su evidencia. Un resultado controlado no prueba aceptación externa ni la validez criptográfica de la firma de una CDR.
