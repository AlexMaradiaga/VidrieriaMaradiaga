<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Inventory\Application\Ports\InventoryOperationsInterface;
use App\Modules\Projects\Application\ProjectWorkflow;
use App\Modules\Projects\UI\Http\Controllers\ProjectController;
use App\Modules\Sales\UI\Http\Controllers\CustomerController;
use Carbon\CarbonImmutable;
use Database\Seeders\AccessRolesSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

chdir(__DIR__.'/../..');
foreach (['APP_ENV'=>'testing', 'DB_CONNECTION'=>'sqlite', 'DB_DATABASE'=>':memory:', 'DB_URL'=>'',
    'CACHE_STORE'=>'array', 'SESSION_DRIVER'=>'array'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:' || ini_get('zend.assertions') !== '1') {
    throw new RuntimeException('Ejecutar con SQLite en memoria y -d zend.assertions=1.');
}
foreach (['*create_users_table.php','*create_inventory_units_table.php','*create_inventory_categories_table.php',
    '*create_inventory_suppliers_table.php','*create_inventory_warehouses_table.php','*create_inventory_locations_table.php',
    '*create_inventory_products_table.php','*create_permission_tables.php','*extend_users_and_create_employees.php',
    '*create_accounting_tables.php','*create_sales_tables.php','*create_operational_accounting_tables.php'] as $pattern) {
    (require glob('database/migrations/'.$pattern)[0])->up();
}
// Estas tablas productivas agregan CHECK específicos de SQL Server. Este ensayo verifica el enlace del proyecto en SQLite.
Schema::create('inventory_movements', fn ($table) => $table->id());
Schema::create('inventory_movement_lines', function ($table): void {
    $table->id();
    $table->foreignId('movement_id');
    $table->foreignId('product_id');
    $table->decimal('total_cost', 18, 4);
});
(require glob('database/migrations/*create_project_sales_workflow.php')[0])->up();
(new AccessRolesSeeder())->run();
$user = User::factory()->create()->assignRole('Ventas');
auth()->setUser($user);
$request = static function (array $data) use ($user): Request {
    $request = Request::create('/', 'POST', $data);
    $request->setUserResolver(fn () => $user);
    return $request;
};
$reject = static function (callable $operation, string $expected): void {
    try {
        $operation();
    } catch (ValidationException $e) {
        assert(isset($e->errors()[$expected]));
        return;
    }
    throw new RuntimeException('Se esperaba un error en '.$expected);
};
$today = '2026-12-26';
CarbonImmutable::setTestNow(CarbonImmutable::parse($today.' 12:00', 'America/Tegucigalpa'));
$workflow = new ProjectWorkflow();
$controller = new ProjectController();
$customerController = new CustomerController();
$client = ['code'=>'TEST', 'name'=>'Cliente original', 'credit_limit'=>0, 'payment_terms_days'=>0];
$customerController->store($request($client));
$customer = (int) DB::table('sales_customers')->value('id');
$controller->validity($request(['days'=>20]));
$days = (int) DB::table('quotation_validities')->where('days',20)->value('id');
$draft = [
    'operation_key'=>(string) Str::uuid(), 'customer_id'=>$customer, 'validity_id'=>$days,
    'branch'=>'CH', 'area'=>'Vidrio', 'name'=>'Proyecto de prueba', 'site'=>'Tegucigalpa', 'seller'=>'Ventas',
    'lines'=>[['section'=>'Local 1', 'description'=>'Ventana', 'width'=>105, 'height'=>210, 'measure_unit'=>'cm', 'quantity'=>4, 'unit_price'=>125.25]],
];
$reject(fn () => $controller->store($request([...$draft, 'lines'=>[array_diff_key($draft['lines'][0], ['measure_unit'=>true])]]), $workflow), 'lines.0.measure_unit');
$controller->store($request($draft), $workflow);
$id = (int) DB::table('project_quotes')->value('id');
assert($workflow->issueQuote($draft,(int) $user->id)===$id);
assert((string) DB::table('project_quotes')->value('expires_on') === '2027-01-14');
assert((float) DB::table('project_quotes')->value('total') === 501.0);
$controller->validity($request(['active'=>false]), $days);
assert((string) DB::table('project_quotes')->value('expires_on') === '2027-01-14');
$customerController->update($request([...$client,'name'=>'Cliente actualizado']), $customer);
assert(DB::table('sales_customers')->value('name') === 'Cliente actualizado');
assert(json_decode(DB::table('project_quotes')->value('customer_snapshot'), true)['name'] === 'Cliente original');

CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-15 12:00', 'America/Tegucigalpa'));
$sale = ['sold_on'=>$today, 'required_advance'=>100];
$reject(fn () => $workflow->sell($id, $sale, (int) $user->id), 'project');
CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-14 12:00', 'America/Tegucigalpa'));
$project = $workflow->sell($id, $sale, (int) $user->id);
assert($project===$workflow->sell($id,$sale,(int) $user->id));
assert(DB::table('inventory_movements')->count()===0);
$line = (int) DB::table('project_quote_lines')->value('id');
$fabrication = ['operation_key'=>(string) Str::uuid(),'responsible'=>'Taller','lines'=>[['line_id'=>$line,'quantity'=>3]]];
$reject(fn () => $workflow->createOrder($project,'fabrication',$fabrication,(int) $user->id), 'project');
$ledger = DB::table('accounting_accounts')->insertGetId(['code'=>'101','name'=>'Caja','type'=>'asset','accepts_entries'=>true,'active'=>true]);
$cash = DB::table('accounting_treasury_accounts')->insertGetId(['code'=>'CAJA','name'=>'Caja principal','type'=>'cash','accounting_account_id'=>$ledger,'active'=>true]);
$payment = ['operation_key'=>(string) Str::uuid(),'paid_on'=>$today,'amount'=>100,'treasury_account_id'=>$cash,'method'=>'cash'];
$workflow->recordPayment($project,$payment,(int) $user->id);
$workflow->recordPayment($project,$payment,(int) $user->id);
assert($workflow->paid($project)->isEqualTo('100'));
$reject(fn () => $workflow->recordPayment($project,[...$payment,'operation_key'=>(string) Str::uuid(),'amount'=>402],(int) $user->id), 'project');
$order = $workflow->createOrder($project,'fabrication',$fabrication,(int) $user->id);
$reject(fn () => $workflow->createOrder($project,'fabrication',[...$fabrication,'operation_key'=>(string) Str::uuid()],(int) $user->id), 'project');
$orderLine = (int) DB::table('project_order_lines')->where('order_id',$order)->value('id');
$delivery = ['operation_key'=>(string) Str::uuid(),'responsible'=>'Despacho','lines'=>[['line_id'=>$orderLine,'quantity'=>2]]];
$reject(fn () => $workflow->createOrder($project,'delivery',$delivery,(int) $user->id), 'project');
$reject(fn () => $workflow->advanceOrder($project,$order,['status'=>'in_progress'],(int) $user->id), 'project');
$controller->material($request(['material_status'=>'ready']),$project,$workflow);
$workflow->advanceOrder($project,$order,['status'=>'in_progress'],(int) $user->id);
$inventory = new class implements InventoryOperationsInterface {
    public function registerExit(array $data, int $userId): array
    {
        assert($data['reason'] === 'production');
        assert(str_starts_with($data['reference'], 'OF-'));

        return ['movement_id' => DB::table('inventory_movements')->insertGetId([]), 'repeated' => false];
    }

    public function transfer(array $data, int $userId): array
    {
        throw new LogicException('El flujo del proyecto no realiza traslados.');
    }

    public function registerCount(array $data, int $userId): array
    {
        throw new LogicException('El flujo del proyecto no registra conteos.');
    }
};
$materialIssue = ['operation_key'=>(string) Str::uuid(),'product_id'=>1,'location_id'=>1,'unit_id'=>1,'quantity'=>2];
$workflow->issueMaterials($project,$order,$materialIssue,(int) $user->id,$inventory);
$workflow->issueMaterials($project,$order,$materialIssue,(int) $user->id,$inventory);
assert(DB::table('project_material_issues')->where('order_id',$order)->count()===1);

$workflow->advanceOrder($project,$order,['status'=>'completed'],(int) $user->id);
$shipment = $workflow->createOrder($project,'delivery',$delivery,(int) $user->id);
$reject(fn () => $workflow->createOrder($project,'delivery',[...$delivery,'operation_key'=>(string) Str::uuid()],(int) $user->id), 'project');
$reject(fn () => $workflow->advanceOrder($project,$shipment,['status'=>'completed'],(int) $user->id), 'project');
$workflow->advanceOrder($project,$shipment,['status'=>'completed','received_by'=>'Receptor de prueba'],(int) $user->id);
assert(DB::table('project_orders')->where('id',$shipment)->value('received_by')==='Receptor de prueba');

$controller->show($id,$workflow);
$controller->index($request(['view'=>'control','pending'=>1]));
$number = ProjectWorkflow::quoteNumber($id);
assert(str_contains($controller->printQuote($id)->render(),$number));
assert(str_contains($controller->printOrder($shipment)->render(),'Receptor de prueba'));
assert(str_contains($controller->printReceipt((int) DB::table('sold_project_payments')->value('id'))->render(),$number));
$controller->fiscal($request(['modality'=>'cai','fiscal_number'=>'001-001-01-00000001','authorization_code'=>'CAI-DE-PRUEBA',
    'issued_on'=>$today,'total'=>501]),$project,$workflow);
assert(DB::table('project_fiscal_documents')->where('project_id',$project)->value('fiscal_number')==='001-001-01-00000001');
assert(DB::table('inventory_movements')->count()===1);
assert(DB::table('sales_documents')->count()===0);

(require glob('database/migrations/*create_project_sales_workflow.php')[0])->down();
assert(! DB::getSchemaBuilder()->hasColumn('purchasing_documents','project_id'));
echo "Consumo, vigencia, ventas, historial del cliente, anticipos, pedidos parciales, entregas, recibo y vínculo fiscal verificados.\n";
