<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Puente de boletas: identidad compartida, reserva durable y resumen exclusivo por operaciÃ³n. */
return new class extends Migration {
 public function up(): void {
  if (DB::connection()->getDriverName() === 'sqlite') return;
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE TABLE spsd_document_identities(company_id BIGINT UNSIGNED NOT NULL,operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,document_type CHAR(2) NOT NULL,PRIMARY KEY(company_id,operation_id)) ENGINE=InnoDB
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE TABLE spsd_boleta_operations(company_id BIGINT UNSIGNED NOT NULL,operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,fingerprint CHAR(64) NOT NULL,pedido_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,payload JSON NOT NULL,boleta_id BIGINT UNSIGNED NULL UNIQUE,PRIMARY KEY(company_id,operation_id),UNIQUE KEY uq_spsd_boleta_pedido(company_id,pedido_ref),FOREIGN KEY(boleta_id) REFERENCES boletas(id)) ENGINE=InnoDB
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE TABLE spsd_boleta_summary_counters(company_id BIGINT UNSIGNED NOT NULL,fecha_resumen DATE NOT NULL,secuencia INT UNSIGNED NOT NULL,PRIMARY KEY(company_id,fecha_resumen)) ENGINE=InnoDB
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE TABLE spsd_boleta_summaries(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,company_id BIGINT UNSIGNED NOT NULL,boleta_id BIGINT UNSIGNED NOT NULL UNIQUE,correlativo INT UNSIGNED NOT NULL,fecha_resumen DATE NOT NULL,fecha_generacion DATE NOT NULL,estado VARCHAR(20) NOT NULL,ticket VARCHAR(255) NULL,xml_path VARCHAR(255) NULL,cdr_path VARCHAR(255) NULL,codigo_respuesta VARCHAR(20) NULL,UNIQUE KEY uq_spsd_resumen(company_id,fecha_resumen,correlativo),FOREIGN KEY(boleta_id) REFERENCES boletas(id)) ENGINE=InnoDB
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
INSERT INTO spsd_document_identities SELECT company_id,operation_id,'01' FROM spsd_invoice_operations
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_document_identity(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin, IN t CHAR(2))
SQL SECURITY INVOKER MODIFIES SQL DATA BEGIN
 INSERT INTO spsd_document_identities VALUES(c,o,t) ON DUPLICATE KEY UPDATE operation_id=operation_id;
 SELECT document_type FROM spsd_document_identities WHERE company_id=c AND operation_id=o FOR UPDATE;
END
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_boleta_reserve(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin, IN h CHAR(64), IN p CHAR(36), IN j JSON)
SQL SECURITY INVOKER MODIFIES SQL DATA BEGIN
 DECLARE empresa BIGINT;
 SELECT id INTO empresa FROM companies WHERE id=c FOR UPDATE;
 INSERT INTO spsd_boleta_operations(company_id,operation_id,fingerprint,pedido_ref,payload) VALUES(c,o,h,p,j)
 ON DUPLICATE KEY UPDATE operation_id=operation_id;
 SELECT fingerprint,boleta_id FROM spsd_boleta_operations WHERE company_id=c AND operation_id=o FOR UPDATE;
END
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_boleta_link(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin, IN bid BIGINT)
SQL SECURITY INVOKER MODIFIES SQL DATA
UPDATE spsd_boleta_operations s JOIN boletas b ON b.id=bid AND b.company_id=c
SET s.boleta_id=b.id WHERE s.company_id=c AND s.operation_id=o AND s.boleta_id IS NULL
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_boleta_find(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin)
SQL SECURITY INVOKER READS SQL DATA
 SELECT b.id,b.numero_completo,b.estado_sunat,b.moneda,b.mto_imp_venta,b.fecha_emision,
 s.payload,r.id AS resumen_id,r.estado AS resumen_estado,r.ticket,r.correlativo,r.fecha_resumen,r.fecha_generacion,
 r.xml_path,r.cdr_path,r.codigo_respuesta
 FROM spsd_boleta_operations s JOIN boletas b ON b.id=s.boleta_id AND b.company_id=s.company_id
 LEFT JOIN spsd_boleta_summaries r ON r.boleta_id=b.id AND r.company_id=b.company_id
 WHERE s.company_id=c AND s.operation_id=o
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_boleta_summary_claim(IN c BIGINT, IN o CHAR(36) CHARACTER SET ascii COLLATE ascii_bin, IN monto DECIMAL(14,2), IN hoy DATE)
SQL SECURITY INVOKER MODIFIES SQL DATA BEGIN
 DECLARE bid BIGINT DEFAULT NULL; DECLARE fecha DATE; DECLARE empresa BIGINT; DECLARE reservado INT DEFAULT 0;
 SELECT id INTO empresa FROM companies WHERE id=c AND modo_produccion=0 FOR UPDATE;
 IF empresa IS NOT NULL THEN
 SELECT b.id,DATE(b.fecha_emision) INTO bid,fecha FROM boletas b JOIN spsd_boleta_operations s ON s.boleta_id=b.id AND s.company_id=b.company_id
 WHERE s.company_id=c AND s.operation_id=o AND b.mto_imp_venta=monto FOR UPDATE;
 IF bid IS NOT NULL AND NOT EXISTS(SELECT 1 FROM spsd_boleta_summaries WHERE boleta_id=bid) THEN
 INSERT INTO spsd_boleta_summary_counters VALUES(c,fecha,1) ON DUPLICATE KEY UPDATE secuencia=secuencia+1;
 INSERT INTO spsd_boleta_summaries(company_id,boleta_id,correlativo,fecha_resumen,fecha_generacion,estado)
 SELECT c,bid,secuencia,fecha,hoy,'PROCESANDO' FROM spsd_boleta_summary_counters WHERE company_id=c AND fecha_resumen=fecha;
 SET reservado=1;
 UPDATE boletas SET estado_sunat='PROCESANDO' WHERE id=bid;
 END IF;
 END IF;
 SELECT reservado AS reserved;
END
SQL_BOLETAS);
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_boleta_summary_result(IN c BIGINT, IN rid BIGINT, IN e VARCHAR(20), IN ti VARCHAR(255), IN xp VARCHAR(255), IN cp VARCHAR(255), IN cod VARCHAR(20))
SQL SECURITY INVOKER MODIFIES SQL DATA BEGIN
 UPDATE spsd_boleta_summaries SET estado=e,ticket=COALESCE(ti,ticket),xml_path=COALESCE(xp,xml_path),cdr_path=COALESCE(cp,cdr_path),codigo_respuesta=cod
 WHERE id=rid AND company_id=c AND estado NOT IN ('ACEPTADO','RECHAZADO') AND e IN ('ENVIADO','PROCESANDO','ACEPTADO','RECHAZADO','INCIERTO');
 UPDATE boletas b JOIN spsd_boleta_summaries r ON r.boleta_id=b.id AND r.company_id=b.company_id
 SET b.estado_sunat=CASE WHEN r.estado IN ('ACEPTADO','RECHAZADO') THEN r.estado ELSE 'PROCESANDO' END
 WHERE r.id=rid AND r.company_id=c;
END
SQL_BOLETAS);
 }
 public function down(): void {
  if (DB::connection()->getDriverName() === 'sqlite') return;
  DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_summary_result');
  DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_summary_claim');
  DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_find');
  DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_link');
  DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_reserve');
  DB::unprepared('DROP PROCEDURE IF EXISTS spsd_document_identity');
  DB::unprepared('DROP TABLE IF EXISTS spsd_boleta_summaries');
  DB::unprepared('DROP TABLE IF EXISTS spsd_boleta_summary_counters');
  DB::unprepared('DROP TABLE IF EXISTS spsd_boleta_operations');
  DB::unprepared('DROP TABLE IF EXISTS spsd_document_identities');
 }
};
