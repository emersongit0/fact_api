<?php
/** Servidor de pruebas de transporte. Solo CLI, entorno testing y bases descartables; no es una ruta de producción. */
if(PHP_SAPI!=='cli-server'||getenv('SPSD_HTTP_TEST')!=='1'||getenv('APP_ENV')!=='testing'
 ||!preg_match('/^spsd_verificacion_it_[A-Za-z0-9_]+$/D',getenv('DB_DATABASE')?:'')){http_response_code(404);exit;}
$root=dirname(__DIR__,2);require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!preg_match('/^spsd_verificacion_it_[A-Za-z0-9_]+$/D',config('database.connections.mysql.database')))throw new RuntimeException('Base no autorizada.');
$files=getenv('SPSD_TEST_FILES_DIR');if(!$files||!is_dir($files))throw new RuntimeException('Carpeta privada de pruebas no preparada.');
config(['filesystems.disks.public.root'=>$files.'/laravel-public','filesystems.disks.local.root'=>$files.'/laravel-private']);
Illuminate\Support\Facades\Storage::forgetDisk('public');Illuminate\Support\Facades\Storage::forgetDisk('local');

function spsdLocalCdr(string $number):string {
 $xml='<?xml version="1.0" encoding="UTF-8"?><ApplicationResponse xmlns="urn:oasis:names:specification:ubl:schema:xsd:ApplicationResponse-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"><cbc:ID>R-'.$number.'</cbc:ID><cac:DocumentResponse><cac:Response><cbc:ResponseCode>0</cbc:ResponseCode><cbc:Description>Respuesta controlada para pruebas locales</cbc:Description></cac:Response><cac:DocumentReference><cbc:ID>'.$number.'</cbc:ID></cac:DocumentReference></cac:DocumentResponse></ApplicationResponse>';
 $zip=new PhpZip\ZipFile();$zip->addFromString('R-'.$number.'.xml',$xml);$bytes=$zip->outputAsString();$zip->close();return $bytes;
}
class SpsdLocalDocuments extends App\Services\DocumentService {
 public function sendToSunat($document,string $documentType):array {
  if($documentType!=='invoice')throw new RuntimeException('Tipo no previsto en este servidor controlado.');
  $greenter=new App\Services\GreenterService($document->company);
  $xml=$greenter->getXmlSigned($greenter->createInvoice($this->prepareDocumentData($document,'invoice')));
  if(!$xml)throw new RuntimeException('No se pudo firmar el XML de prueba.');
  $document->xml_path=$this->fileService->saveXml($document,$xml);
  $document->cdr_path=$this->fileService->saveCdr($document,spsdLocalCdr($document->numero_completo));
  $document->codigo_hash=$this->extractHashFromXml($xml);$document->estado_sunat='ACEPTADO';
  $document->respuesta_sunat=json_encode(['code'=>'0','description'=>'Aceptación simulada exclusivamente para pruebas locales','notes'=>[]]);
  $document->save();return ['success'=>true];
 }
}
class SpsdLocalSummary extends App\Services\SpsdBoletaGateway {
 public function enviar(App\Models\Boleta $boleta,object $resumen):array {
  $g=new App\Services\GreenterService($boleta->company);$d=['fecha_resumen'=>$resumen->fecha_resumen,'fecha_generacion'=>$resumen->fecha_generacion,
   'correlativo'=>(string)$resumen->correlativo,'detalles'=>[['tipo_documento'=>'03','serie_numero'=>$boleta->numero_completo,'estado'=>'1',
    'cliente_tipo'=>'1','cliente_numero'=>$boleta->client->numero_documento,'total'=>$boleta->mto_imp_venta,
    'mto_oper_gravadas'=>$boleta->mto_oper_gravadas,'mto_igv'=>$boleta->mto_igv]]];
  $xml=$g->getXmlSigned($this->incluirTasa($g->createSummary($d),$boleta));
  $ticket=(string)(8470000000000+$resumen->resumen_id);$file=getenv('SPSD_TEST_FILES_DIR').'/ticket-'.$ticket.'.json';
  file_put_contents($file,json_encode(['consultas'=>0,'numero'=>'RC-'.str_replace('-','',$resumen->fecha_resumen).'-'.$resumen->correlativo]),LOCK_EX);
  return ['success'=>true,'ticket'=>$ticket,'xml'=>$xml];
 }
 public function consultar(App\Models\Boleta $boleta,string $ticket):array {
  if(!preg_match('/^[0-9]+$/D',$ticket))throw new RuntimeException('Ticket incorrecto.');
  $path=getenv('SPSD_TEST_FILES_DIR').'/ticket-'.$ticket.'.json';$state=json_decode(file_get_contents($path),true);$state['consultas']++;
  file_put_contents($path,json_encode($state),LOCK_EX);
  if($state['consultas']===1)return ['success'=>false,'error'=>['code'=>'98']];
  $cdr=new class {public function getCode(){return '0';}};
  return ['success'=>true,'cdr_response'=>$cdr,'cdr_zip'=>spsdLocalCdr($state['numero'])];
 }
}
$mode=getenv('SPSD_HTTP_TEST_MODE')?:'controlado';
if($mode==='controlado') {
 $app->bind(App\Services\DocumentService::class,fn()=>new SpsdLocalDocuments(app(App\Services\FileService::class),app(App\Services\PdfService::class)));
 $app->bind(App\Services\SpsdBoletaGateway::class,SpsdLocalSummary::class);
} elseif($mode!=='beta')throw new RuntimeException('Modo de pruebas desconocido.');
$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);$request=Illuminate\Http\Request::capture();
$response=$kernel->handle($request);$response->send();$kernel->terminate($request,$response);
