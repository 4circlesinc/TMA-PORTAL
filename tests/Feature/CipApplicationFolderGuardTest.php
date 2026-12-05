<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\FileItem;
use App\Models\Folder;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Tree;
use App\Support\Files\FolderTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An application's own folders cannot be deleted from the File Library, by
 * anyone; one already in the recycle bin comes back, documents and all, the
 * next time the application is provisioned.
 */
class CipApplicationFolderGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'admin@example.com', 'status' => 'approved', 'account_type' => Role::ADMINISTRATOR]);
        $user->forceFill(['email_verified_at' => now(), 'profile_completed_at' => now(), 'onboarding_completed_at' => now()])->save();

        return $user;
    }

    private function application(User $admin): CipApplication
    {
        $library = Folder::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Citizenship Applications',
            'folder_type' => Folder::TYPE_ORGANIZATION, 'owner_id' => $admin->id, 'created_by' => $admin->id,
        ]);
        $firmFolder = Folder::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Galaxy', 'parent_id' => $library->id,
            'folder_type' => Folder::TYPE_USER, 'owner_id' => $admin->id, 'created_by' => $admin->id,
        ]);
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy']);
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'company_id' => $company->id, 'folder_id' => $firmFolder->id, 'active' => true]);

        $application = Applications::create($provider, $admin);
        CipPerson::create(['application_id' => $application->id, 'role' => CipPerson::ROLE_MAIN_APPLICANT, 'first_name' => 'CHEN', 'last_name' => 'WEI']);
        Tree::provision($application->fresh(['people', 'provider']), $admin);

        return $application->fresh(['client']);
    }

    public function test_nobody_deletes_the_applicants_folder(): void
    {
        $admin = $this->admin();
        $root = Folder::find($this->application($admin)->folder_id);

        $this->actingAs($admin)->deleteJson('/portal/files/folders/'.$root->uuid)->assertForbidden();

        $this->assertFalse($root->fresh()->trashed());
    }

    public function test_nor_a_standard_drawer_nor_in_a_bulk_delete(): void
    {
        $admin = $this->admin();
        $application = $this->application($admin);
        $drawer = Folder::where('parent_id', $application->folder_id)->where('name', Tree::ADDITIONAL)->firstOrFail();

        $this->actingAs($admin)->deleteJson('/portal/files/folders/'.$drawer->uuid)->assertForbidden();
        $this->actingAs($admin)->postJson('/portal/files/bulk', [
            'action' => 'delete', 'items' => [['type' => 'folder', 'id' => $drawer->uuid]],
        ])->assertOk();

        $this->assertFalse($drawer->fresh()->trashed());
    }

    public function test_a_folder_made_by_hand_inside_can_still_go(): void
    {
        $admin = $this->admin();
        $root = Folder::find($this->application($admin)->folder_id);
        $mine = FolderTree::create($admin, 'Scratch', $root);

        $this->actingAs($admin)->deleteJson('/portal/files/folders/'.$mine->uuid)->assertOk();

        $this->assertTrue($mine->fresh()->trashed());
    }

    public function test_a_binned_application_folder_comes_back_with_its_documents(): void
    {
        $admin = $this->admin();
        $application = $this->application($admin);
        $root = Folder::find($application->folder_id);
        $file = FileItem::create([
            'uuid' => (string) Str::uuid(), 'folder_id' => $root->id, 'name' => 'Passport.pdf', 'extension' => 'pdf',
            'mime_type' => 'application/pdf', 'size' => 5, 'disk' => 'local', 'storage_path' => 'vault/p.pdf',
            'owner_id' => $admin->id, 'uploaded_by' => $admin->id,
        ]);
        // How it was lost before the guard: the whole tree went to the bin.
        FolderTree::softDeleteTree($root, $admin->id);
        $this->assertTrue($root->fresh()->trashed());

        Tree::provision($application->fresh(['people', 'provider', 'client']), $admin);

        $this->assertFalse($root->fresh()->trashed(), 'the same folder is back, not a new empty one');
        $this->assertSame($root->id, $application->fresh()->folder_id);
        $this->assertFalse(FileItem::withTrashed()->find($file->id)->trashed(), 'and its documents with it');
    }

    public function test_the_folder_is_named_for_the_applicant_never_the_file_number(): void
    {
        $admin = $this->admin();
        $application = $this->application($admin);
        $root = Folder::find($application->folder_id);
        // The client already carries the person's name; the folder was left numbered.
        $root->forceFill(['name' => 'Application GAL26-00001'])->save();

        Tree::provision($application->fresh(['people', 'provider', 'client']), $admin);

        $this->assertSame('CHEN WEI', $root->fresh()->name);
    }

    public function test_an_old_file_number_is_not_a_name_either(): void
    {
        $admin = $this->admin();
        $application = $this->application($admin);
        $application->client->forceFill(['name' => 'Application OLD25-00042'])->save();

        Tree::provision($application->fresh(['people', 'provider', 'client']), $admin);

        $this->assertSame('CHEN WEI', $application->client->fresh()->name);
        $this->assertSame('CHEN WEI', Folder::find($application->folder_id)->name);
    }
}
