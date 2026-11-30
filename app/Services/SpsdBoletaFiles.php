<?php
namespace App\Services;
use App\Models\{Boleta,Client};
use Illuminate\Support\Facades\{DB,Storage};

/** Copias privadas e inmutables por operación; el receptor se obtiene de la solicitud guardada. */
class SpsdBoletaFiles {
 public function __construct(private DocumentService $documents,private PdfService $pdf) {}
 public function ensure(int $company,string $operation): void {
  DB::transaction(function() use($company,$operation) {
   $row=DB::selectOne('CALL spsd_boleta_files_lock(?,?)',[$company,$operation]);abort_if(!$row,404);
   $payload=json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);$files=$payload['_archivos']??[];
   if(isset($files['xml'],$files['pdf'])) {
    foreach(['xml','pdf'] as $format)$this->verified($files[$format]);
    return;
   }
   $boleta=Boleta::with(['company','branch','client'])->findOrFail($row->id);
   // Relaciones temporales: no cambia las fichas de cliente, emisor o sucursal.
   $boleta->setRelation('client',new Client($payload['client']));
   foreach(['company'=>'_emisor','branch'=>'_sucursal'] as $relation=>$key) {
    if(isset($payload[$key])) {
     $model=clone $boleta->$relation;
     foreach($payload[$key] as $field=>$value)$model->setAttribute($field,$value);
     $boleta->setRelation($relation,$model);
    }
   }
   $number=$boleta->numero_completo;
   abort_unless(preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/D',$number),409);
   $base='spsd/boletas/'.$company.'/'.$operation.'/'.$number;
   $xml=$this->original($base.'.xml')??$this->original($boleta->xml_path)??$this->documents->generateBoletaXml($boleta);
   $digest=$this->validateXml($xml,$number);
   $boleta->codigo_hash=$digest;
   $pdf=$this->original($base.'.pdf')??$this->original($boleta->pdf_path)??$this->pdf->generateBoletaPdf($boleta,'80mm');
   abort_unless(str_starts_with($pdf,'%PDF-'),503,'El documento recibido no es PDF.');
   foreach(['xml'=>$xml,'pdf'=>$pdf] as $format=>$bytes) {
    $path=$base.'.'.$format;$disk=Storage::disk('local');
    if($disk->exists($path)) {
     // Un archivo huérfano de la misma operación se conserva después de verificarlo.
     $bytes=$disk->get($path);
     if($format==='xml')$digest=$this->validateXml($bytes,$number);
     else abort_unless(str_starts_with($bytes,'%PDF-'),503,'La copia PDF requiere revisión.');
    } else abort_unless($disk->put($path,$bytes),503,'No se pudo guardar la copia privada.');
    $files[$format]=['ruta'=>$path,'sha256'=>hash('sha256',$bytes),'bytes'=>strlen($bytes)];
   }
   DB::statement('CALL spsd_boleta_files_record(?,?,?,?)',[$company,$operation,json_encode($files,JSON_THROW_ON_ERROR),$digest]);
  },3);
 }
 public function download(int $company,string $operation,string $type,int $id,string $format) {
  abort_unless(in_array($type,['boleta','resumen'],true)&&in_array($format,['pdf','xml','cdr'],true),404);
  abort_if($type==='resumen'&&$format==='pdf',404);
  $row=collect(DB::select('CALL spsd_document_files(?,?)',[$company,$operation]))->first(fn($r)=>$r->tipo===$type&&(int)$r->id===$id);
  abort_unless($row,404);
  if($type==='boleta' && $format==='cdr') {
   $bytes=$this->original($row->cdr_path);abort_unless($bytes!==null,404);
  } elseif($type==='boleta') {
   $this->ensure($company,$operation);
   $source=DB::selectOne('CALL spsd_boleta_find(?,?)',[$company,$operation]);
   $payload=json_decode($source->payload,true,512,JSON_THROW_ON_ERROR);
   $bytes=$this->verified($payload['_archivos'][$format]);
  } else {
   $path=$format==='xml'?$row->xml_path:$row->cdr_path;$bytes=$this->original($path);abort_unless($bytes!==null,404);
  }
  $name=$row->numero.($format==='cdr'?'-CDR.zip':'.'.$format);
  return response($bytes)->header('Content-Type',$format==='pdf'?'application/pdf':($format==='xml'?'application/xml':'application/zip'))
   ->header('Content-Disposition','attachment; filename="'.$name.'"')->header('Cache-Control','no-store');
 }
 /** Las rutas anteriores se conservan; las nuevas usan el disco privado local. */
 public static function disk(?string $path): string {return str_starts_with($path??'','spsd/')?'local':'public';}
 public static function exists(?string $path): bool {return !empty($path)&&Storage::disk(self::disk($path))->exists($path);}
 private function original(?string $path): ?string {
  return self::exists($path)?Storage::disk(self::disk($path))->get($path):null;
 }
 private function verified(array $file): string {
  $bytes=$this->original($file['ruta']??null);
  abort_unless($bytes!==null && hash_equals($file['sha256'],hash('sha256',$bytes)) && strlen($bytes)===(int)$file['bytes'],503,'La copia privada requiere revisión de integridad.');
  return $bytes;
 }
 private function validateXml(string $xml,string $number): string {
  abort_if(stripos($xml,'<!DOCTYPE')!==false,503,'XML no permitido.');
  $dom=new \DOMDocument();$previous=libxml_use_internal_errors(true);
  try {$valid=$dom->loadXML($xml,LIBXML_NONET);}finally {libxml_clear_errors();libxml_use_internal_errors($previous);}
  abort_unless($valid && $dom->documentElement->localName==='Invoice',503,'XML de boleta no válido.');
  $xp=new \DOMXPath($dom);
  abort_unless($xp->evaluate('string(/*[local-name()="Invoice"]/*[local-name()="InvoiceTypeCode"])')==='03'
    && $xp->evaluate('string(/*[local-name()="Invoice"]/*[local-name()="ID"])')===$number,503,'El XML no corresponde a la boleta.');
  return $xp->evaluate('string(//*[local-name()="DigestValue"][1])');
 }
}
