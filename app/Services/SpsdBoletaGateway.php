<?php
namespace App\Services;
use App\Models\Boleta;

/** Única frontera con SUNAT: se sustituye por un simulador en las pruebas de integración. */
class SpsdBoletaGateway {
 public function enviar(Boleta $boleta, object $resumen): array {
  $greenter=new GreenterService($boleta->company);
  $data=['fecha_resumen'=>$resumen->fecha_resumen,'fecha_generacion'=>$resumen->fecha_generacion,
   'correlativo'=>(string)$resumen->correlativo,'detalles'=>[[
    'tipo_documento'=>'03','serie_numero'=>$boleta->numero_completo,'estado'=>'1',
    'cliente_tipo'=>'1','cliente_numero'=>$boleta->client->numero_documento,
    'total'=>$boleta->mto_imp_venta,'mto_oper_gravadas'=>$boleta->mto_oper_gravadas,
    'mto_oper_exoneradas'=>$boleta->mto_oper_exoneradas,'mto_oper_inafectas'=>$boleta->mto_oper_inafectas,
    'mto_igv'=>$boleta->mto_igv,
   ]]];
  return $greenter->sendSummaryDocument($this->incluirTasa($greenter->createSummary($data),$boleta));
 }
 /** Envío síncrono directo (sendBill) de Boleta tipo 03 para obtener CDR real inmediato sin depender de getStatus. */
 public function enviarDirecto(Boleta $boleta, array $payload = []): array {
  $greenter=new GreenterService($boleta->company);
  $client=$payload['client'] ?? [
   'tipo_documento'=>$boleta->client->tipo_documento,
   'numero_documento'=>$boleta->client->numero_documento,
   'razon_social'=>$boleta->client->razon_social,
   'direccion'=>$boleta->client->direccion,
  ];
  $detalles=is_array($boleta->detalles)?$boleta->detalles:json_decode((string)$boleta->detalles,true);
  $leyendas=is_array($boleta->leyendas)?$boleta->leyendas:json_decode((string)$boleta->leyendas,true);
  $doc=$greenter->createBoleta([
   'serie'=>$boleta->serie,
   'correlativo'=>$boleta->correlativo,
   'fecha_emision'=>$boleta->fecha_emision instanceof \DateTimeInterface
    ?$boleta->fecha_emision->format('Y-m-d'):substr((string)$boleta->fecha_emision,0,10),
   'ubl_version'=>$boleta->ubl_version ?? '2.1',
   'tipo_operacion'=>$boleta->tipo_operacion ?? '0101',
   'moneda'=>$boleta->moneda ?? 'PEN',
   'forma_pago_tipo'=>'Contado',
   'client'=>$client,
   'valor_venta'=>$boleta->valor_venta,
   'mto_oper_gravadas'=>$boleta->mto_oper_gravadas,
   'mto_oper_exoneradas'=>$boleta->mto_oper_exoneradas ?? 0,
   'mto_oper_inafectas'=>$boleta->mto_oper_inafectas ?? 0,
   'mto_oper_gratuitas'=>$boleta->mto_oper_gratuitas ?? 0,
   'mto_igv_gratuitas'=>$boleta->mto_igv_gratuitas ?? 0,
   'mto_igv'=>$boleta->mto_igv,
   'mto_isc'=>$boleta->mto_isc ?? 0,
   'mto_icbper'=>$boleta->mto_icbper ?? 0,
   'total_impuestos'=>$boleta->total_impuestos,
   'sub_total'=>$boleta->sub_total,
   'mto_imp_venta'=>$boleta->mto_imp_venta,
   'detalles'=>$detalles ?? [],
   'leyendas'=>$leyendas ?? [],
  ]);
  return $greenter->sendDocument($doc);
 }
 /** La tasa procede del detalle confirmado; no se supone 18 ni se cambia el precio. */
 public function incluirTasa(\Greenter\Model\Summary\Summary $summary,Boleta $boleta): \Greenter\Model\Summary\Summary {
  $rates=array_values(array_unique(array_map(fn($d)=>number_format((float)$d['porcentaje_igv'],5,'.',''),$boleta->detalles)));
  if(count($rates)!==1) throw new \InvalidArgumentException('El alcance inicial requiere una tasa de IGV uniforme.');
  foreach($summary->getDetails() as $detail) $detail->setPorcentajeIgv((float)$rates[0]);
  return $summary;
 }
 public function consultar(Boleta $boleta, string $ticket): array {
  return (new GreenterService($boleta->company))->checkSummaryStatus($ticket);
 }
}
