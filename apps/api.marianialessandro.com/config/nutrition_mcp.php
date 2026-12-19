<?php

return [
    'key_sha256' => env('NUTRITION_MCP_KEY_SHA256', ''),
    'admin_id' => env('NUTRITION_MCP_ADMIN_ID'),
    'scopes' => preg_split('/\s+/', trim((string) env('NUTRITION_MCP_SCOPES', 'nutrition:read')), -1, PREG_SPLIT_NO_EMPTY),
];
