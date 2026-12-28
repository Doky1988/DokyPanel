<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class PhpMyAdminSsoTest extends TestCase
{
    use RefreshDatabase;

    public function test_pma_sso_writes_shared_signon_session(): void
    {
        $dir = sys_get_temp_dir().'/dokypanel-pma-test-'.bin2hex(random_bytes(6));
        $envFile = tempnam(sys_get_temp_dir(), 'dokypanel-pma-env-');
        $this->assertNotFalse(mkdir($dir, 0770, true));
        $this->assertNotFalse(file_put_contents($envFile, "PMA_DB_USER=dokypanel_pma\nPMA_DB_PASS=secret-pass\n"));

        $previousStrictMode = ini_get('session.use_strict_mode');
        ini_set('session.use_strict_mode', '1');

        try {
            config([
                'dokypanel.pma_env' => $envFile,
                'dokypanel.pma_session_path' => $dir,
            ]);
            $agent = new FakeAgent;
            $this->app->instance(AgentClient::class, $agent);

            $user = User::factory()->create();
            $this->actingAs($user)->get('/pma-sso')->assertRedirect('/phpmyadmin/index.php');
            $this->assertSame('1', (string) ini_get('session.use_strict_mode'));

            $files = glob($dir.'/sess_*') ?: [];
            $this->assertCount(1, $files);
            $data = (string) file_get_contents($files[0]);
            $this->assertStringContainsString('PMA_single_signon_user|'.serialize('dokypanel_pma'), $data);
            $this->assertStringContainsString('PMA_single_signon_password|'.serialize('secret-pass'), $data);
            $this->assertStringContainsString('PMA_single_signon_host|'.serialize('127.0.0.1'), $data);
            $this->assertSame(0660, fileperms($files[0]) & 0777);

            $sessionId = preg_replace('/^sess_/', '', basename($files[0]));
            $this->assertContains(['chownPmaSession', $sessionId], $agent->calls);
            $this->assertDatabaseHas('audit_logs', ['action' => 'phpmyadmin.open']);
            $this->assertSame($sessionId, session('pma_session_id'));

            // Kijelentkezéskor a phpMyAdmin signon session és a hozzá tartozó cookie is megszűnik.
            $logout = $this->actingAs($user)->post('/logout');
            $logout->assertRedirect('/login');
            $logout->assertCookieExpired('dokypanel_pma');
            $this->assertFileDoesNotExist($dir.'/sess_'.$sessionId);
            $this->assertGuest();

            // Ha az agent nem tudja átadni a tulajdonjogot, a session fájl nem maradhat a lemezen.
            $agent->failPmaSession = true;
            $this->actingAs($user)->get('/pma-sso')
                ->assertRedirect('/adatbazisok')
                ->assertSessionHas('error');
            $this->assertSame([], glob($dir.'/sess_*') ?: []);
            $this->assertSame('1', (string) ini_get('session.use_strict_mode'));

            // Új SSO és sikeres kijelentkezési tisztítás.
            $agent->failPmaSession = false;
            $this->actingAs($user)->get('/pma-sso')->assertRedirect('/phpmyadmin/index.php');
            $newFiles = glob($dir.'/sess_*') ?: [];
            $this->assertCount(1, $newFiles);
            $this->actingAs($user)->post('/logout')->assertRedirect('/login');
            $this->assertFileDoesNotExist($newFiles[0]);
        } finally {
            ini_set('session.use_strict_mode', (string) $previousStrictMode);
            foreach (glob($dir.'/sess_*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
            @unlink($envFile);
        }
    }
}
