<?php

namespace Tests\Feature;

use Tests\TestCase;

class PhpMyAdminIsolationTest extends TestCase
{
    public function test_phpmyadmin_runs_in_a_separate_fpm_pool_and_without_grant_option(): void
    {
        $panel = file_get_contents(base_path('../installer/lib/panel.sh'));

        $this->assertStringContainsString('user = dokypanel-pma', $panel);
        $this->assertStringContainsString('listen = /run/php/dokypanel-pma.sock', $panel);
        $this->assertStringContainsString('open_basedir] = /usr/share/phpmyadmin:/etc/phpmyadmin:/var/lib/phpmyadmin:${pma_session_dir}', $panel);
        $this->assertStringNotContainsString('${CONF_DIR}:/run/dokypanel:/usr/share/phpmyadmin', $panel);
        $this->assertSame(2, substr_count($panel, 'php_admin_value[session.save_path] = ${pma_session_dir}'));
        $this->assertStringNotContainsString('php_admin_value[session.save_path] = /var/lib/php/sessions', $panel);
        // PHP-FPM pool konfigban csak ';' kezdetű megjegyzés lehet, a '#' hibás.
        $this->assertStringContainsString('; A phpMyAdmin signon sessionnek', $panel);
        $this->assertStringNotContainsString('# A phpMyAdmin signon sessionnek', $panel);
        $this->assertStringContainsString('restore_fpm_pools', $panel);
        $this->assertStringContainsString('SignonCookieParams', $panel);
        $this->assertStringContainsString("'path' => '/phpmyadmin'", $panel);
        $this->assertStringNotContainsString("GRANT ALL PRIVILEGES ON *.* TO 'dokypanel_pma'@'localhost';", $panel);
        $this->assertStringContainsString("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'dokypanel_pma'@'localhost';", $panel);
        $this->assertStringContainsString('GRANT ALL PRIVILEGES ON \`${user_db}\`.* TO \'dokypanel_pma\'@\'localhost\';', $panel);
        $this->assertStringContainsString('SELECT name FROM \`${db_name}\`.\`databases\`', $panel);
        $this->assertStringNotContainsString("'dokypanel_pma'@'localhost' WITH GRANT OPTION", $panel);
    }

    public function test_phpmyadmin_vhost_uses_the_dedicated_socket_and_shared_signon_session_path(): void
    {
        $web = file_get_contents(base_path('../installer/lib/web.sh'));
        $controller = file_get_contents(app_path('Http/Controllers/PhpMyAdminController.php'));

        $this->assertStringContainsString('proxy:unix:/run/php/dokypanel-pma.sock|fcgi://localhost', $web);
        $this->assertStringContainsString("config('dokypanel.pma_session_path')", $controller);
        $this->assertSame('/var/lib/php/dokypanel-pma-sessions', config('dokypanel.pma_session_path'));
        foreach ([
            '/usr/share/phpmyadmin/setup',
            '/usr/share/phpmyadmin/libraries',
            '/usr/share/phpmyadmin/templates',
            '/usr/share/phpmyadmin/vendor',
        ] as $deniedDir) {
            $this->assertStringContainsString("<Directory {$deniedDir}>\n        Require all denied\n    </Directory>", $web);
        }
        $this->assertStringContainsString('<Files "config.inc.php">'."\n".'            Require all denied', $web);
        $this->assertStringContainsString("Header always set Content-Security-Policy \"frame-ancestors 'self'\"", $web);
    }
}
