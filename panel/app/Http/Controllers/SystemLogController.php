<?php

namespace App\Http\Controllers;

use App\Services\AgentClient;
use App\Services\AgentException;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SystemLogController extends Controller
{
    public const SOURCES = [
        'apache' => 'Apache hibanapló',
        'apache_panel' => 'Apache – panel vhost',
        'apache_mail' => 'Apache – webmail vhost',
        'postfix' => 'Postfix (SMTP)',
        'dovecot' => 'Dovecot (IMAP/POP3/LMTP)',
        'rspamd' => 'Rspamd (spam/DKIM)',
        'clamav' => 'ClamAV',
        'bind' => 'BIND (DNS)',
        'mariadb' => 'MariaDB',
        'proftpd' => 'ProFTPD',
        'fail2ban' => 'fail2ban',
        'agent' => 'DokyPanel agent',
        'panel' => 'DokyPanel panel (Laravel)',
        'installer' => 'Telepítő napló',
    ];

    public function index(Request $request, AgentClient $agent): View
    {
        $source = (string) $request->query('forras', 'apache');
        if (! isset(self::SOURCES[$source])) {
            $source = 'apache';
        }
        $lines = (int) $request->query('sor', 200);
        $lines = max(20, min(500, $lines));

        $content = '';
        $error = null;
        $time = null;
        try {
            $res = $agent->logs($source, $lines);
            $content = (string) ($res['content'] ?? '');
            $time = $res['time'] ?? null;
        } catch (AgentException $e) {
            $error = $e->getMessage();
        }

        return view('logs.system', [
            'sources' => self::SOURCES,
            'source' => $source,
            'lines' => $lines,
            'content' => $content,
            'time' => $time,
            'agentError' => $error,
        ]);
    }
}
