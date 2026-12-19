<?php

return [
    'host' => env('MCP_SQL_DB_HOST', env('DB_HOST', 'localhost')),
    'port' => env('MCP_SQL_DB_PORT', env('DB_PORT', 3306)),
    'database' => env('MCP_SQL_DB_DATABASE', env('DB_DATABASE')),
    'username' => env('MCP_SQL_DB_USERNAME'),
    'password' => env('MCP_SQL_DB_PASSWORD'),
];
