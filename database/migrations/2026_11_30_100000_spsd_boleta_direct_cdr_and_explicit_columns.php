<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migración SPSD 2026-11-30:
 * 1) Elimina los 4 patrones SELECT * / alias.* en rutinas SPSD activas usando columnas explícitas.
 * 2) Habilita envío directo síncrono (sendBill) de Boletas con CDR real (sin alterar resúmenes históricos).
 */
return new class extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        // 1. Columnas explícitas en spsd_context_find
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_context_find');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_context_find(IN c BIGINT, IN i BIGINT)
SQL SECURITY INVOKER READS SQL DATA
SELECT invoice_id, company_id, order_reference, purpose, payment_reference
  FROM spsd_invoice_contexts
 WHERE company_id = c AND invoice_id = i
SQL_MIG);

        // 2. Columnas explícitas en spsd_correction_find
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_correction_find');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_correction_find(IN c BIGINT, IN r CHAR(36))
SQL SECURITY INVOKER READS SQL DATA
SELECT request_id, company_id, order_reference, target_amount, mode, reason, created_at, updated_at
  FROM spsd_order_corrections
 WHERE company_id = c AND request_id = r
SQL_MIG);

        // 3. Columnas explícitas en spsd_correction_documents
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_correction_documents');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_correction_documents(IN c BIGINT, IN r CHAR(36))
SQL SECURITY INVOKER READS SQL DATA
SELECT n.id, n.company_id, n.branch_id, n.client_id, n.invoice_id, n.tipo_documento, n.serie, n.correlativo,
       n.tipo_doc_afectado, n.num_doc_afectado, n.cod_motivo, n.des_motivo, n.fecha_emision, n.ubl_version,
       n.moneda, n.forma_pago_tipo, n.forma_pago_cuotas, n.detalles, n.leyendas, n.guias, n.datos_adicionales,
       n.valor_venta, n.mto_oper_gravadas, n.mto_oper_exoneradas, n.mto_oper_inafectas, n.mto_oper_gratuitas,
       n.mto_igv, n.mto_isc, n.mto_icbper, n.total_impuestos, n.mto_imp_venta, n.estado_sunat, n.respuesta_sunat,
       n.xml_path, n.cdr_path, n.pdf_path, n.codigo_hash, n.usuario_creacion, n.created_at, n.updated_at,
       n.spsd_correction_key
  FROM spsd_correction_notes l
  JOIN credit_notes n ON n.id = l.note_id
  JOIN spsd_order_corrections b ON b.request_id = l.request_id
 WHERE b.company_id = c AND l.request_id = r
 ORDER BY n.id
SQL_MIG);

        // 4. Columnas explícitas en spsd_boleta_files_lock
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_files_lock');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_boleta_files_lock(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
SQL SECURITY INVOKER MODIFIES SQL DATA
BEGIN
  DECLARE bid BIGINT;
  SELECT b.id INTO bid
    FROM boletas b
    JOIN spsd_boleta_operations s ON s.boleta_id = b.id AND s.company_id = b.company_id
   WHERE s.company_id = c AND s.operation_id = o
   FOR UPDATE;

  SELECT b.id, b.company_id, b.branch_id, b.client_id, b.daily_summary_id, b.tipo_documento, b.serie,
         b.correlativo, b.numero_completo, b.fecha_emision, b.ubl_version, b.tipo_operacion, b.moneda,
         b.metodo_envio, b.valor_venta, b.mto_oper_gravadas, b.mto_oper_exoneradas, b.mto_oper_inafectas,
         b.mto_oper_gratuitas, b.mto_igv_gratuitas, b.mto_igv, b.mto_base_ivap, b.mto_ivap, b.mto_isc,
         b.mto_icbper, b.total_impuestos, b.sub_total, b.mto_imp_venta, b.detalles, b.leyendas,
         b.datos_adicionales, b.xml_path, b.cdr_path, b.pdf_path, b.estado_sunat, b.consulta_cpe_estado,
         b.consulta_cpe_respuesta, b.consulta_cpe_fecha, b.respuesta_sunat, b.codigo_hash,
         b.usuario_creacion, b.created_at, b.updated_at, s.payload
    FROM boletas b
    JOIN spsd_boleta_operations s ON s.boleta_id = b.id AND s.company_id = b.company_id
   WHERE b.id = bid AND s.company_id = c AND s.operation_id = o;
END
SQL_MIG);

        // 5. Actualizar spsd_boleta_find para incluir metodo_envio, cdr_path directo y respuesta_sunat
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_find');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_boleta_find(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
SQL SECURITY INVOKER READS SQL DATA
SELECT b.id, b.numero_completo, b.estado_sunat, b.moneda, b.mto_imp_venta, b.fecha_emision,
       b.metodo_envio, b.xml_path AS boleta_xml_path, b.cdr_path AS boleta_cdr_path, b.respuesta_sunat,
       s.payload, r.id AS resumen_id, r.estado AS resumen_estado, r.ticket, r.correlativo,
       r.fecha_resumen, r.fecha_generacion, r.xml_path, r.cdr_path, r.codigo_respuesta
  FROM spsd_boleta_operations s
  JOIN boletas b ON b.id = s.boleta_id AND b.company_id = s.company_id
  LEFT JOIN spsd_boleta_summaries r ON r.boleta_id = b.id AND r.company_id = b.company_id
 WHERE s.company_id = c AND s.operation_id = o
SQL_MIG);

        // 6. Actualizar spsd_document_files para exponer b.cdr_path cuando la boleta tiene CDR directo
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_document_files');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_document_files(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
SQL SECURITY INVOKER READS SQL DATA
SELECT 'factura' AS tipo, i.id, i.numero_completo AS numero, NULL AS referencia,
       i.estado_sunat AS estado, i.mto_imp_venta AS total, i.fecha_emision AS fecha,
       i.xml_path, i.cdr_path, i.respuesta_sunat
  FROM invoices i
  JOIN spsd_invoice_operations s ON s.invoice_id = i.id AND s.company_id = i.company_id
 WHERE s.company_id = c AND s.operation_id = o
UNION ALL
SELECT 'nota', n.id, CONCAT(n.serie, '-', n.correlativo), n.num_doc_afectado,
       n.estado_sunat, n.mto_imp_venta, n.fecha_emision, n.xml_path, n.cdr_path, n.respuesta_sunat
  FROM credit_notes n
  JOIN spsd_invoice_operations s ON s.invoice_id = n.invoice_id AND s.company_id = n.company_id
 WHERE s.company_id = c AND s.operation_id = o
UNION ALL
SELECT 'boleta', b.id, b.numero_completo, NULL, b.estado_sunat, b.mto_imp_venta, b.fecha_emision,
       b.xml_path, b.cdr_path, b.respuesta_sunat
  FROM boletas b
  JOIN spsd_boleta_operations s ON s.boleta_id = b.id AND s.company_id = b.company_id
 WHERE s.company_id = c AND s.operation_id = o
UNION ALL
SELECT 'resumen', r.id, CONCAT('RC-', DATE_FORMAT(r.fecha_resumen, '%Y%m%d'), '-', r.correlativo),
       b.numero_completo, r.estado, NULL, r.fecha_resumen, r.xml_path, r.cdr_path,
       JSON_OBJECT(
         'code', r.codigo_respuesta,
         'description',
         CASE
           WHEN r.estado = 'ACEPTADO' THEN 'Resumen aceptado por SUNAT beta'
           WHEN r.estado = 'RECHAZADO' THEN 'Resumen rechazado por SUNAT beta'
           ELSE 'Confirmación del resumen pendiente'
         END
       )
  FROM spsd_boleta_summaries r
  JOIN spsd_boleta_operations s ON s.boleta_id = r.boleta_id AND s.company_id = r.company_id
  JOIN boletas b ON b.id = r.boleta_id AND b.company_id = r.company_id
 WHERE s.company_id = c AND s.operation_id = o
SQL_MIG);

        // 7. Reserva atómica para envío directo (sendBill) de boleta
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_direct_claim');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_boleta_direct_claim(
  IN c BIGINT,
  IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin,
  IN monto DECIMAL(14,2)
)
SQL SECURITY INVOKER MODIFIES SQL DATA
BEGIN
  DECLARE bid BIGINT DEFAULT NULL;
  DECLARE reservado INT DEFAULT 0;
  SELECT b.id INTO bid
    FROM boletas b
    JOIN spsd_boleta_operations s ON s.boleta_id = b.id AND s.company_id = b.company_id
    JOIN companies e ON e.id = b.company_id AND e.modo_produccion = 0
   WHERE s.company_id = c
     AND s.operation_id = o
     AND b.mto_imp_venta = monto
     AND b.estado_sunat = 'PENDIENTE'
   FOR UPDATE;

  IF bid IS NOT NULL THEN
    UPDATE boletas
       SET estado_sunat = 'PROCESANDO'
     WHERE id = bid AND company_id = c;
    SET reservado = 1;
  END IF;

  SELECT reservado AS reserved;
END
SQL_MIG);

        // 8. Registro duradero del resultado de envío directo de boleta (XML + CDR + estado)
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_direct_result');
        DB::unprepared(<<<'SQL_MIG'
CREATE PROCEDURE spsd_boleta_direct_result(
  IN c BIGINT,
  IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin,
  IN e VARCHAR(20),
  IN xp VARCHAR(255),
  IN cp VARCHAR(255),
  IN resp LONGTEXT,
  IN digest VARCHAR(255)
)
SQL SECURITY INVOKER MODIFIES SQL DATA
BEGIN
  UPDATE boletas b
    JOIN spsd_boleta_operations s ON s.boleta_id = b.id AND s.company_id = b.company_id
     SET b.estado_sunat = e,
         b.xml_path = COALESCE(xp, b.xml_path),
         b.cdr_path = COALESCE(cp, b.cdr_path),
         b.respuesta_sunat = COALESCE(resp, b.respuesta_sunat),
         b.codigo_hash = COALESCE(digest, b.codigo_hash)
   WHERE s.company_id = c
     AND s.operation_id = o
     AND b.estado_sunat NOT IN ('ACEPTADO', 'RECHAZADO')
     AND e IN ('ACEPTADO', 'RECHAZADO', 'PROCESANDO', 'PENDIENTE');
END
SQL_MIG);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_direct_result');
        DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_direct_claim');
    }
};
