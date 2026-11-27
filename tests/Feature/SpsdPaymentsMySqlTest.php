<?php

use App\Models\{Company,Branch,User,Invoice,CreditNote};
use App\Services\{DocumentService,FileService,PdfService};
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('SPSD_MYSQL_TEST') !== '1') $this->markTestSkipped('Requiere MySQL descartable de integracion.');
    $database=config('database.connections.mysql.database');
    if (config('database.default')!=='mysql' || !preg_match('/^spsd_verificacion_it_[a-zA-Z0-9_]+$/',$database))
        throw new RuntimeException('La suite solo admite una base descartable.');
    Storage::fake('public');
    $this->company=Company::create([
        'ruc'=>'20'.str_pad((string)random_int(1,999999999),9,'0',STR_PAD_LEFT),'razon_social'=>'EMISOR IT',
        'direccion'=>'Direccion de prueba','ubigeo'=>'150101','distrito'=>'Lima','provincia'=>'Lima','departamento'=>'Lima',
        'usuario_sol'=>'MODDATOS','clave_sol'=>'credencial-ficticia-solo-test',
        'endpoint_beta'=>'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService',
        'endpoint_produccion'=>'https://e-factura.sunat.gob.pe/ol-ti-itcpfegem/billService','modo_produccion'=>false,
    ]);
    $this->branch=Branch::create(['company_id'=>$this->company->id,'codigo'=>'0000','nombre'=>'Sucursal IT',
        'direccion'=>'Direccion de prueba','ubigeo'=>'150101','distrito'=>'Lima','provincia'=>'Lima','departamento'=>'Lima',
        'series_factura'=>['F001'],'series_nota_credito'=>['F001']]);
    $this->user=User::factory()->create(['company_id'=>$this->company->id,'active'=>true]);
    $token=$this->user->createToken('integracion-test',['spsd:facturar','spsd:corregir'])->plainTextToken;
    $this->withHeaders(['Authorization'=>'Bearer '.$token,'Accept'=>'application/json']);
    $this->order=(string)Str::uuid();
    $this->payload=function(string $amount,string $payment) {
        return ['operacion_id'=>(string)Str::uuid(),'company_id'=>$this->company->id,'branch_id'=>$this->branch->id,
            'serie'=>'F001','fecha_emision'=>now('America/Lima')->toDateString(),'moneda'=>'PEN','forma_pago_tipo'=>'Contado',
            'pedido_ref'=>$this->order,'finalidad'=>'PAGO','cobro_ref'=>$this->order.':'.$payment,
            'client'=>['tipo_documento'=>'6','numero_documento'=>'20123456786','razon_social'=>'RECEPTOR IT'],
            'detalles'=>[['codigo'=>'PROD-IT','descripcion'=>'Pago anticipado por productos del pedido IT','unidad'=>'NIU',
                'cantidad'=>1,'precio_con_igv'=>$amount,'mto_valor_unitario'=>bcdiv($amount,'1.18',10),'porcentaje_igv'=>18,'tip_afe_igv'=>'10']]];
    };
});

test('dos cobros del pedido generan dos facturas sin cierre ni anticipos aplicados',function () {
    $a=($this->payload)('50.00','1');$b=($this->payload)('50.00','2');
    $first=$this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertCreated()->json();
    $second=$this->postJson('/api/v1/integraciones/spsd/documentos',$b)->assertCreated()->json();
    expect($first['documento_id'])->not->toBe($second['documento_id']);
    expect($first['total'])->toBe('50.00');expect($second['total'])->toBe('50.00');
    $this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertOk();
    expect(Invoice::where('company_id',$this->company->id)->count())->toBe(2);
    expect(Invoice::where('company_id',$this->company->id)->sum('mto_anticipos'))->toEqual(0);
});

test('otro UUID no puede emitir de nuevo el mismo cobro',function () {
    $a=($this->payload)('50.00','1');
    $this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertCreated();
    $a['operacion_id']=(string)Str::uuid();
    $this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertStatus(409);
    expect(Invoice::where('company_id',$this->company->id)->count())->toBe(1);
});

test('credito acepta varias cuotas cuyo total coincide y rechaza cuotas incompatibles',function () {
    $a=($this->payload)('100.00','1');$a['finalidad']='VENTA_FINAL';unset($a['cobro_ref']);$a['forma_pago_tipo']='Credito';
    $a['forma_pago_cuotas']=[['moneda'=>'PEN','monto'=>'40.00','fecha_pago'=>now()->addDays(20)->toDateString()],
        ['moneda'=>'PEN','monto'=>'60.00','fecha_pago'=>now()->addDays(30)->toDateString()]];
    $this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertCreated()->assertJsonPath('total','100.00');
    $a['operacion_id']=(string)Str::uuid();$a['pedido_ref']=(string)Str::uuid();$a['forma_pago_cuotas'][1]['monto']='50.00';
    $this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertStatus(422);
});

test('credito con adelanto conserva referencias y factura solamente el saldo restante',function () {
    $a=($this->payload)('30.00','1');
    $id=$this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertCreated()->json('documento_id');
    Invoice::findOrFail($id)->update(['estado_sunat'=>'ACEPTADO','cdr_path'=>'cdr-it.zip']);
    $b=($this->payload)('100.00','2');$b['finalidad']='VENTA_FINAL';unset($b['cobro_ref']);$b['forma_pago_tipo']='Credito';
    $b['anticipos_operaciones']=[$a['operacion_id']];
    $b['forma_pago_cuotas']=[['moneda'=>'PEN','monto'=>'70.00','fecha_pago'=>now()->addDays(30)->toDateString()]];
    $this->postJson('/api/v1/integraciones/spsd/documentos',$b)->assertCreated()->assertJsonPath('total','70.00');
});

test('devolucion y cancelacion sucesivas no acreditan dos veces los cobros',function () {
    $a=($this->payload)('50.00','1');$b=($this->payload)('50.00','2');
    foreach ([$a,$b] as $p) {
        $id=$this->postJson('/api/v1/integraciones/spsd/documentos',$p)->assertCreated()->json('documento_id');
        Invoice::findOrFail($id)->update(['estado_sunat'=>'ACEPTADO','cdr_path'=>'cdr-it.zip']);
    }
    // La red SUNAT se sustituye solo en esta prueba. Creacion, calculos, procedimientos y reservas son reales.
    $service=Mockery::mock(DocumentService::class,[app(FileService::class),app(PdfService::class)])->makePartial();
    $service->shouldReceive('sendToSunat')->andReturnUsing(function($note,$type) {
        $note->estado_sunat='ACEPTADO';$note->cdr_path='cdr-test.zip';$note->save();return ['success'=>true];
    });
    $this->app->instance(DocumentService::class,$service);
    $url='/api/v1/integraciones/spsd/documentos/'.$a['operacion_id'].'/correccion-pedido';
    $partial=['correccion_ref'=>(string)Str::uuid(),'modo'=>'PARCIAL','motivo'=>'Devolucion inspeccionada del pedido IT',
        'importe_objetivo'=>'25.00','linea'=>1,'cantidad'=>1];
    $this->postJson($url,$partial)->assertOk()->assertJsonPath('estado','ACEPTADO');
    $this->postJson($url,$partial)->assertOk();
    expect((string)CreditNote::where('company_id',$this->company->id)->sum('mto_imp_venta'))->toBe('25.00');
    $total=['correccion_ref'=>(string)Str::uuid(),'modo'=>'TOTAL','motivo'=>'Cancelacion del resto del pedido IT','importe_objetivo'=>'100.00'];
    $this->postJson($url,$total)->assertOk()->assertJsonPath('estado','ACEPTADO');
    $this->postJson($url,$total)->assertOk();
    expect((string)CreditNote::where('company_id',$this->company->id)->sum('mto_imp_venta'))->toBe('100.00');
    $total['correccion_ref']=(string)Str::uuid();$total['importe_objetivo']='101.00';
    $this->postJson($url,$total)->assertStatus(409);
});

test('el PDF se guarda y la consulta de otro emisor se deniega',function () {
    $a=($this->payload)('100.00','1');
    $id=$this->postJson('/api/v1/integraciones/spsd/documentos',$a)->assertCreated()->json('documento_id');
    $url='/api/v1/integraciones/spsd/documentos/'.$a['operacion_id'].'/archivos/factura/'.$id.'/pdf';
    $this->get($url)->assertOk()->assertHeader('Content-Type','application/pdf');
    expect(Invoice::findOrFail($id)->pdf_path)->not->toBeNull();
    Storage::disk('public')->assertExists(Invoice::findOrFail($id)->pdf_path);
    $this->user->company_id=null;$this->user->save();
    $this->app['auth']->forgetGuards();
    $this->getJson($url)->assertForbidden();
});
