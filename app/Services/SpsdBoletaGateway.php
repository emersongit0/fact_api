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
