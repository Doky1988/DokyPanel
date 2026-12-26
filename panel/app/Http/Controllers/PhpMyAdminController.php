<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PhpMyAdminController extends Controller
{
    /**
     * Single sign-on into phpMyAdmin: create the short-lived signon session that
     * phpMyAdmin's "signon" auth type reads (see /etc/phpmyadmin/config.inc.php).
     */
    public function sso(Request $request): RedirectResponse
    {
        $envFile = (string) config('dokypanel.pma_env');
        $vars = [];
        foreach (@file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $vars[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
        }

        $user = $vars['PMA_DB_USER'] ?? '';
        $pass = $vars['PMA_DB_PASS'] ?? '';
        if ($user === '' || $pass === '') {
            return redirect()->route('databases.index')->with('error', 'A phpMyAdmin egyszeri bejelentkezés nincs beállítva (hiányzik a '.$envFile.' fájl).');
        }

        // Finish the Laravel session, then open the separate phpMyAdmin signon session.
        $request->session()->save();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        session_name('dokypanel_pma');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/phpmyadmin',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_id(bin2hex(random_bytes(16)));
        session_start();
        $_SESSION = [
            'PMA_single_signon_user' => $user,
            'PMA_single_signon_password' => $pass,
            'PMA_single_signon_host' => '127.0.0.1',
        ];
        session_write_close();

        AuditLogger::log('phpmyadmin.open');

        return redirect('/phpmyadmin/index.php');
    }
}
