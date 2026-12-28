<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\CertController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DnsController;
use App\Http\Controllers\FirewallController;
use App\Http\Controllers\FtpController;
use App\Http\Controllers\MailAliasController;
use App\Http\Controllers\MailDomainController;
use App\Http\Controllers\MailMailboxController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\PhpMyAdminController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\SystemLogController;
use Illuminate\Support\Facades\Route;
use Illuminate\Session\Middleware\AuthenticateSession;

// A karbantartási oldal ezt kérdezi: 503 a frissítés alatt, 204 után.
Route::get('/dokypanel-maintenance-status', [MaintenanceController::class, 'status']);

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');
});

Route::get('/two-factor', [TwoFactorController::class, 'show'])->name('two-factor.show');
Route::post('/two-factor', [TwoFactorController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('two-factor.verify');

Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware(['auth', '2fa', AuthenticateSession::class])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    // Websites
    Route::get('/weboldalak', [SiteController::class, 'index'])->name('sites.index');
    Route::post('/weboldalak', [SiteController::class, 'store'])->name('sites.store');
    Route::get('/weboldalak/{site}/szerkesztes', [SiteController::class, 'edit'])->whereNumber('site')->name('sites.edit');
    Route::put('/weboldalak/{site}', [SiteController::class, 'update'])->whereNumber('site')->name('sites.update');
    Route::post('/weboldalak/{site}/ssl', [SiteController::class, 'issueSsl'])->whereNumber('site')->name('sites.ssl');
    Route::delete('/weboldalak/{site}', [SiteController::class, 'destroy'])->whereNumber('site')->name('sites.destroy');

    // Databases + phpMyAdmin
    Route::get('/adatbazisok', [DatabaseController::class, 'index'])->name('databases.index');
    Route::post('/adatbazisok', [DatabaseController::class, 'store'])->name('databases.store');
    Route::post('/adatbazisok/{database}/jelszo', [DatabaseController::class, 'password'])->whereNumber('database')->name('databases.password');
    Route::get('/adatbazisok/{database}/dump', [DatabaseController::class, 'dump'])->whereNumber('database')->name('databases.dump');
    Route::delete('/adatbazisok/{database}', [DatabaseController::class, 'destroy'])->whereNumber('database')->name('databases.destroy');
    Route::get('/pma-sso', [PhpMyAdminController::class, 'sso'])->name('phpmyadmin.sso');

    // DNS zones
    Route::get('/dns', [DnsController::class, 'index'])->name('dns.index');
    Route::post('/dns', [DnsController::class, 'store'])->name('dns.store');
    Route::get('/dns/{zone}', [DnsController::class, 'show'])->whereNumber('zone')->name('dns.show');
    Route::post('/dns/{zone}/rekordok', [DnsController::class, 'storeRecord'])->whereNumber('zone')->name('dns.records.store');
    Route::delete('/dns/{zone}/rekordok/{record}', [DnsController::class, 'destroyRecord'])->whereNumber('zone')->whereNumber('record')->name('dns.records.destroy');
    Route::delete('/dns/{zone}', [DnsController::class, 'destroy'])->whereNumber('zone')->name('dns.destroy');

    // FTP accounts
    Route::get('/ftp', [FtpController::class, 'index'])->name('ftp.index');
    Route::post('/ftp', [FtpController::class, 'store'])->name('ftp.store');
    Route::put('/ftp/{ftp}', [FtpController::class, 'update'])->name('ftp.update');
    Route::delete('/ftp/{ftp}', [FtpController::class, 'destroy'])->name('ftp.destroy');

    // Mail (M2)
    Route::get('/levelezes', [MailDomainController::class, 'index'])->name('mail.index');
    Route::post('/levelezes', [MailDomainController::class, 'store'])->name('mail.store');
    Route::get('/levelezes/{mailDomain}', [MailDomainController::class, 'show'])->whereNumber('mailDomain')->name('mail.show');
    Route::post('/levelezes/{mailDomain}/dns', [MailDomainController::class, 'syncDns'])->whereNumber('mailDomain')->name('mail.dns.sync');
    Route::delete('/levelezes/{mailDomain}', [MailDomainController::class, 'destroy'])->whereNumber('mailDomain')->name('mail.destroy');
    Route::post('/levelezes/{mailDomain}/postafiak', [MailMailboxController::class, 'store'])->whereNumber('mailDomain')->name('mail.mailboxes.store');
    Route::get('/levelezes/{mailDomain}/postafiak/{mailbox}/szerkesztes', [MailMailboxController::class, 'edit'])->whereNumber('mailDomain')->whereNumber('mailbox')->name('mail.mailboxes.edit');
    Route::put('/levelezes/{mailDomain}/postafiak/{mailbox}', [MailMailboxController::class, 'update'])->whereNumber('mailDomain')->whereNumber('mailbox')->name('mail.mailboxes.update');
    Route::delete('/levelezes/{mailDomain}/postafiak/{mailbox}', [MailMailboxController::class, 'destroy'])->whereNumber('mailDomain')->whereNumber('mailbox')->name('mail.mailboxes.destroy');
    Route::post('/levelezes/{mailDomain}/aliasok', [MailAliasController::class, 'store'])->whereNumber('mailDomain')->name('mail.aliases.store');
    Route::delete('/levelezes/{mailDomain}/aliasok/{alias}', [MailAliasController::class, 'destroy'])->whereNumber('mailDomain')->whereNumber('alias')->name('mail.aliases.destroy');

    // Certificates
    Route::get('/tanusitvanyok', [CertController::class, 'index'])->name('certs.index');
    Route::post('/tanusitvanyok/{name}/ujrageneralas', [CertController::class, 'renew'])->name('certs.renew');

    // Services, audit log, settings
    Route::get('/szolgaltatasok', [ServiceController::class, 'index'])->name('services.index');
    Route::post('/szolgaltatasok/{name}/{action}', [ServiceController::class, 'action'])
        ->whereIn('action', ['start', 'stop', 'restart', 'reload'])
        ->name('services.action');

    Route::get('/naplo', [AuditLogController::class, 'index'])->name('audit.index');

    Route::get('/beallitasok', [SettingsController::class, 'index'])->name('settings.index');
    Route::post('/beallitasok/jelszo', [SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::post('/beallitasok/email', [SettingsController::class, 'updateEmail'])->name('settings.email');
    Route::post('/beallitasok/2fa/init', [SettingsController::class, 'totpInit'])->name('settings.totp.init');
    Route::post('/beallitasok/2fa/cancel', [SettingsController::class, 'totpCancel'])->name('settings.totp.cancel');
    Route::post('/beallitasok/2fa/enable', [SettingsController::class, 'totpEnable'])->name('settings.totp.enable');
    Route::post('/beallitasok/2fa/disable', [SettingsController::class, 'totpDisable'])->name('settings.totp.disable');
    Route::post('/beallitasok/2fa/recovery', [SettingsController::class, 'recoveryCodes'])->name('settings.totp.recovery');
    Route::delete('/beallitasok/2fa/eszkozok/{device}', [SettingsController::class, 'revokeTrustedDevice'])
        ->whereNumber('device')
        ->name('settings.trusted_devices.revoke');
    Route::delete('/beallitasok/2fa/eszkozok', [SettingsController::class, 'revokeAllTrustedDevices'])
        ->name('settings.trusted_devices.revoke_all');

    // Temporary support access
    Route::get('/beallitasok/tamogatas/allapot', [SettingsController::class, 'supportStatus'])->name('settings.support.status');
    Route::post('/beallitasok/tamogatas/inditas', [SettingsController::class, 'supportStart'])
        ->middleware('throttle:10,1')
        ->name('settings.support.start');
    Route::post('/beallitasok/tamogatas/leallitas', [SettingsController::class, 'supportStop'])->name('settings.support.stop');

    // Backups (M3)
    Route::get('/biztonsagi-mentes', [BackupController::class, 'index'])->name('backup.index');
    Route::post('/biztonsagi-mentes/mentes', [BackupController::class, 'run'])->name('backup.run');
    Route::post('/biztonsagi-mentes/{id}/visszaallas', [BackupController::class, 'restore'])->where('id', '[0-9]{8}-[0-9]{6}')->name('backup.restore');
    Route::delete('/biztonsagi-mentes/{id}', [BackupController::class, 'destroy'])->where('id', '[0-9]{8}-[0-9]{6}')->name('backup.destroy');

    // Firewall (M3)
    Route::get('/tuzfal', [FirewallController::class, 'index'])->name('firewall.index');
    Route::post('/tuzfal', [FirewallController::class, 'store'])->name('firewall.store');
    Route::get('/tuzfal/{number}/szerkesztes', [FirewallController::class, 'edit'])->whereNumber('number')->name('firewall.edit');
    Route::put('/tuzfal/{number}', [FirewallController::class, 'update'])->whereNumber('number')->name('firewall.update');
    Route::delete('/tuzfal/{number}', [FirewallController::class, 'destroy'])->whereNumber('number')->name('firewall.destroy');

    // System health & system logs (M3)
    Route::get('/rendszerallapot', [SystemController::class, 'index'])->name('system.index');
    Route::post('/rendszerallapot/frissites', [SystemController::class, 'applyUpdates'])->name('system.updates.apply');
    Route::get('/rendszerallapot/frissites/allapot', [SystemController::class, 'updatesStatus'])->name('system.updates.status');
    Route::post('/rendszerallapot/phpmyadmin/frissites', [SystemController::class, 'phpMyAdminUpdate'])->name('system.phpmyadmin.update');
    Route::post('/rendszerallapot/roundcube/frissites', [SystemController::class, 'roundcubeUpdate'])->name('system.roundcube.update');
    Route::post('/rendszerallapot/frissites-kereses', [SystemController::class, 'checkPanelUpdates'])
        ->middleware('throttle:10,1')
        ->name('system.update_check');
    Route::post('/rendszerallapot/panel/frissites', [SystemController::class, 'panelUpdate'])->name('system.panel.update');
    Route::post('/rendszerallapot/ujrainditas', [SystemController::class, 'reboot'])->name('system.reboot');

    // Automatic maintenance (M6)
    Route::get('/karbantartas', [MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::post('/karbantartas/beallitasok', [MaintenanceController::class, 'save'])->name('maintenance.save');
    Route::post('/karbantartas/futtatas', [MaintenanceController::class, 'runNow'])->name('maintenance.run');
    Route::post('/karbantartas/teszt-email', [MaintenanceController::class, 'testEmail'])->name('maintenance.test_email');
    Route::get('/naplok/rendszer', [SystemLogController::class, 'index'])->name('logs.system');
});
