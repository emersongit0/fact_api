<?php
use App\Models\{Company,Branch,User,Boleta,Invoice};
use App\Services\SpsdBoletaGateway;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;

beforeEach(function(){
 if(getenv('SPSD_MYSQL_TEST')!=='1') $this->markTestSkipped('Requiere MySQL descartable.');
 if(config('database.default')!=='mysql' || !preg_match('/^spsd_verificacion_it_/D',config('database.connections.mysql.database')))
  throw new RuntimeException('Base de pruebas inválida.');
 Storage::fake('public');Storage::fake('local');
 $this->company=Company::create(['ruc'=>'20'.str_pad((string)random_int(1,999999999),9,'0',STR_PAD_LEFT),
  'razon_social'=>'Abastecimientos Monteazul SAC','direccion'=>'Avenida Las Acacias 482','ubigeo'=>'150101',
  'distrito'=>'Lima','provincia'=>'Lima','departamento'=>'Lima','usuario_sol'=>'MODDATOS','clave_sol'=>'clave-ficticia',
  'endpoint_beta'=>'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService',
  'endpoint_produccion'=>'https://e-factura.sunat.gob.pe/ol-ti-itcpfegem/billService','modo_produccion'=>false]);
 $this->branch=Branch::create(['company_id'=>$this->company->id,'codigo'=>'0000','nombre'=>'Sucursal Los Olivos',
  'direccion'=>'Jirón Los Nogales 284','ubigeo'=>'150101','distrito'=>'Lima','provincia'=>'Lima','departamento'=>'Lima',
  'series_factura'=>['F001'],'series_boleta'=>['B001']]);
 $this->user=User::factory()->create(['company_id'=>$this->company->id,'active'=>true]);
 $this->withHeaders(['Authorization'=>'Bearer '.$this->user->createToken('spsd',['spsd:facturar'])->plainTextToken,'Accept'=>'application/json']);
 $this->data=['operacion_id'=>(string)Str::uuid(),'tipo_documento'=>'03','company_id'=>$this->company->id,
  'branch_id'=>$this->branch->id,'pedido_ref'=>(string)Str::uuid(),'finalidad'=>'VENTA_FINAL','serie'=>'B001',
  'fecha_emision'=>now('America/Lima')->toDateString(),'moneda'=>'PEN','forma_pago_tipo'=>'Contado',
  'metodo_envio'=>'resumen_diario','total_esperado'=>'130.00',
  'client'=>['tipo_documento'=>'1','numero_documento'=>(string)random_int(70000000,89999999),
   'razon_social'=>'Mariela Quispe Rojas','email'=>'mariela.quispe@example.test'],
  'detalles'=>[
   ['codigo'=>'ARR-005','descripcion'=>'Arroz extra en bolsa de 5 kg','unidad'=>'NIU','cantidad'=>1,
    'mto_valor_unitario'=>'100.00','precio_con_igv'=>'118.00','porcentaje_igv'=>18,'tip_afe_igv'=>'10'],
   ['codigo'=>'ENVIO','descripcion'=>'Servicio de envío','unidad'=>'NIU','cantidad'=>1,
    'mto_valor_unitario'=>'10.1694915254','precio_con_igv'=>'12.00','porcentaje_igv'=>18,'tip_afe_igv'=>'10']]];
 $this->url='/api/v1/integraciones/spsd/documentos';
 $gateway=Mockery::mock(SpsdBoletaGateway::class);$this->app->instance(SpsdBoletaGateway::class,$gateway);$this->gateway=$gateway;
});


beforeEach(function(){
 $case=$this;
 $documents=Mockery::mock(App\Services\DocumentService::class,[app(App\Services\FileService::class),app(App\Services\PdfService::class)])->makePartial();
 $documents->shouldReceive('generateBoletaXml')->once()->andReturnUsing(function($boleta) use($case){
  $case->receptorGenerado=$boleta->client->razon_social;$case->direccionGenerada=$boleta->company->direccion;
  return '<?xml version="1.0" encoding="UTF-8"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">'
   .'<cbc:ID>'.$boleta->numero_completo.'</cbc:ID><cbc:InvoiceTypeCode>03</cbc:InvoiceTypeCode><cbc:Note>'.htmlspecialchars($boleta->client->razon_social,ENT_XML1).'</cbc:Note></Invoice>';
 });
 $this->app->instance(App\Services\DocumentService::class,$documents);
});

test('PDF y XML privados se conservan al repetir consulta y creación',function(){
 $created=$this->postJson($this->url,$this->data)->assertCreated()->json();$op=$this->data['operacion_id'];
 $route=$this->url.'/'.$op;
 $this->getJson($route.'/archivos')->assertOk()->assertJsonCount(1)->assertJsonPath('0.tipo','boleta')->assertJsonPath('0.pdf',true)->assertJsonPath('0.xml',true)->assertJsonPath('0.cdr',false);
 $boleta=Boleta::findOrFail($created['documento_id']);expect(str_starts_with($boleta->xml_path,'spsd/'))->toBeTrue();
 $pdf=$this->get($route.'/archivos/boleta/'.$boleta->id.'/pdf')->assertOk()->assertHeader('Content-Type','application/pdf')->getContent();
 expect(str_starts_with($pdf,'%PDF-'))->toBeTrue();
 $xml=$this->get($route.'/archivos/boleta/'.$boleta->id.'/xml')->assertOk()->getContent();expect($xml)->toContain('Mariela Quispe Rojas');
 $this->getJson($route.'/archivos')->assertOk();$this->postJson($this->url,$this->data)->assertOk();
 expect(hash('sha256',$this->get($route.'/archivos/boleta/'.$boleta->id.'/pdf')->assertOk()->getContent()))->toBe(hash('sha256',$pdf));
 expect(Boleta::where('company_id',$this->company->id)->count())->toBe(1);
 expect(Storage::disk('public')->exists($boleta->pdf_path))->toBeFalse();
});

test('el documento conserva los datos solicitados sin modificar las fichas maestras',function(){
 $id=$this->postJson($this->url,$this->data)->assertCreated()->json('documento_id');$b=Boleta::findOrFail($id);
 $b->client->update(['razon_social'=>'Elena Vargas Salazar']);$this->company->update(['direccion'=>'Calle Los Fresnos 395']);
 $this->getJson($this->url.'/'.$this->data['operacion_id'].'/archivos')->assertOk();
 expect($this->receptorGenerado)->toBe('Mariela Quispe Rojas');expect($this->direccionGenerada)->toBe('Avenida Las Acacias 482');
 expect($b->client->fresh()->razon_social)->toBe('Elena Vargas Salazar');
});

test('una copia alterada se bloquea sin sobrescribirla ni volver a emitir',function(){
 $id=$this->postJson($this->url,$this->data)->assertCreated()->json('documento_id');$route=$this->url.'/'.$this->data['operacion_id'];
 $this->getJson($route.'/archivos')->assertOk();$b=Boleta::findOrFail($id);Storage::disk('local')->put($b->pdf_path,'<html>Archivo alterado</html>');
 $this->get($route.'/archivos/boleta/'.$id.'/pdf')->assertStatus(503);
 expect(Storage::disk('local')->get($b->pdf_path))->toBe('<html>Archivo alterado</html>');
 expect(Boleta::where('company_id',$this->company->id)->count())->toBe(1);
});

test('el resumen tiene archivos propios y ninguna CDR individual o PDF ficticio',function(){
 $id=$this->postJson($this->url,$this->data)->assertCreated()->json('documento_id');$route=$this->url.'/'.$this->data['operacion_id'];
 $this->gateway->shouldReceive('enviar')->once()->andReturn(['success'=>true,'ticket'=>'2478135600871','xml'=>'<SummaryDocuments xmlns="urn:sunat:names:specification:ubl:peru:schema:xsd:SummaryDocuments-1"/>']);
 $this->postJson($route.'/enviar',['total'=>'130.00'])->assertOk();
 $files=$this->getJson($route.'/archivos')->assertOk()->assertJsonCount(2)->json();$summary=collect($files)->firstWhere('tipo','resumen');
 expect($summary['pdf'])->toBeFalse();expect($summary['cdr'])->toBeFalse();expect($summary['referencia'])->toBe(Boleta::findOrFail($id)->numero_completo);
 $this->get($route.'/archivos/resumen/'.$summary['id'].'/pdf')->assertNotFound();$this->get($route.'/archivos/boleta/'.$id.'/cdr')->assertNotFound();
 $cdr=new class {public function getCode(){return '0';}};
 $this->gateway->shouldReceive('consultar')->once()->andReturn(['success'=>true,'cdr_response'=>$cdr,'cdr_zip'=>'PK-cdr-controlado']);
 $this->getJson($route)->assertOk()->assertJsonPath('estado_remoto','ACEPTADO');
 $this->getJson($route.'/archivos')->assertOk()->assertJsonPath('1.cdr',true);
 $this->get($route.'/archivos/resumen/'.$summary['id'].'/cdr')->assertOk()->assertHeader('Content-Type','application/zip');
});

test('no expone archivos a otro emisor ni permite regeneración por rutas alternativas',function(){
 $id=$this->postJson($this->url,$this->data)->assertCreated()->json('documento_id');$route=$this->url.'/'.$this->data['operacion_id'];
 $this->getJson($route.'/archivos')->assertOk();
 foreach(['/send-sunat','/generate-pdf'] as $suffix)$this->postJson('/api/v1/boletas/'.$id.$suffix,[])->assertStatus(409);
 $this->get('/api/v1/boletas/'.$id.'/download-pdf')->assertStatus(409);
 $other=$this->company->replicate();$other->ruc='20'.str_pad((string)random_int(1,999999999),9,'0',STR_PAD_LEFT);$other->save();
 $user=User::factory()->create(['company_id'=>$other->id,'active'=>true]);Illuminate\Support\Facades\Auth::forgetGuards();
 $this->withHeaders(['Authorization'=>'Bearer '.$user->createToken('spsd',['spsd:facturar'])->plainTextToken]);
 $this->get($route.'/archivos/boleta/'.$id.'/pdf')->assertNotFound();
 $this->getJson($route.'/archivos')->assertOk()->assertExactJson([]);
});
