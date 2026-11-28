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

test('crea boleta con DNI y envío una sola vez y rechaza contenido o UUID incompatible',function(){
 $first=$this->postJson($this->url,$this->data)->assertCreated()->assertJsonPath('tipo_documento','03')->assertJsonPath('total','130.00')->json();
 $this->postJson($this->url,$this->data)->assertOk()->assertJsonPath('documento_id',$first['documento_id']);
 $other=$this->data;$other['detalles'][0]['descripcion']='Arroz superior en bolsa de 5 kg';
 $this->postJson($this->url,$other)->assertStatus(409);
 $other=$this->data;$other['operacion_id']=(string)Str::uuid();$this->postJson($this->url,$other)->assertStatus(409);
 expect(Boleta::where('company_id',$this->company->id)->count())->toBe(1);
 expect(Invoice::where('company_id',$this->company->id)->count())->toBe(0);
});

test('valida DNI serie total y acceso de otro emisor sin crear documentos inválidos',function(){
 foreach(['dni','serie','total'] as $case){
  $data=$this->data;
  if($case==='dni')$data['client']['numero_documento']='123';
  if($case==='serie')$data['serie']='B999';
  if($case==='total')$data['total_esperado']='131.00';
  $this->postJson($this->url,$data)->assertStatus(422);
 }
 expect(Boleta::where('company_id',$this->company->id)->count())->toBe(0);
 $this->postJson($this->url,$this->data)->assertCreated();
 $company=clone $this->company;$company=$company->replicate();$company->ruc='20'.str_pad((string)random_int(1,999999999),9,'0',STR_PAD_LEFT);$company->save();
 $user=User::factory()->create(['company_id'=>$company->id,'active'=>true]);
 Illuminate\Support\Facades\Auth::forgetGuards();
 $this->withHeaders(['Authorization'=>'Bearer '.$user->createToken('spsd',['spsd:facturar'])->plainTextToken]);
 $this->getJson($this->url.'/'.$this->data['operacion_id'])->assertNotFound();
 $this->postJson($this->url,$this->data)->assertForbidden();
});

test('un UUID no cambia entre factura y boleta en ninguna dirección',function(){
 $invoice=$this->data;$invoice['tipo_documento']='01';$invoice['serie']='F001';
 $invoice['client']=['tipo_documento'=>'6','numero_documento'=>'20123456786','razon_social'=>'Distribuciones Altocampo SAC'];
 $this->postJson($this->url,$this->data)->assertCreated();
 $this->postJson($this->url,$invoice)->assertStatus(409);
 $invoice['operacion_id']=(string)Str::uuid();$invoice['pedido_ref']=(string)Str::uuid();
 $this->postJson($this->url,$invoice)->assertCreated();
 $boleta=$this->data;$boleta['operacion_id']=$invoice['operacion_id'];$boleta['pedido_ref']=(string)Str::uuid();
 $this->postJson($this->url,$boleta)->assertStatus(409);
});

test('ticket pendiente no es aceptación ni rechazo y la consulta confirma sin otro envío',function(){
 $this->postJson($this->url,$this->data)->assertCreated();$uri=$this->url.'/'.$this->data['operacion_id'];
 $this->gateway->shouldReceive('enviar')->once()->andReturn(['success'=>true,'ticket'=>'2478135600123','xml'=>'<SummaryDocuments/>']);
 $this->gateway->shouldReceive('consultar')->once()->andReturn(['success'=>false,'error'=>['code'=>'98']]);
 $this->postJson($uri.'/enviar',['total'=>'130.00'])->assertOk()->assertJsonPath('estado_remoto','PROCESANDO')->assertJsonPath('resumen.estado','ENVIADO');
 $this->postJson($uri.'/enviar',['total'=>'130.00'])->assertOk()->assertJsonPath('estado_remoto','PROCESANDO');
 $cdr=new class {public function getCode(){return '0';}};
 $this->gateway->shouldReceive('consultar')->once()->andReturn(['success'=>true,'cdr_response'=>$cdr,'cdr_zip'=>'PK-cdr-local-simulado']);
 $this->getJson($uri)->assertOk()->assertJsonPath('estado_remoto','ACEPTADO')->assertJsonPath('resumen.alcance_cdr','RESUMEN');
 $this->postJson($uri.'/enviar',['total'=>'130.00'])->assertOk()->assertJsonPath('estado_remoto','ACEPTADO');
 expect(DB::table('spsd_boleta_summaries')->where('company_id',$this->company->id)->count())->toBe(1);
});

test('un envío incierto sin ticket queda protegido contra repetición',function(){
 $this->postJson($this->url,$this->data)->assertCreated();$uri=$this->url.'/'.$this->data['operacion_id'];
 $this->gateway->shouldReceive('enviar')->once()->andThrow(new RuntimeException('Tiempo de conexión excedido'));
 $this->postJson($uri.'/enviar',['total'=>'130.00'])->assertOk()->assertJsonPath('resumen.estado','INCIERTO');
 $this->postJson($uri.'/enviar',['total'=>'130.00'])->assertOk()->assertJsonPath('resumen.estado','INCIERTO');
 expect(Boleta::where('company_id',$this->company->id)->count())->toBe(1);
});

test('CDR con código no cero conserva rechazo fiscal y no vuelve a enviar',function(){
 $this->postJson($this->url,$this->data)->assertCreated();$uri=$this->url.'/'.$this->data['operacion_id'];
 $this->gateway->shouldReceive('enviar')->once()->andReturn(['success'=>true,'ticket'=>'2478135600456','xml'=>'<SummaryDocuments/>']);
 $cdr=new class {public function getCode(){return '2000';}};
 $this->gateway->shouldReceive('consultar')->once()->andReturn(['success'=>true,'cdr_response'=>$cdr,'cdr_zip'=>'PK-cdr-rechazado-simulado']);
 $this->postJson($uri.'/enviar',['total'=>'130.00'])->assertOk();
 $this->getJson($uri)->assertOk()->assertJsonPath('estado_remoto','RECHAZADO');
 $this->getJson($uri)->assertOk()->assertJsonPath('estado_remoto','RECHAZADO');
});

test('dos procesos concurrentes crean el mismo número y una sola boleta',function(){
 $code='require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); $data=json_decode(base64_decode(getenv("BOLETA_PAYLOAD")),true); $r=app(App\\Services\\SpsdBoletaService::class)->store(Illuminate\\Http\\Request::create("/","POST",$data),(int)$data["company_id"]); echo $r->getStatusCode();';
 $env=['BOLETA_PAYLOAD'=>base64_encode(json_encode($this->data))];
 $a=new Symfony\Component\Process\Process([PHP_BINARY,'-r',$code],base_path(),$env);
 $b=new Symfony\Component\Process\Process([PHP_BINARY,'-r',$code],base_path(),$env);
 $a->start();$b->start();$a->wait();$b->wait();
 expect($a->getExitCode())->toBe(0);expect($b->getExitCode())->toBe(0);
 $codes=[$a->getOutput(),$b->getOutput()];sort($codes);expect($codes)->toBe(['200','201']);
 expect(Boleta::where('company_id',$this->company->id)->count())->toBe(1);
});


test('el XML del resumen conserva la tasa real de la boleta en su línea',function(){
 $detail=(new Greenter\Model\Summary\SummaryDetail)->setTipoDoc('03')->setSerieNro('B001-000001')->setEstado('1')
  ->setClienteTipo('1')->setClienteNro('78423516')->setTotal(130)->setMtoOperGravadas(110.17)->setMtoIGV(19.83);
 $summary=(new Greenter\Model\Summary\Summary)->setFecGeneracion(new DateTime)->setFecResumen(new DateTime)->setCorrelativo('1')
  ->setCompany((new Greenter\Model\Company\Company)->setRuc('20000000001')->setRazonSocial('Abastecimientos Monteazul SAC'))
  ->setDetails([$detail]);
 $boleta=new Boleta(['detalles'=>$this->data['detalles']]);
 (new SpsdBoletaGateway)->incluirTasa($summary,$boleta);
 $xml=(new Greenter\Xml\Builder\SummaryBuilder)->build($summary);
 $dom=new DOMDocument;expect($dom->loadXML($xml))->toBeTrue();$xp=new DOMXPath($dom);
 expect($xp->evaluate('string(//*[local-name()="SummaryDocumentsLine"]//*[local-name()="TaxCategory"]/*[local-name()="Percent"])'))->toBe('18.00');
 $mixed=$this->data;$mixed['detalles'][0]['porcentaje_igv']=10;
 $this->postJson($this->url,$mixed)->assertStatus(422);
});


test('la serie de una empresa conserva correlativo entre sucursales',function(){
 $first=$this->postJson($this->url,$this->data)->assertCreated()->json('numero');
 $branch=Branch::create(['company_id'=>$this->company->id,'codigo'=>'0001','nombre'=>'Sucursal Santa Anita',
  'direccion'=>'Calle Los Laureles 186','ubigeo'=>'150101','distrito'=>'Lima','provincia'=>'Lima','departamento'=>'Lima','series_boleta'=>['B001']]);
 $second=$this->data;$second['operacion_id']=(string)Str::uuid();$second['pedido_ref']=(string)Str::uuid();$second['branch_id']=$branch->id;
 $number=$this->postJson($this->url,$second)->assertCreated()->json('numero');
 expect((int)explode('-',$number)[1])->toBe((int)explode('-',$first)[1]+1);
});
