<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class VerifySecureTransport extends Command
{
    protected $signature = 'security:verify-transport';
    protected $description = 'Comprueba la configuración de transporte y el cifrado efectivo de la sesión SQL Server sin mostrar secretos.';

    public function handle(): int
    {
        $ok = true;
        $check = function (string $label,bool $passed) use (&$ok): void {
            $this->line($label.': '.($passed ? 'OK' : 'PENDIENTE'));
            $ok = $ok && $passed;
        };
        $check('HTTPS de aplicación',str_starts_with((string)config('app.url'),'https://'));
        $check('Depuración desactivada',!config('app.debug'));
        $check('Cookie Secure',(bool)config('session.secure'));
        $check('Cookie HttpOnly',(bool)config('session.http_only'));
        $check('Sesión cifrada',(bool)config('session.encrypt'));
        if (config('database.default') !== 'sqlsrv') {
            $this->warn('No es una conexión SQL Server. No se pudo verificar el transporte de producción.');
            return self::FAILURE;
        }
        $cfg=DB::connection()->getConfig();
        $check('SQL Server Encrypt',in_array(strtolower((string)($cfg['encrypt']??'')),['yes','true','1','strict'],true));
        $check('Validación de certificado',in_array(strtolower((string)($cfg['trust_server_certificate']??'')),['no','false'],true) || ($cfg['trust_server_certificate']??null)===false);
        try {
            $result=DB::selectOne('SELECT encrypt_option FROM sys.dm_exec_connections WHERE session_id = @@SPID');
            $check('Cifrado de la conexión SQL activa',strtoupper((string)($result->encrypt_option??''))==='TRUE');
        } catch (Throwable) {
            $this->warn('No se pudo verificar el cifrado efectivo: comprueba conexión y permisos del DMV con el administrador de SQL Server.');
            $ok=false;
        }
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
