<?php
namespace App\Services;
use App\Http\Requests\SpsdBoletaRequest;
use App\Models\{Boleta,Branch,Company};
use Illuminate\Http\{Request,JsonResponse};
use Illuminate\Support\Facades\{DB,Storage,Validator};

/** Orquesta reservas y resumen de una boleta, sin incluir documentos ajenos ni repetir un envío incierto. */
class SpsdBoletaService {
 public function __construct(private DocumentService $documents, private SpsdBoletaGateway $gateway) {}
 public function store(Request $request,int $company): JsonResponse {
  $data=Validator::make($request->all(),(new SpsdBoletaRequest)->rules())->validate();
  abort_unless((int)$data['company_id']===$company,403);
  $rates=array_unique(array_map(fn($d)=>number_format((float)$d['porcentaje_igv'],5,'.',''),$data['detalles']));
  abort_unless(count($rates)===1,422,'El alcance inicial de boleta requiere una tasa de IGV uniforme.');
  $emisor=Company::findOrFail($company);$this->beta($emisor);
  $branch=Branch::where('company_id',$company)->where('id',$data['branch_id'])->where('activo',true)->first();
  abort_unless($branch && in_array($data['serie'],$branch->series_boleta ?? [],true),422,'La serie de boleta no pertenece a la sucursal activa.');
  $operation=strtolower($data['operacion_id']);$data['operacion_id']=$operation;$data['pedido_ref']=strtolower($data['pedido_ref']);
  $fingerprint=hash('sha256',json_encode($this->ordenar($data),JSON_THROW_ON_ERROR));
  $payload=$data;
  $payload['_emisor']=$emisor->only(['ruc','razon_social','nombre_comercial','direccion','ubigeo','distrito','provincia','departamento','telefono','email','web','logo_path']);
  $payload['_sucursal']=$branch->only(['codigo','nombre','direccion','ubigeo','distrito','provincia','departamento']);
  try {
   $created=DB::transaction(function() use($data,$payload,$company,$operation,$fingerprint) {
    $identity=DB::selectOne('CALL spsd_document_identity(?,?,?)',[$company,$operation,'03']);
    abort_unless($identity->document_type==='03',409,'La operación ya corresponde a otro tipo de comprobante.');
    // También detecta facturas que un proceso antiguo pudo crear durante un despliegue gradual.
    abort_if(DB::selectOne('CALL spsd_invoice_find(?,?)',[$company,$operation])!==null,409);
    $row=DB::selectOne('CALL spsd_boleta_reserve(?,?,?,?,?)',[$company,$operation,$fingerprint,$data['pedido_ref'],json_encode($payload,JSON_THROW_ON_ERROR)]);
    abort_if($row===null,409,'El pedido ya pertenece a otra operación.');
    abort_unless(hash_equals($row->fingerprint,$fingerprint),409,'La operación ya tiene otros datos.');
    if ($row->boleta_id!==null) return false;
    DB::statement('CALL spsd_boleta_correlative(?,?,?)',[$company,$data['branch_id'],$data['serie']]);
    $boleta=$this->documents->createBoleta($data);
    abort_unless(bccomp((string)$boleta->mto_imp_venta,(string)$data['total_esperado'],2)===0,422,'El total calculado no coincide con el pedido.');
    DB::statement('CALL spsd_boleta_link(?,?,?)',[$company,$operation,$boleta->id]);
    return true;
   },3);
  } catch(\Illuminate\Database\QueryException $e) {
   if (($e->errorInfo[1]??null)===1062) abort(409,'El pedido ya tiene una boleta asociada.');
   throw $e;
  }
  return $this->response($company,$operation,$created?201:200);
 }
 public function exists(int $company,string $operation): bool {return $this->row($company,$operation)!==null;}
 public function show(int $company,string $operation): JsonResponse {
  $row=$this->row($company,$operation);abort_if($row===null,404);
  if (($row->metodo_envio ?? 'resumen_diario') === 'resumen_diario'
   && $row->ticket && !in_array($row->resumen_estado,['ACEPTADO','RECHAZADO'],true)) $this->consultar($company,$row);
  return $this->response($company,$operation);
 }
 public function send(Request $request,int $company,string $operation): JsonResponse {
  $monto=$request->validate(['total'=>'required|decimal:0,2|gt:0'])['total'];
  $row=$this->row($company,$operation);abort_if($row===null,404);
  $this->beta(Company::findOrFail($company));
  abort_unless(bccomp((string)$monto,(string)$row->mto_imp_venta,2)===0,409,'El total solicitado no coincide con la boleta.');
  if (($row->metodo_envio ?? 'resumen_diario') === 'individual') {
   return $this->sendDirect($company, $operation, $monto, $row);
  }
  // La reserva se confirma ANTES de HTTP. Una caída sin ticket queda incierta: no emite otro resumen.
  $claim=DB::transaction(fn()=>DB::selectOne('CALL spsd_boleta_summary_claim(?,?,?,?)',[$company,$operation,$monto,now('America/Lima')->toDateString()]),3);
  $row=$this->row($company,$operation);
  if ((int)$claim->reserved===1) {
   try {
    $result=$this->gateway->enviar(Boleta::with(['company','client'])->findOrFail($row->id),$row);
    if (!empty($result['success']) && !empty($result['ticket'])) {
     // Primero ticket durable; el fallo de un archivo no autoriza otro envío.
     $this->result($company,$row,'ENVIADO',(string)$result['ticket']);
     if (!empty($result['xml'])) {
      $path=$this->path($company,$row,'xml');
      if (!Storage::disk('local')->put($path,$result['xml'])) throw new \RuntimeException('No se pudo guardar XML de resumen.');
      $this->result($company,$row,'ENVIADO',(string)$result['ticket'],$path);
     }
    } else $this->result($company,$row,'INCIERTO',null,null,null,$this->errorCode($result['error']??null));
   } catch(\Throwable $e) {$this->result($company,$row,'INCIERTO',null,null,null,'ERROR_TRANSPORTE');}
  } elseif ($row->ticket && !in_array($row->resumen_estado,['ACEPTADO','RECHAZADO'],true)) $this->consultar($company,$row);
  return $this->response($company,$operation);
 }
 private function sendDirect(int $company, string $operation, string $monto, object $row): JsonResponse {
  $claim=DB::transaction(fn()=>DB::selectOne('CALL spsd_boleta_direct_claim(?,?,?)',[$company,$operation,$monto]),3);
  if ((int)($claim->reserved ?? 0) === 1) {
   $boleta=Boleta::with(['company','branch','client'])->findOrFail($row->id);
   $payload=json_decode((string)$row->payload,true,512,JSON_THROW_ON_ERROR);
   try {
    $result=$this->gateway->enviarDirecto($boleta,$payload);
    $disk=Storage::disk('local');
    $base='spsd/boletas/'.$company.'/'.$operation.'/'.$boleta->numero_completo;
    $xmlPath=null;$cdrPath=null;$digest=null;
    if (!empty($result['xml'])) {
     $xmlPath=$base.'.xml';
     $disk->put($xmlPath,$result['xml']);
     if (preg_match('/<[^:>]*:?DigestValue>([^<]+)</', (string)$result['xml'], $m)) $digest=$m[1];
    }
    if (!empty($result['success']) && !empty($result['cdr_response']) && !empty($result['cdr_zip'])) {
     $cdrPath=$base.'-CDR.zip';
     if (!$disk->put($cdrPath,$result['cdr_zip'])) throw new \RuntimeException('No se pudo guardar CDR de boleta.');
     $cdr=$result['cdr_response'];
     $code=(string)$cdr->getCode();
     $respJson=json_encode([
      'id'=>method_exists($cdr,'getId')?$cdr->getId():$boleta->numero_completo,
      'code'=>$code,
      'description'=>method_exists($cdr,'getDescription')?$cdr->getDescription():'',
      'notes'=>method_exists($cdr,'getNotes')?$cdr->getNotes():[],
     ],JSON_UNESCAPED_UNICODE);
     DB::statement('CALL spsd_boleta_direct_result(?,?,?,?,?,?,?)',[
      $company,$operation,$code==='0'?'ACEPTADO':'RECHAZADO',$xmlPath,$cdrPath,$respJson,$digest,
     ]);
    } else {
     $code=$this->errorCode($result['error']??null);
     $msg=is_object($result['error']??null)&&method_exists($result['error'],'getMessage')?(string)$result['error']->getMessage()
      :(is_array($result['error']??null)?(string)($result['error']['message']??''):'Error de comunicacion con SUNAT beta.');
     // Codigos 2000-3999 son rechazo fiscal; errores de red/timeout quedan PENDIENTE para reintentar sin duplicar.
     $isRejection=ctype_digit($code)&&((int)$code>=2000&&(int)$code<=3999);
     $respJson=json_encode(['code'=>$code,'message'=>$msg],JSON_UNESCAPED_UNICODE);
     DB::statement('CALL spsd_boleta_direct_result(?,?,?,?,?,?,?)',[
      $company,$operation,$isRejection?'RECHAZADO':'PENDIENTE',$xmlPath,null,$respJson,$digest,
     ]);
    }
   } catch(\Throwable $e) {
    $respJson=json_encode(['code'=>'ERROR_TRANSPORTE','message'=>'No se pudo completar el envio directo a SUNAT beta.'],JSON_UNESCAPED_UNICODE);
    DB::statement('CALL spsd_boleta_direct_result(?,?,?,?,?,?,?)',[$company,$operation,'PENDIENTE',null,null,$respJson,null]);
   }
  }
  return $this->response($company,$operation);
 }
 private function consultar(int $company,object $row): void {
  $boleta=Boleta::with(['company','client'])->findOrFail($row->id);$this->beta($boleta->company);
  try {
   $result=$this->gateway->consultar($boleta,$row->ticket);
   if (!empty($result['success']) && !empty($result['cdr_response']) && !empty($result['cdr_zip'])) {
    $code=(string)$result['cdr_response']->getCode();$path=$this->path($company,$row,'zip');
    if (!Storage::disk('local')->put($path,$result['cdr_zip'])) throw new \RuntimeException('No se pudo guardar CDR del resumen.');
    $this->result($company,$row,$code==='0'?'ACEPTADO':'RECHAZADO',$row->ticket,null,$path,$code);
   }
   else $this->result($company,$row,'PROCESANDO',$row->ticket,null,null,$this->errorCode($result['error']??null));
   // Una consulta en proceso o fallida no es un rechazo fiscal. Se conserva el ticket para reintentar.
  } catch(\Throwable $e) { /* Resultado pendiente, sin repetir el envío. */ }
 }
 private function beta(Company $company): void {
  abort_unless(!$company->modo_produccion && $company->getInvoiceEndpoint()==='https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService',409,'Este puente solo admite SUNAT beta.');
 }
 private function row(int $company,string $operation): ?object {return DB::selectOne('CALL spsd_boleta_find(?,?)',[$company,$operation]);}
 private function result(int $company,object $row,string $state,?string $ticket=null,?string $xml=null,?string $cdr=null,?string $code=null): void {
  DB::statement('CALL spsd_boleta_summary_result(?,?,?,?,?,?,?)',[$company,$row->resumen_id,$state,$ticket,$xml,$cdr,$code]);
 }
 private function path(int $company,object $row,string $ext): string {
  return 'spsd/resumenes/'.$company.'/'.str_replace('-','',$row->fecha_resumen).'/'.($ext==='zip'?'R-':'').'RC-'.str_replace('-','',$row->fecha_resumen).'-'.$row->correlativo.'.'.$ext;
 }
 private function response(int $company,string $operation,int $http=200): JsonResponse {
  $row=$this->row($company,$operation);abort_if($row===null,404);
  return response()->json(['operacion_id'=>$operation,'documento_id'=>$row->id,'tipo_documento'=>'03',
   'metodo_envio'=>$row->metodo_envio ?? 'resumen_diario',
   'numero'=>$row->numero_completo,'total'=>$row->mto_imp_venta,'moneda'=>$row->moneda,'estado_remoto'=>$row->estado_sunat,
   'cdr_disponible'=>!empty($row->boleta_cdr_path),'respuesta_sunat'=>$row->respuesta_sunat ?? null,
   'resumen'=>$row->resumen_id===null?null:['id'=>$row->resumen_id,'estado'=>$row->resumen_estado,'ticket'=>$row->ticket,
    'codigo'=>$row->codigo_respuesta,'cdr_disponible'=>!empty($row->cdr_path),'alcance_cdr'=>'RESUMEN']],$http);
 }
 private function errorCode(mixed $error): string {
  $code=is_object($error)&&method_exists($error,'getCode')?(string)$error->getCode():(is_array($error)?(string)($error['code']??''):'');
  return preg_match('/^[A-Za-z0-9_.-]{1,20}$/D',$code)?$code:'ERROR_TRANSPORTE';
 }
 private function ordenar(array $data): array {
  if (!array_is_list($data)) ksort($data);
  foreach($data as &$value) if (is_array($value)) $value=$this->ordenar($value);
  return $data;
 }
}
