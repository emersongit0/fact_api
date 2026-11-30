<?php
namespace App\Http\Requests;

/** Alcance inicial SPSD: boleta al contado con DNI, importes pactados y resumen diario. */
class SpsdBoletaRequest extends \App\Http\Requests\Boleta\StoreBoletaRequest
{
 public function rules(): array {
  return array_replace(parent::rules(),[
   'operacion_id'=>'required|uuid','tipo_documento'=>'required|in:03',
   'pedido_ref'=>'required|uuid','finalidad'=>'required|in:VENTA_FINAL',
   'serie'=>'required|regex:/^B[A-Z0-9]{3}$/',
   'moneda'=>'required|in:PEN','forma_pago_tipo'=>'required|in:Contado',
   'forma_pago_cuotas'=>'prohibited','anticipos_operaciones'=>'prohibited',
   'metodo_envio'=>'required|in:individual,resumen_diario','total_esperado'=>'required|decimal:0,2|gt:0',
   'client.tipo_documento'=>'required|in:1','client.numero_documento'=>'required|regex:/^[0-9]{8}$/',
   'client.email'=>'nullable|email|max:100',
   'detalles.*.codigo'=>'required|string|max:50','detalles.*.descripcion'=>'required|string|max:500',
   'detalles.*.cantidad'=>'required|integer|min:1',
   'detalles.*.precio_con_igv'=>'required|numeric|min:0',
   'detalles.*.tip_afe_igv'=>'required|in:10',
  ]);
 }
}
