<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class CardIconsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dokypanel.panel_host' => 'panel.example.com',
            'dokypanel.server_hostname' => 'server.example.com',
        ]);
        $this->agent = new FakeAgent;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->user = User::factory()->create();
    }

    public function test_pages_without_existing_icon_chips_show_card_title_icons(): void
    {
        $pages = [
            '/weboldalak' => '<div class="card-title"><svg class="ic"><use href="#i-globe"></use></svg>Weboldalak</div>',
            '/adatbazisok' => '<div class="card-title"><svg class="ic"><use href="#i-database"></use></svg>Adatbázisok</div>',
            '/dns' => '<div class="card-title"><svg class="ic"><use href="#i-dns"></use></svg>DNS zónák</div>',
            '/ftp' => '<div class="card-title"><svg class="ic"><use href="#i-folder"></use></svg>FTP fiókok</div>',
            '/levelezes' => '<div class="card-title"><svg class="ic"><use href="#i-mail"></use></svg>Levelezési domainek</div>',
            '/tanusitvanyok' => '<div class="card-title"><svg class="ic"><use href="#i-shield-check"></use></svg>Tanúsítványok</div>',
            '/biztonsagi-mentes' => '<div class="card-title"><svg class="ic"><use href="#i-archive"></use></svg>Biztonsági mentések</div>',
            '/tuzfal' => '<div class="card-title"><svg class="ic"><use href="#i-firewall"></use></svg>Tűzfalszabályok</div>',
            '/szolgaltatasok' => '<div class="card-title"><svg class="ic"><use href="#i-server"></use></svg>Szolgáltatások</div>',
            '/naplo' => '<div class="card-title"><svg class="ic"><use href="#i-file"></use></svg>Műveletek naplója</div>',
            '/beallitasok' => '<div class="card-title"><svg class="ic"><use href="#i-lock"></use></svg>Kétfaktoros hitelesítés (2FA)</div>',
            '/rendszerallapot' => '<div class="card-title"><svg class="ic"><use href="#i-server"></use></svg>Szolgáltatások</div>',
        ];

        foreach ($pages as $url => $snippet) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertSee($snippet, false);
        }
    }
}
