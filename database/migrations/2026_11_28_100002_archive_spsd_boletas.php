<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** Archivos de boleta y resumen por operación; no modifica los documentos de factura existentes. */
return new class extends Migration {
 public function up():void {
 if(DB::connection()->getDriverName()==='sqlite')return;
 DB::unprepared('DROP PROCEDURE spsd_document_files');
 DB::unprepared(<<<'SQL_ARCHIVOS'
CREATE PROCEDURE spsd_document_files(
          IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
          SQL SECURITY INVOKER READS SQL DATA
          SELECT 'factura' AS tipo,i.id,i.numero_completo AS numero,NULL AS referencia,
            i.estado_sunat AS estado,i.mto_imp_venta AS total,i.fecha_emision AS fecha,
            i.xml_path,i.cdr_path,i.respuesta_sunat
          FROM invoices i JOIN spsd_invoice_operations s ON s.invoice_id=i.id AND s.company_id=i.company_id
          WHERE s.company_id=c AND s.operation_id=o
          UNION ALL
          SELECT 'nota',n.id,CONCAT(n.serie,'-',n.correlativo),n.num_doc_afectado,
            n.estado_sunat,n.mto_imp_venta,n.fecha_emision,n.xml_path,n.cdr_path,n.respuesta_sunat
          FROM credit_notes n JOIN spsd_invoice_operations s ON s.invoice_id=n.invoice_id AND s.company_id=n.company_id
          WHERE s.company_id=c AND s.operation_id=o UNION ALL
 SELECT 'boleta',b.id,b.numero_completo,NULL,b.estado_sunat,b.mto_imp_venta,b.fecha_emision,b.xml_path,NULL,b.respuesta_sunat
 FROM boletas b JOIN spsd_boleta_operations s ON s.boleta_id=b.id AND s.company_id=b.company_id
 WHERE s.company_id=c AND s.operation_id=o
 UNION ALL
 SELECT 'resumen',r.id,CONCAT('RC-',DATE_FORMAT(r.fecha_resumen,'%Y%m%d'),'-',r.correlativo),b.numero_completo,
 r.estado,NULL,r.fecha_resumen,r.xml_path,r.cdr_path,
 JSON_OBJECT('code',r.codigo_respuesta,'description',CASE WHEN r.estado='ACEPTADO' THEN 'Resumen aceptado por SUNAT beta'
 WHEN r.estado='RECHAZADO' THEN 'Resumen rechazado por SUNAT beta' ELSE 'Confirmación del resumen pendiente' END)
 FROM spsd_boleta_summaries r JOIN spsd_boleta_operations s ON s.boleta_id=r.boleta_id AND s.company_id=r.company_id
 JOIN boletas b ON b.id=r.boleta_id AND b.company_id=r.company_id WHERE s.company_id=c AND s.operation_id=o
SQL_ARCHIVOS);
 DB::unprepared(<<<'SQL_ARCHIVOS'
CREATE PROCEDURE spsd_boleta_files_lock(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
 SQL SECURITY INVOKER MODIFIES SQL DATA BEGIN
 DECLARE bid BIGINT;
 SELECT b.id INTO bid FROM boletas b JOIN spsd_boleta_operations s ON s.boleta_id=b.id AND s.company_id=b.company_id
 WHERE s.company_id=c AND s.operation_id=o FOR UPDATE;
 SELECT b.*,s.payload FROM boletas b JOIN spsd_boleta_operations s ON s.boleta_id=b.id AND s.company_id=b.company_id
 WHERE b.id=bid AND s.company_id=c AND s.operation_id=o;
 END
SQL_ARCHIVOS);
 DB::unprepared(<<<'SQL_ARCHIVOS'
CREATE PROCEDURE spsd_boleta_files_record(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin, IN j JSON, IN digest VARCHAR(255))
 SQL SECURITY INVOKER MODIFIES SQL DATA BEGIN
 IF NOT EXISTS(SELECT 1 FROM spsd_boleta_operations WHERE company_id=c AND operation_id=o AND boleta_id IS NOT NULL)
 OR JSON_UNQUOTE(JSON_EXTRACT(j,'$.xml.ruta')) NOT LIKE CONCAT('spsd/boletas/',c,'/',o,'/%')
 OR JSON_UNQUOTE(JSON_EXTRACT(j,'$.pdf.ruta')) NOT LIKE CONCAT('spsd/boletas/',c,'/',o,'/%') THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Identidad de archivos incompatible'; END IF;
 IF EXISTS(SELECT 1 FROM spsd_boleta_operations WHERE company_id=c AND operation_id=o AND JSON_EXTRACT(payload,'$._archivos') IS NOT NULL
 AND (JSON_UNQUOTE(JSON_EXTRACT(payload,'$._archivos.xml.sha256'))<>JSON_UNQUOTE(JSON_EXTRACT(j,'$.xml.sha256'))
 OR JSON_UNQUOTE(JSON_EXTRACT(payload,'$._archivos.pdf.sha256'))<>JSON_UNQUOTE(JSON_EXTRACT(j,'$.pdf.sha256')))) THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Los archivos registrados son inmutables'; END IF;
 UPDATE boletas b JOIN spsd_boleta_operations s ON s.boleta_id=b.id AND s.company_id=b.company_id
 SET b.xml_path=JSON_UNQUOTE(JSON_EXTRACT(j,'$.xml.ruta')),b.pdf_path=JSON_UNQUOTE(JSON_EXTRACT(j,'$.pdf.ruta')),b.codigo_hash=digest
 WHERE s.company_id=c AND s.operation_id=o;
 UPDATE spsd_boleta_operations SET payload=JSON_SET(payload,'$._archivos',j) WHERE company_id=c AND operation_id=o;
 END
SQL_ARCHIVOS);
 DB::unprepared(<<<'SQL_ARCHIVOS'
CREATE PROCEDURE spsd_boleta_operation_by_document(IN bid BIGINT)
 SQL SECURITY INVOKER READS SQL DATA SELECT company_id,operation_id FROM spsd_boleta_operations WHERE boleta_id=bid
SQL_ARCHIVOS);
 }
 public function down():void {
 if(DB::connection()->getDriverName()==='sqlite')return;
 DB::unprepared('DROP PROCEDURE spsd_document_files');
 DB::unprepared(<<<'SQL_ARCHIVOS'
CREATE PROCEDURE spsd_document_files(
          IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
          SQL SECURITY INVOKER READS SQL DATA
          SELECT 'factura' AS tipo,i.id,i.numero_completo AS numero,NULL AS referencia,
            i.estado_sunat AS estado,i.mto_imp_venta AS total,i.fecha_emision AS fecha,
            i.xml_path,i.cdr_path,i.respuesta_sunat
          FROM invoices i JOIN spsd_invoice_operations s ON s.invoice_id=i.id AND s.company_id=i.company_id
          WHERE s.company_id=c AND s.operation_id=o
          UNION ALL
          SELECT 'nota',n.id,CONCAT(n.serie,'-',n.correlativo),n.num_doc_afectado,
            n.estado_sunat,n.mto_imp_venta,n.fecha_emision,n.xml_path,n.cdr_path,n.respuesta_sunat
          FROM credit_notes n JOIN spsd_invoice_operations s ON s.invoice_id=n.invoice_id AND s.company_id=n.company_id
          WHERE s.company_id=c AND s.operation_id=o
SQL_ARCHIVOS);
 DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_files_lock');
 DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_files_record');
 DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_operation_by_document');
 }
};
