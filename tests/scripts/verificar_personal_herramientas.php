<?php
declare(strict_types=1);

use App\Models\User;
use App\Modules\Inventory\UI\Http\Controllers\InventoryToolController;
use Database\Seeders\InventoryToolPermissionsSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

chdir(__DIR__.'/../..');
foreach (['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','DB_URL'=>'','CACHE_STORE'=>'array','SESSION_DRIVER'=>'array'] as $key=>$value) {
    putenv($key.'='.$value);
    $_ENV[$key]=$value;
    $_SERVER[$key]=$value;
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:' || ini_get('zend.assertions') !== '1') {
    throw new RuntimeException('Ejecutar solo con SQLite en memoria y -d zend.assertions=1.');
}
foreach (['*create_users_table.php', '*create_inventory_warehouses_table.php', '*create_inventory_locations_table.php', '*create_permission_tables.php', '*extend_users_and_create_employees.php'] as $pattern) {
    (require glob('database/migrations/'.$pattern)[0])->up();
}
$migration = require glob('database/migrations/*ensure_inventory_tool_tables.php')[0];
$migration->up();
$admin = Role::findOrCreate('Administrador', 'web');
$warehouse = Role::findOrCreate('Bodega', 'web');
$hr = Role::findOrCreate('Recursos Humanos', 'web');
$user = User::factory()->create();
$user->assignRole($warehouse);
auth()->setUser($user);
$seeder = new Database\Seeders\AccessRolesSeeder();
$seeder->run();
$seeder->run();
assert($admin->hasPermissionTo('inventory.tools.manage'));
assert($hr->hasPermissionTo('inventory.tools.assign'));
assert(! $hr->hasPermissionTo('inventory.tools.manage'));
assert($user->can('inventory.tools.view'));

foreach ([1, 2] as $number) {
    DB::table('employees')->insert(['id' => $number, 'employee_code' => "T-$number", 'first_name' => 'Empleado', 'last_name' => "$number", 'active' => true]);
}
$tools = new InventoryToolController();
// Simula datos ya desplegados antes de aplicar la nueva migración.
DB::table('inventory_tools')->insert(['code' => 'LEGACY', 'name' => 'Herramienta anterior']);
$legacyId = DB::table('inventory_tools')->where('code', 'LEGACY')->value('id');
DB::table('inventory_tool_assignments')->insert(['tool_id' => $legacyId, 'employee_id' => 1, 'assigned_at' => now()->toDateString(), 'returned_at' => now()->toDateString(), 'assigned_by' => $user->id]);
(require glob('database/migrations/*add_tool_distribution_and_borrowers.php')[0])->up();
(require glob('database/migrations/*extend_tool_inventory_and_personnel.php')[0])->up();
assert(DB::table('inventory_tools')->where('id', $legacyId)->value('distribution_type') === 'personal');
assert(DB::table('inventory_tool_assignments')->where('tool_id', $legacyId)->value('employee_id') == 1);
$request = static function (array $data) use ($user): Request {
    $request = Request::create('/inventory/tools', 'POST', $data);
    $request->setUserResolver(fn () => $user);
    return $request;
};
$expectRejected = static function (Closure $operation): void {
    try {
        $operation();
    } catch (ValidationException $exception) {
        return;
    }
    throw new RuntimeException('Se permitió una operación que debía rechazarse.');
};
$state = fn () => DB::table('inventory_tools')->where('code', 'H-1')->value('status');
$open = fn () => DB::table('inventory_tool_assignments')->whereNull('returned_at')->whereNull('closed_at')->first();
$today = now()->toDateString();

$tools->store($request(['code' => 'H-1', 'name' => 'Taladro', 'condition' => 'good']));
$id = (int) DB::table('inventory_tools')->where('code', 'H-1')->value('id');
assert($state() === 'available');

$assign = ['employee_id' => 1, 'assigned_at' => $today, 'condition_out' => 'good'];
$another = ['employee_id' => 2, ...array_diff_key($assign, ['employee_id' => null])];
$tools->assign($request($assign), $id);
assert($state() === 'assigned');
assert((int) $open()->employee_id === 1);
$expectRejected(fn () => $tools->assign($request($another), $id));
$expectRejected(fn () => $tools->updateStatus($request(['condition' => 'good']), $id));

$return = ['assignment_id' => $open()->id, 'returned_at' => $today, 'condition_return' => 'good'];
$tools->returnTool($request($return), $id);
assert($state() === 'available');
$tools->assign($request($another), $id);
assert((int) $open()->employee_id === 2);
$expectRejected(fn () => $tools->returnTool($request($return), $id));
assert((int) $open()->employee_id === 2);
$damaged = ['assignment_id' => $open()->id, 'returned_at' => $today, 'condition_return' => 'damaged'];
$expectRejected(fn () => $tools->returnTool($request($damaged), $id));
$tools->returnTool($request([...$damaged, 'notes' => 'Se dañó la broca']), $id);
assert($state() === 'damaged' && $open() === null);
$expectRejected(fn () => $tools->assign($request($assign), $id));
$tools->updateStatus($request(['condition' => 'good', 'notes' => 'Se reemplazó la broca']), $id);
assert($state() === 'available');
$viewRequest = Request::create('/inventory/tools');
$viewRequest->headers->set('X-Inertia', 'true');
$view = json_decode((string) $tools->index()->toResponse($viewRequest)->getContent(), true, flags: JSON_THROW_ON_ERROR);
assert($view['component'] === 'Inventory/Tools/Index' && count($view['props']['history']) === 3);
$migration->up();
assert(DB::table('inventory_tool_assignments')->count() === 3);
$tools->store($request(['code' => 'FIX-1', 'name' => 'Sierra fija', 'condition' => 'good', 'distribution_type' => 'workshop']));
$tools->store($request(['code' => 'RES-1', 'name' => 'Taladro reserva', 'condition' => 'good', 'distribution_type' => 'reserve']));
$fixed = (int) DB::table('inventory_tools')->where('code', 'FIX-1')->value('id');
$reserve = (int) DB::table('inventory_tools')->where('code', 'RES-1')->value('id');
$external = ['external_borrower' => 'Juan contratista', 'assigned_at' => $today, 'condition_out' => 'good'];
$expectRejected(fn () => $tools->assign($request($assign), $fixed));
$expectRejected(fn () => $tools->assign($request($external), $fixed));
$expectRejected(fn () => $tools->assign($request($external), $id));
$expectRejected(fn () => $tools->assign($request([...$external, 'employee_id' => 1]), $reserve));
$tools->assign($request($external), $reserve);
assert($open()->employee_id === null && $open()->external_borrower === 'Juan contratista');
assert($open()->distribution_type === 'reserve');
$expectRejected(fn () => $tools->assign($request($assign), $reserve));
$expectRejected(fn () => $tools->updateStatus($request(['distribution_type' => 'personal', 'condition' => 'good']), $reserve));
$view = json_decode((string) $tools->index()->toResponse($viewRequest)->getContent(), true, flags: JSON_THROW_ON_ERROR);
$byCode = array_column($view['props']['tools'], null, 'code');
assert(!$byCode['FIX-1']['assignable'] && !$byCode['RES-1']['assignable']);
assert($byCode['RES-1']['assignment']['external'] && $byCode['RES-1']['assignment']['employee'] === 'Juan contratista');
assert($view['props']['history'][0]['external'] && $view['props']['history'][0]['distribution_type'] === 'reserve');
$tools->returnTool($request(['assignment_id' => $open()->id, 'returned_at' => $today, 'condition_return' => 'good']), $reserve);
$view = json_decode((string) $tools->index()->toResponse($viewRequest)->getContent(), true, flags: JSON_THROW_ON_ERROR);
$byCode = array_column($view['props']['tools'], null, 'code');
assert($byCode['RES-1']['assignable']);
$tools->assign($request($assign), $reserve);
$tools->returnTool($request(['assignment_id' => $open()->id, 'returned_at' => $today, 'condition_return' => 'good']), $reserve);
$tools->updateStatus($request(['condition' => 'good', 'distribution_type' => 'workshop']), $reserve);
$expectRejected(fn () => $tools->assign($request($assign), $reserve));
assert(DB::table('inventory_tool_assignments')->where('tool_id', $reserve)->where('distribution_type', 'reserve')->count() === 2);
echo "Clasificación de herramientas, préstamo externo, transición, migración e historial verificados.\n";
echo "Gestión, devoluciones, duplicados, historial y permisos verificados.\n";

$report = $tools->printInventory($request(['distribution'=>'workshop']))->getContent();
assert(str_contains($report,'FIX-1') && str_contains($report,'RES-1') && !str_contains($report,'H-1'));
$available = $tools->printInventory($request(['availability'=>'available']))->getContent();
assert(str_contains($available,'H-1') && !str_contains($available,'FIX-1'));
$assignmentId = (int) DB::table('inventory_tool_assignments')->where('tool_id',$reserve)->whereNotNull('external_borrower')->value('id');
$delivery = $tools->printReceipt($assignmentId,'delivery')->getContent();
assert(str_contains($delivery,'Juan contratista') && str_contains($delivery,'ENT-'.$assignmentId) && str_contains($delivery,'Firma del responsable'));
$return = $tools->printReceipt($assignmentId,'return')->getContent();
assert(str_contains($return,'DEV-'.$assignmentId) && str_contains($return,'Condición de devolución'));
assert(str_contains($tools->printHistory()->getContent(),'Juan contratista'));
echo "Reportes y comprobantes de herramientas verificados.\n";
$tools->assign($request($assign), $id);
try { $tools->printReceipt((int) $open()->id, 'return'); throw new RuntimeException('Se imprimió devolución pendiente'); } catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {}
auth()->setUser(App\Models\User::factory()->create());
try { $tools->printInventory($request([])); throw new RuntimeException('Reporte sin permiso'); } catch (Illuminate\Auth\Access\AuthorizationException $e) {}
echo "Protección de permisos y devolución pendiente verificadas.\n";
auth()->setUser($user);
$user->assignRole($admin);
$access=new App\Modules\Access\UI\Http\Controllers\AccessManagementController();
$toolCount=DB::table('inventory_tools')->count();
$tools->batchRegister($request([
    'distribution_type'=>'personal','group_name'=>'Cajon prueba','category'=>'Electricas','source_document'=>'Inventario de prueba','source_date'=>$today,
    'employee_id'=>1,'rows'=>[
        ['code'=>'B-1','name'=>'Taladro impacto','condition'=>'good'],
        ['code'=>'B-2','name'=>'Taladro mandril','condition'=>'damaged'],
        ['code'=>'B-3','name'=>'Taladro faltante','condition'=>'lost','replacement_required'=>true],
    ]
]));
assert(DB::table('inventory_tools')->count()===$toolCount+3);
$expectRejected(fn()=>$access->toggleEmployee($request(['active'=>false]),1));
$lost=(int)DB::table('inventory_tools')->where('code','B-3')->value('id');
$tools->reportLoss($request(['notes'=>'Autorizacion de cierre por extravio','close_custody'=>true]),$lost);
assert(DB::table('inventory_tool_assignments')->where('tool_id',$lost)->value('returned_at')===null);
assert(DB::table('inventory_tool_assignments')->where('tool_id',$lost)->value('closed_at')!==null);
assert(DB::table('inventory_tools')->where('id',$lost)->value('status')==='lost');
$tools->replacement($request(['required'=>false,'notes'=>'Solicitud revisada']),$lost);
assert((int)DB::table('inventory_tools')->where('id',$lost)->value('replacement_required')===0);
$tools->batchRegister($request(['distribution_type'=>'personal','group_name'=>'Cajon dos','source_document'=>'Prueba','rows'=>[['code'=>'B-4','name'=>'Martillo','condition'=>'good'],['code'=>'B-5','name'=>'Metro','condition'=>'good']]]));
$ids=DB::table('inventory_tools')->whereIn('code',['B-4','B-5'])->pluck('id')->map(fn($v)=>(int)$v)->all();
$tools->batchAssign($request(['tool_ids'=>$ids,'employee_id'=>2,'assigned_at'=>$today]));
$expectRejected(fn()=>$tools->batchAssign($request(['tool_ids'=>$ids,'employee_id'=>2,'assigned_at'=>$today])));
$expectRejected(fn()=>$access->archiveEmployee($request([]),2));
$employeeData=['employee_code'=>'T-2','first_name'=>'Empleado editado','last_name'=>'Dos','monthly_salary'=>0];
$access->updateEmployee($request($employeeData),2);
assert(DB::table('employees')->where('id',2)->value('first_name')==='Empleado editado');
$report=$tools->printInventory($request(['group_name'=>'Cajon prueba','employee_id'=>1]))->getContent();
assert(str_contains($report,'B-1') && str_contains($report,'B-2') && !str_contains($report,'B-3'));
$report=$tools->printInventory($request(['availability'=>'lost']))->getContent();
assert(str_contains($report,'B-3'));
$staff=User::factory()->create();
$access->archiveUser($request([]),(int)$staff->id);
assert(!$staff->fresh()->active && $staff->fresh()->archived_at!==null);
echo "Lotes, equipos distintos, custodia inicial, extravio, reemplazo, edicion y retiro protegido verificados.\n";
$tools->batchRegister($request(['distribution_type'=>'personal','group_name'=>'Revisar','source_document'=>'Prueba','rows'=>[['code'=>'DOC-1','name'=>'Taladro inicial','condition'=>'damaged','notes'=>'[REVISAR] Cantidad provisional']]]));
$docTool=(int)DB::table('inventory_tools')->where('code','DOC-1')->value('id');
$tools->batchAssign($request(['tool_ids'=>[$docTool],'employee_id'=>2,'assigned_at'=>$today,'initial_custody'=>true]));
assert(DB::table('inventory_tools')->where('id',$docTool)->value('status')==='damaged');
assert(DB::table('inventory_tool_assignments')->where('tool_id',$docTool)->value('employee_id')==2);
$expectRejected(fn()=>$tools->batchAssign($request(['tool_ids'=>[$docTool],'employee_id'=>2,'assigned_at'=>$today,'initial_custody'=>true])));
$tools->editMetadata($request(['name'=>'Taladro verificado','brand'=>'Marca verificada','notes'=>'Cantidad verificada','resolve_review'=>true,'resolution'=>'Inspeccion física']),$docTool);
assert(!str_contains((string)DB::table('inventory_tools')->where('id',$docTool)->value('notes'),'[REVISAR]'));
assert(DB::table('inventory_tool_events')->where('tool_id',$docTool)->where('event_type','document_review_resolved')->exists());
assert(DB::table('inventory_tool_assignments')->where('tool_id',$docTool)->value('employee_id')==2);
echo "Custodia inicial de herramienta dañada y revisión documental verificadas.\n";
$report = $tools->printInventory($request(['view_group'=>'responsible','view_key'=>'employee:2']))->getContent();
assert(str_contains($report,'B-4') && str_contains($report,'B-5') && str_contains($report,'DOC-1') && !str_contains($report,'B-1'));
$report = $tools->printInventory($request(['view_group'=>'responsible','view_key'=>'workshop']))->getContent();
assert(str_contains($report,'FIX-1') && str_contains($report,'RES-1') && !str_contains($report,'B-4'));
$report = $tools->printInventory($request(['view_group'=>'state','view_key'=>'damaged']))->getContent();
assert(str_contains($report,'B-2') && str_contains($report,'DOC-1') && !str_contains($report,'B-4'));
$report = $tools->printInventory($request(['view_group'=>'responsible','availability'=>'assigned']))->getContent();
assert(str_contains($report,'B-1') && str_contains($report,'B-4') && !str_contains($report,'FIX-1'));
echo "Impresión consolidada por responsable, taller, estado y todos los asignados verificada.\n";
$report = $tools->printInventory($request(['view_group'=>'responsible','availability'=>'assigned','search'=>'Martillo','category'=>'','employee_id'=>2]))->getContent();
assert(str_contains($report,'B-4') && !str_contains($report,'B-5') && !str_contains($report,'B-1'));
$report = $tools->printInventory($request(['view_group'=>'responsible','view_key'=>'employee:2','availability'=>'blocked']))->getContent();
assert(str_contains($report,'DOC-1') && !str_contains($report,'B-4') && !str_contains($report,'B-2'));
echo "Filtros combinados respetados en la impresión consolidada.\n";
$report = $tools->printInventory($request(['view_group'=>'responsible']))->getContent();
assert(str_contains($report,'<h2>Empleado editado Dos · 3 herramientas</h2>'));
assert(str_contains($report,'<h2>Taller · Herramientas fijas · 2 herramientas</h2>'));
assert(str_contains($report,'<span>Herramientas:</span> '.DB::table('inventory_tools')->whereNull('deleted_at')->count()));
echo "Subtotales por grupo y total general del reporte verificados.\n";

$warehouseId = DB::table('inventory_warehouses')->insertGetId(['code'=>'UB-PRUEBA','name'=>'Bodega prueba']);
$locationId = DB::table('inventory_locations')->insertGetId(['warehouse_id'=>$warehouseId,'code'=>'TALLER','name'=>'Taller de prueba']);
$anotherLocation = DB::table('inventory_locations')->insertGetId(['warehouse_id'=>$warehouseId,'code'=>'ESTANTE','name'=>'Estante de prueba']);
$inactiveLocation = DB::table('inventory_locations')->insertGetId(['warehouse_id'=>$warehouseId,'code'=>'INACTIVA','name'=>'Inactiva','active'=>false]);
$oldCustody = DB::table('inventory_tool_assignments')->where('tool_id',$docTool)->first();
$metadata = ['name'=>'Taladro verificado','brand'=>'Marca verificada','notes'=>'Cantidad verificada'];
$tools->editMetadata($request([...$metadata,'location_id'=>$locationId]),$docTool);
assert((int) DB::table('inventory_tools')->where('id',$docTool)->value('location_id') === $locationId);
$view = json_decode((string) $tools->index()->toResponse($viewRequest)->getContent(),true,flags:JSON_THROW_ON_ERROR);
$byCode = array_column($view['props']['tools'],null,'code');
assert($byCode['DOC-1']['location_id'] === $locationId && $byCode['DOC-1']['location'] === 'Bodega prueba / Taller de prueba');
assert(str_contains($tools->printInventory($request(['search'=>'DOC-1']))->getContent(),'Bodega prueba / Taller de prueba'));
$tools->editMetadata($request([...$metadata,'location_id'=>$anotherLocation]),$docTool);
assert((int)DB::table('inventory_tools')->where('id',$docTool)->value('location_id') === $anotherLocation);
$tools->editMetadata($request($metadata),$docTool);
assert((int)DB::table('inventory_tools')->where('id',$docTool)->value('location_id') === $anotherLocation);
$expectRejected(fn()=>$tools->editMetadata($request([...$metadata,'location_id'=>$inactiveLocation]),$docTool));
$expectRejected(fn()=>$tools->editMetadata($request([...$metadata,'location_id'=>999999]),$docTool));
DB::table('inventory_warehouses')->where('id',$warehouseId)->update(['active'=>false]);
$expectRejected(fn()=>$tools->editMetadata($request([...$metadata,'location_id'=>$locationId]),$docTool));
$tools->editMetadata($request([...$metadata,'location_id'=>$anotherLocation]),$docTool);
assert((int)DB::table('inventory_tools')->where('id',$docTool)->value('location_id') === $anotherLocation);
$tools->editMetadata($request([...$metadata,'location_id'=>null]),$docTool);
assert(DB::table('inventory_tools')->where('id',$docTool)->value('location_id') === null);
assert(DB::table('inventory_tools')->where('id',$docTool)->value('status') === 'damaged');
assert(DB::table('inventory_tool_assignments')->where('tool_id',$docTool)->first() == $oldCustody);
assert(DB::table('inventory_tool_events')->where('tool_id',$docTool)->where('event_type','metadata_updated')->where('notes','like','%Estante de prueba%')->exists());
echo "Ubicación editable, validación, impresión y custodia intacta verificadas.\n";
