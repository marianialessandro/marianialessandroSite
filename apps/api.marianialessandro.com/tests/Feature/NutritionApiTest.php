<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Nutrition\QueryCatalog;
use App\Services\Nutrition\QueryExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NutritionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_operation_and_discovery_require_authentication(): void
    {
        $this->getJson('/api/nutrition/queries')->assertUnauthorized();
        $this->getJson('/api/nutrition/openapi.json')->assertUnauthorized();
        foreach (app(QueryCatalog::class)->all() as $id => $operation) {
            $this->postJson('/api/nutrition/queries/'.$id.'/execute')->assertUnauthorized();
        }
        $this->getJson('/api/nutrition/queries/6.1')->assertUnauthorized();
        $this->getJson('/api/nutrition/tokens')->assertUnauthorized();
        $this->postJson('/api/nutrition/tokens')->assertUnauthorized();
        $this->deleteJson('/api/nutrition/tokens/1')->assertUnauthorized();
    }

    public function test_session_admin_can_discover_all_operations_and_non_admin_cannot(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/nutrition/queries')->assertOk()->assertJsonCount(182, 'data');
        $this->actingAs(User::factory()->nonAdmin()->create())->getJson('/api/nutrition/queries')->assertForbidden();
    }

    public function test_real_bearer_token_is_scoped_and_cannot_mint_tokens(): void
    {
        $token = User::factory()->create()->createToken('mcp', ['nutrition:read'], now()->addHour())->plainTextToken;
        $this->withToken($token)->getJson('/api/nutrition/queries')->assertOk();
        $this->withToken($token)->getJson('/api/nutrition/openapi.json')->assertOk()->assertJsonPath('openapi', '3.1.0');
        $this->withToken($token)->getJson('/api/nutrition/queries/5.1')->assertForbidden();
        $this->withToken($token)->postJson('/api/nutrition/queries/17.10/execute', ['confirm' => true])->assertForbidden();
        $this->withToken($token)->postJson('/api/nutrition/tokens')->assertUnauthorized();
    }

    public function test_expired_revoked_invalid_and_non_admin_tokens_are_rejected(): void
    {
        $user = User::factory()->create();
        $expired = $user->createToken('expired', ['nutrition:read'], now()->subMinute());
        $revoked = $user->createToken('revoked', ['nutrition:read']);
        $revoked->accessToken->delete();
        foreach ([$expired->plainTextToken, $revoked->plainTextToken, 'invalid'] as $token) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson('/api/nutrition/queries')->assertUnauthorized();
        }
        $this->app['auth']->forgetGuards();
        $token = User::factory()->nonAdmin()->create()->createToken('reader', ['nutrition:read'])->plainTextToken;
        $this->withToken($token)->getJson('/api/nutrition/queries')->assertForbidden();
    }

    public function test_mcp_key_is_read_only_and_cannot_access_administration(): void
    {
        $admin = User::factory()->create();
        $key = 'nutrition_mcp_'.str_repeat('a', 43);
        config(['nutrition_mcp.key_sha256' => hash('sha256', $key), 'nutrition_mcp.admin_id' => $admin->id]);

        $this->mock(QueryExecutor::class)->shouldReceive('execute')->once()->withArgs(fn ($operation, $parameters) => $operation['id'] === '6.1' && $parameters === [])->andReturn(['results' => []]);
        $this->withToken($key)->getJson('/api/nutrition/queries')->assertOk()->assertJsonCount(122, 'data');
        $this->withToken($key)->postJson('/api/nutrition/queries/6.1/execute')->assertOk();
        $this->withToken($key)->postJson('/api/nutrition/queries/5.1/execute')->assertForbidden();
        $this->withToken($key)->postJson('/api/nutrition/tokens')->assertUnauthorized();
        $this->withToken($key)->getJson('/api/admin/posts')->assertUnauthorized();
    }

    public function test_mcp_key_rotation_and_admin_revocation_take_effect_on_next_request(): void
    {
        $admin = User::factory()->create();
        $old = 'nutrition_mcp_'.str_repeat('a', 43);
        $new = 'nutrition_mcp_'.str_repeat('b', 43);
        config(['nutrition_mcp.key_sha256' => '', 'nutrition_mcp.admin_id' => $admin->id]);
        $this->withToken($old)->getJson('/api/nutrition/queries')->assertUnauthorized();

        config(['nutrition_mcp.key_sha256' => hash('sha256', $old)]);
        $this->withToken($old)->getJson('/api/nutrition/queries')->assertOk();
        config(['nutrition_mcp.key_sha256' => hash('sha256', $new)]);
        $this->withToken($old)->getJson('/api/nutrition/queries')->assertUnauthorized();
        $this->withToken($new)->getJson('/api/nutrition/queries')->assertOk();

        $admin->update(['is_admin' => false]);
        $this->withToken($new)->getJson('/api/nutrition/queries')->assertForbidden();
    }

    public function test_mcp_site_scopes_are_separate_and_account_updates_are_limited(): void
    {
        $admin = User::factory()->create();
        $originalEmail = $admin->email;
        $key = 'nutrition_mcp_'.str_repeat('c', 43);
        config(['nutrition_mcp.key_sha256' => hash('sha256', $key), 'nutrition_mcp.admin_id' => $admin->id]);
        $this->withToken($key)->getJson('/api/mcp/users')->assertForbidden();
        config(['nutrition_mcp.scopes' => ['site:read']]);
        $this->withToken($key)->getJson('/api/nutrition/queries')->assertForbidden();
        $this->withToken($key)->getJson('/api/mcp/users')->assertOk()->assertJsonMissingPath('data.0.password');
        $this->withToken($key)->putJson('/api/mcp/users/'.$admin->id, ['name' => 'Updated'])->assertForbidden();

        config(['nutrition_mcp.scopes' => ['site:read', 'site:write']]);
        $this->withToken($key)->putJson('/api/mcp/users/'.$admin->id, ['name' => 'Updated', 'email' => 'other@example.test'])->assertUnprocessable();
        $this->withToken($key)->putJson('/api/mcp/users/'.$admin->id, ['name' => 'Updated'])->assertOk()->assertJsonPath('data.name', 'Updated');
        $this->assertSame($originalEmail, $admin->fresh()->email);
        $this->withToken($key)->postJson('/api/mcp/posts', ['slug' => 'mcp-draft', 'title' => 'MCP draft', 'content' => 'Draft body', 'date' => '2026-12-19', 'tags' => []])->assertCreated();
        $this->assertDatabaseHas('posts', ['slug' => 'mcp-draft', 'draft' => true]);
    }

    public function test_mcp_sql_requires_explicit_scope_and_rejects_schema_changes(): void
    {
        $admin = User::factory()->create();
        $key = 'nutrition_mcp_'.str_repeat('d', 43);
        config(['nutrition_mcp.key_sha256' => hash('sha256', $key), 'nutrition_mcp.admin_id' => $admin->id]);
        $this->postJson('/api/mcp/sql', ['sql' => 'SELECT 1'])->assertUnauthorized();
        $this->withToken($key)->postJson('/api/mcp/sql', ['sql' => 'SELECT 1'])->assertForbidden();

        config(['nutrition_mcp.scopes' => ['sql:dml'], 'mcp_sql.username' => null]);
        $this->withToken($key)->postJson('/api/mcp/sql', ['sql' => 'ALTER TABLE test ADD COLUMN x INT'])->assertUnprocessable();
        $this->withToken($key)->postJson('/api/mcp/sql', ['sql' => 'SELECT 1'])->assertServiceUnavailable();
    }

    public function test_validation_and_destructive_confirmation_run_before_database_access(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson('/api/nutrition/queries/17.10/execute', ['parameters' => ['giornata_id' => 1]])->assertUnprocessable();
        $this->postJson('/api/nutrition/queries/6.2/execute')->assertUnprocessable();
        $this->postJson('/api/nutrition/queries/6.1/execute', ['parameters' => ['sql' => 'DROP DATABASE nutrizionista']])->assertUnprocessable();
        $this->postJson('/api/nutrition/queries/19.5/execute', ['parameters' => ['ultimo_id' => 10, 'page_size' => 501]])->assertUnprocessable();
        $this->postJson('/api/nutrition/queries/unknown/execute')->assertNotFound();
    }

    public function test_external_bearer_executes_using_the_shared_service(): void
    {
        $this->mock(QueryExecutor::class)->shouldReceive('execute')->once()->withArgs(fn ($operation, $parameters) => $operation['id'] === '6.1' && $parameters === [])->andReturn(['results' => []]);
        $token = User::factory()->create()->createToken('external', ['nutrition:read'])->plainTextToken;
        $this->withToken($token)->postJson('/api/nutrition/queries/6.1/execute')->assertOk();
    }

    public function test_token_lifecycle_and_cross_owner_revocation(): void
    {
        $this->actingAs(User::factory()->create());
        $created = $this->postJson('/api/nutrition/tokens', ['name' => 'MCP', 'abilities' => ['nutrition:read'], 'expires_in_minutes' => 60])->assertCreated();
        $this->postJson('/api/nutrition/tokens', ['name' => 'MCP', 'abilities' => ['*'], 'expires_in_minutes' => 60])->assertUnprocessable();
        $this->getJson('/api/nutrition/tokens')->assertOk()->assertJsonMissingPath('data.0.token');
        $other = User::factory()->create()->createToken('other', ['nutrition:read']);
        $this->deleteJson('/api/nutrition/tokens/'.$other->accessToken->id)->assertNotFound();
        $this->deleteJson('/api/nutrition/tokens/'.$created->json('id'))->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $created->json('id')]);
    }

    public function test_session_mutations_require_csrf_in_runtime(): void
    {
        $this->actingAs(User::factory()->create());
        $this->app->instance('env', 'local');
        $this->withHeaders(['Origin' => 'http://localhost:5175'])->postJson('/api/nutrition/queries/5.1/execute', ['parameters' => ['data_rif' => '2026-09-09']])->assertStatus(419);
        $this->withHeaders(['Origin' => 'http://localhost:5175'])->postJson('/api/nutrition/tokens', ['name' => 'MCP', 'abilities' => ['nutrition:read'], 'expires_in_minutes' => 60])->assertStatus(419);
    }

    public function test_cors_allows_authorization_for_configured_browser_origins(): void
    {
        $this->withHeaders(['Origin' => 'http://localhost:5175', 'Access-Control-Request-Method' => 'POST', 'Access-Control-Request-Headers' => 'Authorization,Content-Type'])->options('/api/nutrition/queries/6.1/execute')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5175');
    }
}
