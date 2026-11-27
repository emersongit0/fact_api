<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->index('invoice_id', 'credit_notes_invoice_lookup');
            $table->dropUnique('credit_notes_invoice_id_unique');
            $table->uuid('spsd_correction_key')->nullable();
            $table->unique(['invoice_id','spsd_correction_key'], 'spsd_note_request_unique');
        });
        Schema::create('spsd_order_corrections', function (Blueprint $table) {
            $table->uuid('request_id')->primary();
            $table->foreignId('company_id')->constrained('companies');
            $table->uuid('order_reference');
            $table->decimal('target_amount', 14, 2);
            $table->string('mode', 12);
            $table->string('reason', 250);
            $table->timestamps();
        });
        Schema::create('spsd_correction_notes', function (Blueprint $table) {
            $table->uuid('request_id');
            $table->foreignId('note_id')->constrained('credit_notes');
            $table->primary(['request_id','note_id']);
            $table->foreign('request_id')->references('request_id')->on('spsd_order_corrections');
        });
        if (DB::connection()->getDriverName() === 'sqlite') return;
        DB::unprepared("CREATE PROCEDURE spsd_order_lock(IN c BIGINT,IN o CHAR(36))
          SQL SECURITY INVOKER READS SQL DATA
          SELECT invoice_id FROM spsd_invoice_contexts WHERE company_id=c AND order_reference=o ORDER BY invoice_id LIMIT 1 FOR UPDATE");
        DB::unprepared("CREATE PROCEDURE spsd_correction_find(IN c BIGINT,IN r CHAR(36))
          SQL SECURITY INVOKER READS SQL DATA
          SELECT * FROM spsd_order_corrections WHERE company_id=c AND request_id=r");
        DB::unprepared("CREATE PROCEDURE spsd_correction_reserve(IN c BIGINT,IN r CHAR(36),IN o CHAR(36),IN a DECIMAL(14,2),IN m VARCHAR(12),IN v VARCHAR(250))
          SQL SECURITY INVOKER MODIFIES SQL DATA
          INSERT INTO spsd_order_corrections(request_id,company_id,order_reference,target_amount,mode,reason,created_at,updated_at)
          VALUES(r,c,o,a,m,v,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
        DB::unprepared("CREATE PROCEDURE spsd_order_credited(IN c BIGINT,IN o CHAR(36))
          SQL SECURITY INVOKER READS SQL DATA
          SELECT n.invoice_id,COALESCE(SUM(n.mto_imp_venta),0) AS credited,
            SUM(IF(n.estado_sunat='ACEPTADO',0,1)) AS unconfirmed
          FROM credit_notes n JOIN spsd_invoice_contexts x ON x.invoice_id=n.invoice_id
          WHERE x.company_id=c AND x.order_reference=o GROUP BY n.invoice_id");
        DB::unprepared("CREATE PROCEDURE spsd_correction_link(IN r CHAR(36),IN n BIGINT)
          SQL SECURITY INVOKER MODIFIES SQL DATA INSERT INTO spsd_correction_notes(request_id,note_id) VALUES(r,n)");
        DB::unprepared("CREATE PROCEDURE spsd_correction_documents(IN c BIGINT,IN r CHAR(36))
          SQL SECURITY INVOKER READS SQL DATA
          SELECT n.* FROM spsd_correction_notes l JOIN credit_notes n ON n.id=l.note_id
          JOIN spsd_order_corrections b ON b.request_id=l.request_id WHERE b.company_id=c AND l.request_id=r ORDER BY n.id");
    }
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            foreach (['spsd_order_lock','spsd_correction_find','spsd_correction_reserve','spsd_order_credited','spsd_correction_link','spsd_correction_documents'] as $routine)
                DB::unprepared('DROP PROCEDURE IF EXISTS '.$routine);
        }
        Schema::dropIfExists('spsd_correction_notes');
        Schema::dropIfExists('spsd_order_corrections');
        // No se reconstruye una unicidad que podria invalidar notas ya emitidas.
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropUnique('spsd_note_request_unique');
            $table->dropColumn('spsd_correction_key');
        });
    }
};
