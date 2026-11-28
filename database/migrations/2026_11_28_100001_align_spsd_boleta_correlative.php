<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** La reserva bloquea la empresa; una serie compartida por sucursales no reinicia la numeración fiscal. */
return new class extends Migration {
 public function up(): void {
  if(DB::connection()->getDriverName()==='sqlite')return;
  DB::unprepared(<<<'SQL_BOLETAS'
CREATE PROCEDURE spsd_boleta_correlative(IN c BIGINT, IN b BIGINT, IN s CHAR(4))
SQL SECURITY INVOKER MODIFIES SQL DATA
BEGIN
 DECLARE actual INT UNSIGNED DEFAULT 0;
 DECLARE emitido INT UNSIGNED DEFAULT 0;
 SELECT COALESCE(MAX(r.correlativo_actual),0) INTO actual FROM correlatives r JOIN branches a ON a.id=r.branch_id
 WHERE a.company_id=c AND r.tipo_documento='03' AND r.serie=s;
 SELECT COALESCE(MAX(CAST(correlativo AS UNSIGNED)),0) INTO emitido FROM boletas WHERE company_id=c AND serie=s;
 INSERT INTO correlatives(branch_id,tipo_documento,serie,correlativo_actual,created_at,updated_at)
 SELECT b,'03',s,GREATEST(actual,emitido),NOW(),NOW() FROM branches WHERE id=b AND company_id=c
 ON DUPLICATE KEY UPDATE correlativo_actual=GREATEST(correlativo_actual,actual,emitido),updated_at=NOW();
END
SQL_BOLETAS);
 }
 public function down(): void {if(DB::connection()->getDriverName()!=='sqlite')DB::unprepared('DROP PROCEDURE IF EXISTS spsd_boleta_correlative');}
};
