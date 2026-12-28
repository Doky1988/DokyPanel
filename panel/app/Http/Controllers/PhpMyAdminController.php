<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use App\Services\AuditLogger;
use App\Support\PmaSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PhpMyAdminController extends Controller
{
    /**
     * Single sign-on into phpMyAdmin: create the short-lived signon session that
     * phpMyAdmin's "signon" auth type reads (see /etc/phpmyadmin/config.inc.php).
     */
    public function sso(Request $request, AgentClient $agent): RedirectResponse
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

        // A phpMyAdmin saját, külön PHP-FPM poolban fut (dokypanel-pma user), ezért a
        // signon session egy közös, csoport-jogosultságú könyvtárban jön létre.
        $sessionDir = (string) config('dokypanel.pma_session_path');
        if ($sessionDir === '' || ! is_dir($sessionDir)) {
            return redirect()->route('databases.index')->with('error', 'A phpMyAdmin egyszeri bejelentkezési session könyvtára nem érhető el ('.$sessionDir.').');
        }
        session_save_path($sessionDir);

        // A korábbi signon munkamenet ne maradjon visszanyithatóan a lemezen.
        PmaSession::destroy($request->session()->get('pma_session_id'));
        $request->session()->forget('pma_session_id');

        $sessionId = bin2hex(random_bytes(16));
        $sessionFile = $sessionDir.DIRECTORY_SEPARATOR.'sess_'.$sessionId;
        // Régi, hibás path=/ alatt maradt signon cookie lejártatása, hogy ne ütközzön.
        setcookie('dokypanel_pma', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_name('dokypanel_pma');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/phpmyadmin',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        // A globális session.use_strict_mode=1 biztonsági alapbeállítás a PHP-ben
        // csak a már létező session ID-ket fogadja el. Itt szerveroldalon generált,
        // új signon sessiont hozunk létre, ezért erre a rövid műveletre kikapcsoljuk,
        // majd garantáltan visszaállítjuk.
        $previousStrictMode = ini_get('session.use_strict_mode');
        if ($previousStrictMode !== false) {
            ini_set('session.use_strict_mode', '0');
        }
        try {
            session_id($sessionId);
            if (! @session_start()) {
                return redirect()->route('databases.index')->with('error', 'A phpMyAdmin egyszeri bejelentkezési session nem indítható.');
            }
            $_SESSION = [
                'PMA_single_signon_user' => $user,
                'PMA_single_signon_password' => $pass,
                'PMA_single_signon_host' => '127.0.0.1',
            ];
            session_write_close();
        } finally {
            if ($previousStrictMode !== false) {
                ini_set('session.use_strict_mode', (string) $previousStrictMode);
            }
        }

        if (! is_file($sessionFile)) {
            return redirect()->route('databases.index')->with('error', 'A phpMyAdmin egyszeri bejelentkezési session fájl nem jött létre a megosztott session könyvtárban ('.$sessionDir.').');
        }
        @chmod($sessionFile, 0660);
        try {
            $agent->chownPmaSession($sessionId);
        } catch (AgentException $e) {
            PmaSession::destroy($sessionId);
            return redirect()->route('databases.index')->with('error', 'A phpMyAdmin session tulajdonjogának átadása sikertelen: '.$e->getMessage());
        }

        $request->session()->put('pma_session_id', $sessionId);
        AuditLogger::log('phpmyadmin.open');

        return redirect('/phpmyadmin/index.php');
    }
}
