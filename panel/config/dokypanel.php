<?php

return [
    'name' => 'DokyPanel',
    'version' => '0.1.0',
    'panel_host' => env('DOKYPANEL_PANEL_HOST', 'panel.example.com'),
    'agent_socket' => env('DOKYPANEL_AGENT_SOCKET', '/run/dokypanel/agent.sock'),
    'agent_token_file' => env('DOKYPANEL_AGENT_TOKEN_FILE', '/etc/dokypanel/agent.token'),
];
