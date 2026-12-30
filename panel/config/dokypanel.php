<?php

return [
    'name' => 'DokyPanel',
    'version' => '0.19.30',
    'panel_host' => env('DOKYPANEL_PANEL_HOST', 'panel.example.com'),
    'server_hostname' => env('DOKYPANEL_SERVER_HOSTNAME', gethostname() ?: 'localhost'),
    'agent_socket' => env('DOKYPANEL_AGENT_SOCKET', '/run/dokypanel/agent.sock'),
    'agent_token_file' => env('DOKYPANEL_AGENT_TOKEN_FILE', '/etc/dokypanel/agent.token'),
    'auth_log' => env('DOKYPANEL_AUTH_LOG', '/var/log/dokypanel/auth.log'),
    'pma_env' => env('DOKYPANEL_PMA_ENV', '/etc/dokypanel/pma.env'),
    'pma_session_path' => env('DOKYPANEL_PMA_SESSION_PATH', '/var/lib/php/dokypanel-pma-sessions'),
    'dmarc_rua' => env('DOKYPANEL_DMARC_RUA', ''),
    'trusted_device_days' => (int) env('DOKYPANEL_TRUSTED_DEVICE_DAYS', 30),
    'sites_base' => '/var/www',
];
