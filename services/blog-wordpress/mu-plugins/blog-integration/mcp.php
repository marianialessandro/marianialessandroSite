<?php

defined('ABSPATH') || exit;

function portfolio_mcp_resources(): array
{
    return [
        'posts' => ['title', 'content', 'excerpt', 'slug', 'status', 'date', 'categories', 'tags', 'featured_media', 'sticky', 'meta'],
        'pages' => ['title', 'content', 'excerpt', 'slug', 'status', 'date', 'parent', 'featured_media', 'menu_order'],
        'portfolio_book' => ['title', 'content', 'slug', 'status', 'date', 'book_category', 'meta'],
        'categories' => ['name', 'slug', 'description', 'parent'],
        'tags' => ['name', 'slug', 'description'],
        'book_category' => ['name', 'slug', 'description', 'parent'],
        'comments' => ['content', 'status'],
        'media' => ['title', 'description', 'caption', 'alt_text', 'post'],
        'users' => ['name', 'description', 'first_name', 'last_name'],
    ];
}

function portfolio_mcp_permission(WP_REST_Request $request): bool|WP_Error
{
    $header = $request->get_header('authorization') ?? '';
    $digest = defined('BLOG_MCP_KEY_SHA256') ? BLOG_MCP_KEY_SHA256 : '';
    if (!preg_match('/\A[a-f0-9]{64}\z/', $digest) || !preg_match('/\ABearer (nutrition_mcp_[A-Za-z0-9_-]{43})\z/i', $header, $match) || !hash_equals($digest, hash('sha256', $match[1]))) {
        return new WP_Error('mcp_unauthorized', 'Invalid MCP key.', ['status' => 401]);
    }

    $scope = $request->get_method() === 'GET' ? 'site:read' : 'site:write';
    $userId = defined('BLOG_MCP_ADMIN_ID') ? BLOG_MCP_ADMIN_ID : 0;
    if (!defined('BLOG_MCP_SCOPES') || !in_array($scope, BLOG_MCP_SCOPES, true) || !$userId || !user_can($userId, 'manage_options')) {
        return new WP_Error('mcp_forbidden', 'Insufficient MCP permission.', ['status' => 403]);
    }

    return true;
}

function portfolio_mcp_dispatch(WP_REST_Request $request): WP_REST_Response|WP_Error
{
    $path = $request->get_url_params();
    $resource = $path['resource'];
    $id = $path['id'] ?? null;
    $method = $request->get_method();
    $core = new WP_REST_Request($method, '/wp/v2/'.$resource.($id ? '/'.$id : ''));
    if ($method === 'GET') {
        $query = ['context' => 'edit'];
        if ($id === null) {
            $query['per_page'] = 20;
            $query['page'] = $request->get_param('page') ?? 1;
            $query['search'] = $request->get_param('search') ?? '';
            if (in_array($resource, ['posts', 'pages', 'portfolio_book'], true)) {
                $query['status'] = 'any';
            }
        }
        $core->set_query_params($query);
    } else {
        $body = $request->get_json_params();
        if (!is_array($body) || !$body || array_diff(array_keys($body), portfolio_mcp_resources()[$resource])) {
            return new WP_Error('mcp_invalid_fields', 'Invalid fields for this resource.', ['status' => 400]);
        }
        foreach (array_intersect(['content', 'excerpt', 'description', 'caption'], array_keys($body)) as $field) {
            if (!is_string($body[$field])) {
                return new WP_Error('mcp_invalid_content', 'Text fields must be strings.', ['status' => 400]);
            }
            $body[$field] = wp_kses_post($body[$field]);
        }
        $core->set_body_params($body);
    }

    $previous = get_current_user_id();
    wp_set_current_user(BLOG_MCP_ADMIN_ID);
    try {
        $response = rest_do_request($core);
        $response->header('Cache-Control', 'no-store');
        return $response;
    } finally {
        wp_set_current_user($previous);
    }
}

add_action('rest_api_init', static function () {
    $resources = implode('|', array_keys(portfolio_mcp_resources()));
    $creatable = 'posts|pages|portfolio_book|categories|tags|book_category';
    $endpoint = ['permission_callback' => 'portfolio_mcp_permission', 'callback' => 'portfolio_mcp_dispatch'];
    register_rest_route('portfolio-mcp/v1', '/(?P<resource>'.$resources.')', $endpoint + ['methods' => 'GET', 'args' => ['page' => ['type' => 'integer', 'minimum' => 1], 'search' => ['type' => 'string', 'maxLength' => 200]]]);
    register_rest_route('portfolio-mcp/v1', '/(?P<resource>'.$creatable.')', $endpoint + ['methods' => 'POST']);
    register_rest_route('portfolio-mcp/v1', '/(?P<resource>'.$resources.')/(?P<id>[1-9][0-9]*)', $endpoint + ['methods' => ['GET', 'POST']]);
});
