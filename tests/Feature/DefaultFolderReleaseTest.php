<?php

namespace Tests\Feature;

use App\Models\Folder;
use App\Models\User;
use App\Support\Access\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** An administrator can take a folder off the default folders, and put it back. */
class DefaultFolderReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'admin@example.com', 'status' => 'approved', 'account_type' => Role::ADMINISTRATOR]);
        $user->forceFill(['email_verified_at' => now(), 'profile_completed_at' => now(), 'onboarding_completed_at' => now()])->save();

        return $user;
    }

    private function folder(User $admin, string $name, string $type): Folder
    {
        return Folder::create([
            'uuid' => (string) Str::uuid(), 'name' => $name, 'folder_type' => $type,
            'owner_id' => $admin->id, 'created_by' => $admin->id,
            'org_wide' => true, 'audience' => 'all_staff', 'audience_role' => 'viewer',
        ]);
    }

    private function defaults(User $admin): array
    {
        $groups = $this->actingAs($admin)->getJson('/portal/files/shortcuts')->assertOk()->json('groups');

        return collect(array_merge($groups['organization'], $groups['libraries']))->pluck('name')->all();
    }

    public function test_a_default_folder_can_be_unselected_and_selected_again(): void
    {
        $admin = $this->admin();
        $policies = $this->folder($admin, 'Policies', Folder::TYPE_ORGANIZATION);
        $library = $this->folder($admin, 'Archive Library', Folder::TYPE_ROOT);
        $this->assertContains('Policies', $this->defaults($admin));
        $this->assertContains('Archive Library', $this->defaults($admin));

        $this->actingAs($admin)->postJson('/portal/file-library/release-folder', ['folder' => $policies->uuid])->assertOk();
        $this->actingAs($admin)->postJson('/portal/file-library/release-folder', ['folder' => $library->uuid])->assertOk();

        $this->assertNotContains('Policies', $this->defaults($admin));
        $this->assertNotContains('Archive Library', $this->defaults($admin));
        $this->assertSame(Folder::TYPE_ROOT, $library->fresh()->folder_type, 'a library keeps its type');
        $this->assertFalse($policies->fresh()->trashed(), 'and nothing is deleted');

        $this->actingAs($admin)->postJson('/portal/file-library/adopt-folder', ['folder' => $policies->uuid])->assertOk();
        $this->actingAs($admin)->postJson('/portal/file-library/adopt-folder', ['folder' => $library->uuid])->assertOk();

        $this->assertContains('Policies', $this->defaults($admin));
        $this->assertContains('Archive Library', $this->defaults($admin));
    }

    public function test_a_folder_inside_another_is_not_a_default_to_remove(): void
    {
        $admin = $this->admin();
        $parent = $this->folder($admin, 'Policies', Folder::TYPE_ORGANIZATION);
        $child = Folder::create([
            'uuid' => (string) Str::uuid(), 'name' => 'HR', 'folder_type' => Folder::TYPE_USER,
            'parent_id' => $parent->id, 'owner_id' => $admin->id, 'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->postJson('/portal/file-library/release-folder', ['folder' => $child->uuid])->assertStatus(422);
    }
}
