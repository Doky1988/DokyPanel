<?php

return [
    'name' => 'DokyPanel',
    'version' => '0.12.0',
    'panel_host' => env('DOKYPANEL_PANEL_HOST', 'panel.example.com'),
    'server_hostname' => env('DOKYPANEL_SERVER_HOSTNAME', gethostname() ?: 'localhost'),
    'agent_socket' => env('DOKYPANEL_AGENT_SOCKET', '/run/dokypanel/agent.sock'),
    'agent_token_file' => env('DOKYPANEL_AGENT_TOKEN_FILE', '/etc/dokypanel/agent.token'),
    'pma_env' => env('DOKYPANEL_PMA_ENV', '/etc/dokypanel/pma.env'),
    'dmarc_rua' => env('DOKYPANEL_DMARC_RUA', ''),
    'sites_base' => '/var/www/vhosts',
];
