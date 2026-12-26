<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounting\Infrastructure\Persistence\Services\SqlAccountingPosting;
use App\Modules\Accounting\UI\Http\Controllers\AccountingController;
use App\Modules\Accounting\UI\Http\Controllers\OperationalAccountingController;
use Database\Seeders\AccessRolesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

chdir(__DIR__.'/../..');
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:' || ini_get('zend.assertions') !== '1') {
    throw new RuntimeException('Ejecutar con SQLite en memoria y -d zend.assertions=1.');
}
foreach (['*create_users_table.php', '*create_permission_tables.php', '*extend_users_and_create_employees.php',
    '*create_accounting_tables.php', '*create_sales_tables.php', '*create_operational_accounting_tables.php'] as $pattern) {
    (require glob('database/migrations/'.$pattern)[0])->up();
}

(new AccessRolesSeeder())->run();
$accountant = User::factory()->create()->assignRole('Contabilidad');
$administrator = User::factory()->create()->assignRole('Administrador');
$viewer = User::factory()->create()->assignRole('Ventas');
auth()->setUser($accountant);
$request = static function (array $data) use ($accountant): Request {
    $request = Request::create('/', 'POST', $data);
    $request->setUserResolver(fn () => $accountant);
    return $request;
};
$reject = static function (callable $operation, string $field): void {
    try {
        $operation();
    } catch (ValidationException $exception) {
        assert(array_key_exists($field, $exception->errors()));
        return;
    }
    throw new RuntimeException("La operación debía rechazarse en {$field}.");
};

$accounting = new AccountingController();
$treasury = new OperationalAccountingController();
$posting = new SqlAccountingPosting();
$asset = ['code' => '1110', 'name' => 'Banco inicial', 'type' => 'asset', 'parent_id' => null, 'accepts_entries' => true];
$accounting->account($request($asset));
$bankLedger = (int) DB::table('accounting_accounts')->where('code', '1110')->value('id');
$accounting->updateAccount($request([...$asset, 'name' => 'Banco corregido']), $bankLedger);
assert(DB::table('accounting_accounts')->where('id', $bankLedger)->value('name') === 'Banco corregido');
$reject(fn () => $accounting->updateAccount($request([...$asset, 'parent_id' => $bankLedger]), $bankLedger), 'parent_id');

$bank = ['code' => 'BANCO', 'name' => 'Cuenta principal', 'type' => 'bank', 'accounting_account_id' => $bankLedger];
$treasury->storeTreasury($request($bank));
$bankId = (int) DB::table('accounting_treasury_accounts')->value('id');
$treasury->updateTreasury($request([...$bank, 'name' => 'Cuenta editada']), $bankId);
assert(DB::table('accounting_treasury_accounts')->where('id', $bankId)->value('name') === 'Cuenta editada');
$reject(fn () => $accounting->toggleAccount($request(['active' => false]), $bankLedger), 'active');
$treasury->toggleTreasury($request(['active' => false]), $bankId);
assert(! DB::table('accounting_treasury_accounts')->where('id', $bankId)->value('active'));
$treasury->toggleTreasury($request(['active' => true]), $bankId);

$accounting->account($request([...$asset, 'code' => '3101', 'type' => 'equity']));
$equity = (int) DB::table('accounting_accounts')->where('code', '3101')->value('id');
DB::table('accounting_periods')->insert(['year' => 2026, 'month' => 12, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'status' => 'open']);
$entry = $posting->post(['entry_date' => '2026-12-15', 'description' => 'Asiento manual de prueba'], [
    ['account_id' => $bankLedger, 'debit' => '565.00', 'credit' => '0'],
    ['account_id' => $equity, 'debit' => '0', 'credit' => '565.00'],
], $accountant->id);
$reject(fn () => $treasury->toggleTreasury($request(['active' => false]), $bankId), 'active');
$reject(fn () => $treasury->updateTreasury($request([...$bank, 'type' => 'cash']), $bankId), 'accounting_account_id');
$reject(fn () => $accounting->updateAccount($request([...$asset, 'type' => 'equity']), $equity), 'code');
$reject(fn () => $accounting->updateAccount($request(['code' => '3101', 'name' => 'Capital', 'type' => 'asset', 'accepts_entries' => true]), $equity), 'type');

$reject(fn () => $accounting->reverseJournal($request(['entry_date' => '2026-12-14', 'reason' => 'Prueba']), $entry, $posting), 'reversal');
$reversalRequest = $request(['entry_date' => '2026-12-26', 'reason' => 'Retiro de asiento de prueba']);
$accounting->reverseJournal($reversalRequest, $entry, $posting);
$reversed = DB::table('accounting_journal_entries')->where('source_type', 'manual_reversal')->where('source_id', $entry)->first();
assert($reversed !== null);
assert(DB::table('accounting_journal_entries')->where('id', $entry)->value('status') === 'posted');
assert((float) DB::table('accounting_journal_lines')->where('entry_id', $reversed->id)->where('account_id', $bankLedger)->value('credit') === 565.0);
$reject(fn () => $accounting->reverseJournal($reversalRequest, $entry, $posting), 'reversal');
$reject(fn () => $accounting->reverseJournal($reversalRequest, (int) $reversed->id, $posting), 'reversal');
$treasury->toggleTreasury($request(['active' => false]), $bankId);
$accounting->toggleAccount($request(['active' => false]), $bankLedger);
assert(! DB::table('accounting_accounts')->where('id', $bankLedger)->value('active'));

auth()->setUser($administrator);
$accounting->toggleAccount($request(['active' => true]), $bankLedger);
$treasury->toggleTreasury($request(['active' => true]), $bankId);
assert(DB::table('accounting_treasury_accounts')->where('id', $bankId)->value('active'));

auth()->setUser($viewer);
try {
    $accounting->updateAccount($request($asset), $bankLedger);
    throw new RuntimeException('Ventas no debe editar el catálogo contable.');
} catch (AuthorizationException) {
    echo "Catálogo, tesorería, saldos, reversión y permisos verificados.\n";
}
