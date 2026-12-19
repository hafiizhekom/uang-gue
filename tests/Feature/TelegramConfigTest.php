<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_telegram_status_and_unlink_require_authentication(): void
    {
        $this->getJson('/api/telegram/status')->assertStatus(401);
        $this->deleteJson('/api/telegram/unlink')->assertStatus(401);
    }

    public function test_status_returns_unlinked_when_telegram_id_is_null(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/telegram/status')
            ->assertOk()
            ->assertExactJson([
                'linked' => false,
                'active_project' => null,
            ]);
    }

    public function test_status_returns_linked_with_active_project_and_hides_telegram_id(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create(['name' => 'Dompet Utama', 'created_by' => $user->id]);
        $user->projects()->attach($project->id, ['role' => 'owner']);
        $user->forceFill([
            'telegram_id' => 987654321,
            'telegram_active_project_id' => $project->id,
        ])->save();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/telegram/status')
            ->assertOk()
            ->assertExactJson([
                'linked' => true,
                'active_project' => [
                    'id' => $project->id,
                    'name' => 'Dompet Utama',
                ],
            ]);

        $response->assertJsonMissingPath('telegram_id');
    }

    public function test_status_returns_null_active_project_when_telegram_active_project_no_longer_belongs_to_user(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherProject = Project::factory()->create(['created_by' => $otherUser->id]);

        $user->forceFill([
            'telegram_id' => 112233445,
            'telegram_active_project_id' => $otherProject->id,
        ])->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/telegram/status')
            ->assertOk()
            ->assertExactJson([
                'linked' => true,
                'active_project' => null,
            ]);
    }

    public function test_telegram_endpoints_succeed_without_project_header(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/telegram/status')->assertOk();

        $this->postJson('/api/telegram/link-token')
            ->assertOk()
            ->assertJsonStructure(['url', 'expires_in'])
            ->assertJsonPath('expires_in', 600);

        $this->deleteJson('/api/telegram/unlink')->assertOk();
    }

    public function test_unlink_clears_telegram_fields_and_is_idempotent(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $user->id]);
        $user->projects()->attach($project->id, ['role' => 'owner']);
        $user->forceFill([
            'telegram_id' => 556677889,
            'telegram_active_project_id' => $project->id,
        ])->save();

        Sanctum::actingAs($user);

        $this->deleteJson('/api/telegram/unlink')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'linked' => false,
                'message' => 'Akun Telegram berhasil diputuskan.',
            ]);

        $user->refresh();
        $this->assertNull($user->telegram_id);
        $this->assertNull($user->telegram_active_project_id);

        $this->deleteJson('/api/telegram/unlink')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'linked' => false,
            ]);

        $this->getJson('/api/telegram/status')
            ->assertOk()
            ->assertExactJson([
                'linked' => false,
                'active_project' => null,
            ]);
    }
}
