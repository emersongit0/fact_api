<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('spsd_invoice_contexts', function (Blueprint $table) {
            $table->foreignId('invoice_id')->primary()->constrained('invoices');
            $table->foreignId('company_id')->constrained('companies');
            $table->uuid('order_reference');
            $table->string('purpose', 20);
            $table->string('payment_reference', 100)->nullable();
            $table->unique(['company_id', 'payment_reference']);
            $table->index(['company_id', 'order_reference']);
        });
        if (DB::connection()->getDriverName() === 'sqlite') return;
        DB::unprepared("CREATE PROCEDURE spsd_context_store(IN i BIGINT, IN c BIGINT,
          IN o CHAR(36), IN p VARCHAR(20), IN r VARCHAR(100))
          SQL SECURITY INVOKER MODIFIES SQL DATA
          BEGIN
            IF NOT EXISTS(SELECT 1 FROM invoices WHERE id=i AND company_id=c) OR p NOT IN ('PAGO','ANTICIPO','VENTA_FINAL')
              OR (p='PAGO' AND (r IS NULL OR r='')) THEN SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=58001; END IF;
            INSERT INTO spsd_invoice_contexts(invoice_id,company_id,order_reference,purpose,payment_reference)
            VALUES(i,c,o,p,r);
          END");
        DB::unprepared("CREATE PROCEDURE spsd_order_documents(IN c BIGINT, IN o CHAR(36))
          SQL SECURITY INVOKER READS SQL DATA
          SELECT i.id,i.numero_completo,i.mto_imp_venta,i.mto_anticipos,i.moneda,i.client_id,i.estado_sunat,i.cdr_path
          FROM invoices i JOIN spsd_invoice_contexts x ON x.invoice_id=i.id
          WHERE x.company_id=c AND x.order_reference=o ORDER BY i.id");
        DB::unprepared("CREATE PROCEDURE spsd_context_find(IN c BIGINT, IN i BIGINT)
          SQL SECURITY INVOKER READS SQL DATA
          SELECT * FROM spsd_invoice_contexts WHERE company_id=c AND invoice_id=i");
    }
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            foreach (['spsd_context_store','spsd_order_documents','spsd_context_find'] as $name)
                DB::unprepared('DROP PROCEDURE IF EXISTS '.$name);
        }
        Schema::dropIfExists('spsd_invoice_contexts');
    }
};
