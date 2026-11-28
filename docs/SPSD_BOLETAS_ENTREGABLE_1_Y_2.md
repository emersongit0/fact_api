# Puente SPSD: boletas, pasos 1 y 2

El endpoint de documentos admite tipo 03 y conserva las facturas anteriores. Nuevas migraciones: 2026_11_28_100000 y 100001. Ejecutar composer install con el lock actualizado (Greenter 5.2.0) y php artisan migrate en el entorno correspondiente, con respaldo previo.

Alcance: boleta DNI al contado/PEN, líneas gravadas simples con una tasa uniforme, resumen exclusivo por operación y consulta de resultado. Empresa y sucursal/serie deben coincidir con el token autorizado. El correlativo lo asigna Laravel; no se recibe del navegador.

La misma operación no cambia de tipo ni de contenido. Se conserva una instantánea del payload. El envío incierto sin ticket no se repite automáticamente. Un ticket no es aceptación: se consulta hasta respuesta fiscal; el CDR es del resumen. El archivo/descarga en SPSD y la adaptación del portal son el siguiente entregable. No se habilitan correcciones de boleta usando las de factura.

La suite SpsdBoletasMySqlTest requiere SPSD_MYSQL_TEST=1 y una base MySQL cuyo nombre empiece por spsd_verificacion_it_. Ejecutar sus migraciones antes de las pruebas. Los tests no se deben dirigir a fact_api_dev ni a otra base de uso. Se incluyen concurrencia, rechazo, estado pendiente, aislamiento de empresa y tasa en XML. SpsdPaymentsMySqlTest conserva las regresiones de facturas.

El informe completo y evidencia de SPSD están en docs/BOLETAS_ENTREGABLE_PASOS_1_Y_2_20261128.md del repositorio SPSD. No publicar credenciales, respaldos ni archivos privados.
