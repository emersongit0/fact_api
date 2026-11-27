<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\CreditNote;
use Illuminate\Support\Facades\DB;

/** Distribuye una correccion comercial entre documentos sin acreditar dos veces el mismo importe. */
class SpsdOrderCorrectionService
{
    public function __construct(private DocumentService $documents) {}

    public function prepare(int $company, int $invoiceId, array $data): array
    {
        return DB::transaction(function () use ($company, $invoiceId, $data) {
            $context = DB::selectOne('CALL spsd_context_find(?, ?)', [$company, $invoiceId]);
            abort_if(!$context, 409, 'Este documento utiliza el recorrido historico de correcciones.');
            $order = $context->order_reference;
            DB::selectOne('CALL spsd_order_lock(?, ?)', [$company, $order]);
            $existing = DB::selectOne('CALL spsd_correction_find(?, ?)', [$company, $data['correccion_ref']]);
            if ($existing) {
                abort_unless($existing->order_reference === $order && $existing->reason === $data['motivo']
                    && $existing->mode === $data['modo'] && bccomp($existing->target_amount, $data['importe_objetivo'], 2) === 0,
                    409, 'La correccion ya tiene otros datos.');
                return DB::select('CALL spsd_correction_documents(?, ?)', [$company, $data['correccion_ref']]);
            }
            $rows = DB::select('CALL spsd_order_documents(?, ?)', [$company, $order]);
            $credited = collect(DB::select('CALL spsd_order_credited(?, ?)', [$company, $order]))->keyBy('invoice_id');
            abort_if($credited->contains(fn($r) => (int)$r->unconfirmed > 0), 409, 'Hay notas anteriores pendientes de confirmar.');
            $coverage = '0.00'; $previous = '0.00';
            foreach ($rows as $row) {
                abort_unless($row->estado_sunat === 'ACEPTADO' && $row->cdr_path
                    && $row->client_id === $rows[0]->client_id && $row->moneda === $rows[0]->moneda, 409, 'Faltan comprobantes aceptados compatibles.');
                $coverage = bcadd($coverage, $row->mto_imp_venta, 2);
                $previous = bcadd($previous, $credited->get($row->id)->credited ?? '0.00', 2);
            }
            $target = (string)$data['importe_objetivo'];
            abort_if(bccomp($target, $coverage, 2) > 0 || bccomp($target, $previous, 2) <= 0,
                409, 'El importe objetivo supera lo facturado o ya fue acreditado.');
            DB::statement('CALL spsd_correction_reserve(?, ?, ?, ?, ?, ?)', [$company, $data['correccion_ref'], $order,
                $target, $data['modo'], $data['motivo']]);
            $remaining = bcsub($target, $previous, 2);
            // La devolucion fisica ya se valida en SPSD. Se imputa a los documentos por orden y hasta su saldo fiscal disponible.
            foreach ($rows as $row) {
                if (bccomp($remaining, '0.00', 2) === 0) break;
                $available = bcsub($row->mto_imp_venta, $credited->get($row->id)->credited ?? '0.00', 2);
                if (bccomp($available, '0.00', 2) <= 0) continue;
                $amount = bccomp($remaining, $available, 2) < 0 ? $remaining : $available;
                $invoice = Invoice::with(['company','client'])->lockForUpdate()->findOrFail($row->id);
                abort_if($invoice->company->modo_produccion || $invoice->company->getInvoiceEndpoint() !== 'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService', 409, 'La correccion del pedido solo esta habilitada en beta.');
                $details = $invoice->detalles;
                $rate = (string)($details[0]['porcentaje_igv'] ?? '0');
                foreach ($details as $detail) {
                    abort_unless(($detail['tip_afe_igv'] ?? null) === '10' && bccomp((string)($detail['porcentaje_igv'] ?? 0), $rate, 2) === 0
                        && empty($detail['isc']) && empty($detail['icbper']) && empty($detail['ivap']) && empty($detail['descuentos']),
                        409, 'La correccion por importe requiere productos gravados a la misma tasa.');
                }
                abort_unless(bccomp($rate, '0', 2) > 0, 409, 'Revise la tasa del documento.');
                $base = bcdiv($amount, bcadd('1', bcdiv($rate, '100', 8), 8), 10);
                $note = $this->documents->createCreditNote([
                    'invoice_id'=>$invoice->id,'company_id'=>$company,'branch_id'=>$invoice->branch_id,'serie'=>$invoice->serie,
                    'client'=>$invoice->client->toArray(),'moneda'=>$invoice->moneda,'tipo_doc_afectado'=>'01',
                    'num_doc_afectado'=>$invoice->numero_completo,'cod_motivo'=>$data['modo']==='TOTAL'?'01':'07',
                    'des_motivo'=>$data['motivo'],'fecha_emision'=>now('America/Lima')->toDateString(),
                    'datos_adicionales'=>['pedido_ref'=>$order,'correccion_ref'=>$data['correccion_ref'],
                        'linea_pedido'=>$data['linea'] ?? null,'cantidad_devuelta'=>$data['cantidad'] ?? null],
                    'detalles'=>[['codigo'=>$details[0]['codigo'] ?? 'CORRECCION','descripcion'=>
                        ($data['modo']==='TOTAL'?'Anulacion':'Devolucion').' del pedido '.$order.'; documento '.$invoice->numero_completo,
                        'unidad'=>$details[0]['unidad'],'cantidad'=>1,'mto_valor_unitario'=>(float)$base,
                        'precio_con_igv'=>(float)$amount,'porcentaje_igv'=>(float)$rate,'tip_afe_igv'=>'10']],
                ]);
                abort_unless(bccomp($note->mto_imp_venta, $amount, 2) === 0, 409, 'Los importes de la nota no concilian.');
                $note->spsd_correction_key=$data['correccion_ref'];$note->save();
                DB::statement('CALL spsd_correction_link(?, ?)', [$data['correccion_ref'],$note->id]);
                $remaining=bcsub($remaining,$amount,2);
            }
            abort_unless(bccomp($remaining, '0.00', 2) === 0, 409, 'Falta cobertura fiscal para la correccion.');
            return DB::select('CALL spsd_correction_documents(?, ?)', [$company, $data['correccion_ref']]);
        });
    }

    public function send(int $company, array $notes, array $data): array
    {
        $accepted=true;$result=[];
        foreach ($notes as $row) {
            $note=CreditNote::with(['company','branch','client'])->findOrFail($row->id);
            $claim=DB::selectOne('CALL spsd_claim_credit_note(?, ?)',[$company,$note->id]);
            if ((int)$claim->reserved===1) $this->documents->sendToSunat($note,'credit_note');
            $note->refresh();$accepted=$accepted && $note->estado_sunat==='ACEPTADO' && !empty($note->cdr_path);
            $result[]=['nota'=>$note->numero_completo,'factura'=>$note->num_doc_afectado,'importe'=>$note->mto_imp_venta,'estado'=>$note->estado_sunat];
        }
        return ['nota'=>'PED-'.substr(str_replace('-','',$data['correccion_ref']),0,12),'total'=>$data['importe_objetivo'],
            'estado'=>$accepted?'ACEPTADO':'PENDIENTE','documentos'=>$result,'correccion_ref'=>$data['correccion_ref']];
    }
}
