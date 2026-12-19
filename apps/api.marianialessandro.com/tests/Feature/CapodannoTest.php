<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CapodannoTest extends TestCase
{
    use RefreshDatabase;

    private function operator(): User
    {
        return User::factory()->create(['is_admin' => false, 'can_access_capodanno' => true]);
    }

    public function test_app_account_uses_portal_login_without_blog_admin_permissions(): void
    {
        $operator = $this->operator();
        $credentials = ['email' => $operator->email, 'password' => 'password'];

        $this->getJson('/api/capodanno/guests')->assertUnauthorized();
        $this->postJson('/api/auth/login', $credentials)->assertUnprocessable();
        $this->withHeader('Origin', 'http://localhost:5175')->postJson('/api/apps/auth/login', $credentials)->assertOk();
        $this->getJson('/api/apps/auth/me')->assertJsonPath('can_access_capodanno', true);
        $this->getJson('/api/capodanno/guests')->assertOk();
        $this->getJson('/api/admin/posts')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $this->getJson('/api/capodanno/guests')->assertForbidden();
    }

    public function test_csv_preview_import_and_reimport_preserve_guests_with_shared_phones(): void
    {
        $operator = $this->operator();
        $this->actingAs($operator, 'web')->withHeader('Accept', 'application/json');
        $contents = "\xEF\xBB\xBFnome;cognome;telefono\nMario;Rossi;333 444 5566\nGiulia;Rossi;+393334445566\n mario ;rossi;0039 333 444 5566\n Anna ;Bianchi;abc\n";
        $csv = fn () => UploadedFile::fake()->createWithContent('invitati.csv', $contents);

        $this->post('/api/capodanno/guests/import', ['csv' => $csv()])->assertOk()
            ->assertJsonPath('rows.0.status', 'ready')
            ->assertJsonPath('rows.1.status', 'ready')
            ->assertJsonPath('rows.2.status', 'duplicate')
            ->assertJsonPath('rows.3.status', 'invalid');
        $this->assertDatabaseCount('capodanno_guests', 0);
        $this->post('/api/capodanno/guests/import', ['csv' => $csv(), 'confirm' => '1'])->assertExactJson(['added' => 2, 'duplicates' => 1, 'invalid' => 1]);
        $this->post('/api/capodanno/guests/import', ['csv' => $csv(), 'confirm' => '1'])->assertExactJson(['added' => 0, 'duplicates' => 3, 'invalid' => 1]);
        $this->assertDatabaseHas('capodanno_guests', ['name' => 'Mario Rossi', 'phone' => '3334445566', 'added_by' => $operator->id, 'ticket_code' => null]);
        $this->assertDatabaseHas('capodanno_guests', ['name' => 'Giulia Rossi', 'phone' => '+393334445566']);
    }

    public function test_ticket_issuance_and_check_in_are_idempotent_and_keep_the_original_operator(): void
    {
        $issuer = $this->operator();
        $firstValidator = $this->operator();
        $secondValidator = $this->operator();
        $fourth = $this->operator();
        $fifth = $this->operator();

        $this->actingAs($issuer, 'web')->postJson('/api/capodanno/guests', ['name' => 'Mario Rossi', 'phone' => '3334445566'])->assertCreated();
        $id = $this->getJson('/api/capodanno/guests')->json('guests.0.id');
        $this->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertExactJson(['issued' => 1]);
        $ticket = $this->getJson('/api/capodanno/guests')->json('guests.0');
        $this->assertNotNull($ticket['issued_at']);
        $this->assertSame($issuer->name, $ticket['issuer']['name']);

        $this->actingAs($fourth, 'web')->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertExactJson(['issued' => 0]);
        $this->actingAs($fifth, 'web')->getJson('/api/capodanno/ticket?code='.$ticket['ticket_code'])->assertOk()->assertJsonPath('checked_in_at', null);
        $this->assertDatabaseHas('capodanno_guests', ['id' => $id, 'checked_in_by' => null]);

        $first = $this->actingAs($firstValidator, 'web')->postJson('/api/capodanno/ticket', ['code' => $ticket['ticket_code']])->assertOk()->assertJsonPath('checked_in_now', true);
        $this->travel(2)->minutes();
        $this->actingAs($secondValidator, 'web')->postJson('/api/capodanno/ticket', ['code' => $ticket['ticket_code']])->assertOk()
            ->assertJsonPath('checked_in_now', false)
            ->assertJsonPath('validator', $firstValidator->name)
            ->assertJsonPath('checked_in_at', $first->json('checked_in_at'));
        $this->assertDatabaseHas('capodanno_guests', ['id' => $id, 'issued_by' => $issuer->id, 'checked_in_by' => $firstValidator->id]);
    }
}
