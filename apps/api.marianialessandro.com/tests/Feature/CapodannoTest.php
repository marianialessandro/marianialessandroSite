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
        $this->assertDatabaseHas('capodanno_guests', ['name' => 'Mario Rossi', 'surname' => 'Rossi', 'phone' => '3334445566', 'added_by' => $operator->id, 'ticket_code' => null]);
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
    public function test_revocation_disables_the_qr_and_deletion_keeps_guest_history(): void
    {
        $issuer = $this->operator();
        $operator = $this->operator();
        $this->actingAs($issuer, 'web')->postJson('/api/capodanno/guests', ['name' => 'Mario Rossi', 'phone' => '3334445566'])->assertCreated();
        $id = $this->getJson('/api/capodanno/guests')->json('guests.0.id');
        $this->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertOk();
        $ticket = ['code' => $this->getJson('/api/capodanno/guests')->json('guests.0.ticket_code')];

        $this->actingAs($operator, 'web')->postJson('/api/capodanno/tickets/revoke', $ticket)->assertNoContent();
        $this->postJson('/api/capodanno/ticket', $ticket)->assertOk()
            ->assertJsonPath('checked_in_now', false)
            ->assertJsonPath('checked_in_at', null)
            ->assertJsonStructure(['revoked_at']);
        $archivedRevocation = $this->getJson('/api/capodanno/guests')->json('guests.0.revoked_at');
        $this->assertNotNull($archivedRevocation);

        $this->travel(2)->minutes();
        $this->actingAs($issuer, 'web')->postJson('/api/capodanno/tickets/revoke', $ticket)->assertNoContent();
        $this->getJson('/api/capodanno/guests')->assertJsonPath('guests.0.revoked_at', $archivedRevocation);
        $this->deleteJson('/api/capodanno/tickets', $ticket)->assertNoContent();
        $this->getJson('/api/capodanno/ticket?code='.$ticket['code'])->assertNotFound();
        $this->assertDatabaseHas('capodanno_ticket_history', ['guest_id' => $id, 'issued_by' => $issuer->id, 'deleted_by' => $issuer->id, 'revoked_by' => $operator->id]);
        $this->assertDatabaseHas('capodanno_guests', ['id' => $id, 'ticket_code' => null, 'issued_at' => null, 'revoked_at' => null]);

        $this->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertExactJson(['issued' => 1]);
        $replacement = ['code' => $this->getJson('/api/capodanno/guests')->json('guests.0.ticket_code')];
        $this->assertNotSame($ticket['code'], $replacement['code']);
        $this->deleteJson('/api/capodanno/tickets', $ticket)->assertNotFound();
        $this->postJson('/api/capodanno/ticket', $replacement)->assertOk()->assertJsonPath('checked_in_now', true);
        $this->deleteJson('/api/capodanno/tickets', $replacement)->assertNoContent();
        $this->assertDatabaseHas('capodanno_guests', ['id' => $id, 'ticket_code' => null, 'checked_in_at' => null, 'checked_in_by' => null]);
        $this->assertDatabaseHas('capodanno_ticket_history', ['guest_id' => $id, 'checked_in_by' => $issuer->id]);
        $this->assertDatabaseCount('capodanno_ticket_history', 2);
        $this->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertExactJson(['issued' => 1]);
        $newCode = $this->getJson('/api/capodanno/guests')->json('guests.0.ticket_code');
        $this->getJson('/api/capodanno/ticket?code='.$newCode)->assertOk()->assertJsonPath('checked_in_at', null);
    }


    public function test_deleting_a_guest_invalidates_the_qr_and_allows_importing_the_same_guest_again(): void
    {
        $issuer = $this->operator();
        $operator = $this->operator();
        $fields = ['name' => 'Mario Rossi', 'phone' => '3334445566'];
        $this->actingAs($issuer, 'web')->postJson('/api/capodanno/guests', $fields)->assertCreated();
        $id = $this->getJson('/api/capodanno/guests')->json('guests.0.id');
        $this->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertOk();
        $code = $this->getJson('/api/capodanno/guests')->json('guests.0.ticket_code');
        $this->postJson('/api/capodanno/ticket', ['code' => $code])->assertJsonPath('checked_in_now', true);

        $this->actingAs($operator, 'web')->deleteJson('/api/capodanno/guests/'.$id)->assertNoContent();
        $this->actingAs($issuer, 'web')->deleteJson('/api/capodanno/guests/'.$id)->assertNoContent();
        $this->getJson('/api/capodanno/guests')->assertExactJson(['guests' => []]);
        $this->getJson('/api/capodanno/ticket?code='.$code)->assertNotFound();
        $this->postJson('/api/capodanno/ticket', ['code' => $code])->assertNotFound();
        $this->postJson('/api/capodanno/tickets', ['ids' => [$id]])->assertUnprocessable();
        $this->assertSoftDeleted('capodanno_guests', ['id' => $id]);
        $this->assertDatabaseHas('capodanno_guests', ['id' => $id, 'ticket_code' => $code, 'checked_in_by' => $issuer->id, 'deleted_by' => $operator->id, 'identity_key' => null]);

        $csv = UploadedFile::fake()->createWithContent('invitati.csv', "nome,telefono
Mario Rossi,3334445566
");
        $this->withHeader('Accept', 'application/json')->post('/api/capodanno/guests/import', ['csv' => $csv, 'confirm' => '1'])
            ->assertExactJson(['added' => 1, 'duplicates' => 0, 'invalid' => 0]);
        $newGuest = $this->getJson('/api/capodanno/guests')->assertJsonCount(1, 'guests')->json('guests.0');
        $this->assertNotSame($id, $newGuest['id']);
        $this->assertNull($newGuest['ticket_code']);
        $this->assertNull($newGuest['checked_in_at']);
    }
}
