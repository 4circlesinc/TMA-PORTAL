<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\FileItem;
use App\Models\Folder;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Files\FolderTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An applicant's application and CIP numbers are every one of their
 * documents' tags: the Files page shows them, and every search box that
 * lists files (the Files page, the global search, Save to folder) finds the
 * applicant's folder and each file in it by either number, however deep.
 */
class FileNumberTagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type, string $email): User
    {
        $user = User::factory()->create(['email' => $email, 'status' => 'approved', 'account_type' => $type]);
        $user->forceFill([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ])->save();

        return $user;
    }

    private function folder(string $name, ?Folder $parent, User $owner, string $type = Folder::TYPE_USER, ?int $clientId = null): Folder
    {
        return Folder::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'parent_id' => $parent?->id,
            'folder_type' => $type,
            'client_id' => $clientId,
            'owner_id' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    /** @return array{0: Folder, 1: Folder, 2: CipApplication, 3: FileItem} root, client folder, application, a file two levels in */
    private function filedWithAnExtraFile(User $admin): array
    {
        $root = $this->folder('TMA CIP Applications Portal', null, $admin, Folder::TYPE_ORGANIZATION);
        $firmFolder = $this->folder('Galaxy', $root, $admin);
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'folder_id' => $firmFolder->id, 'active' => true]);

        $client = Client::create([
            'uid' => 'chen-wei-'.Str::random(4), 'name' => 'Chen Wei',
            'created_by' => $admin->id, 'data' => [],
        ]);
        $clientFolder = $this->folder('Chen Wei', $firmFolder, $admin, Folder::TYPE_CLIENT, $client->id);

        $application = Applications::create($provider, $admin, ['client_id' => $client->id]);
        $application->forceFill(['cip_number' => '10T1G12661P'])->save();

        // Made by hand inside the applicant's folder, the way an extra upload lands.
        $extra = FolderTree::create($admin, 'Additional files', $clientFolder);
        $file = FileItem::create([
            'uuid' => (string) Str::uuid(), 'folder_id' => $extra->id, 'name' => 'Bank letter.pdf',
            'extension' => 'pdf', 'mime_type' => 'application/pdf', 'size' => 5, 'disk' => 'local',
            'storage_path' => 'vault/bank.pdf', 'owner_id' => $admin->id, 'uploaded_by' => $admin->id,
        ]);

        return [$root, $clientFolder, $application->fresh(), $file];
    }

    public function test_a_folder_made_inside_an_applicants_folder_carries_their_link(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [, $clientFolder, , $file] = $this->filedWithAnExtraFile($admin);

        $this->assertSame($clientFolder->client_id, $file->folder->client_id);
    }

    public function test_the_cip_number_finds_the_applicants_folder_and_every_file_in_it(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [, $clientFolder, $application, $file] = $this->filedWithAnExtraFile($admin);

        $folders = $this->actingAs($admin)
            ->getJson('/portal/files/?section=all&only=folders&search=10t1g12661')->assertOk()->json('folders');
        $this->assertContains($clientFolder->uuid, array_column($folders, 'id'));

        $files = $this->actingAs($admin)
            ->getJson('/portal/files/?section=all&only=files&search=10T1G12661P')->assertOk()->json('files');
        $hit = collect($files)->firstWhere('id', $file->uuid);
        $this->assertNotNull($hit, 'a file two folders down is found by the number');
        $this->assertSame([$application->internal_number, '10T1G12661P'], $hit['tags']);
    }

    public function test_the_application_number_finds_them_too(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [, , $application, $file] = $this->filedWithAnExtraFile($admin);

        $files = $this->actingAs($admin)
            ->getJson('/portal/files/?section=all&only=files&search='.urlencode($application->internal_number))
            ->assertOk()->json('files');

        $this->assertContains($file->uuid, array_column($files, 'id'));
    }

    public function test_a_number_search_never_shows_what_the_reader_cannot_open(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        $stranger = $this->user(Role::CLIENT, 'stranger@other-firm.test');
        $this->filedWithAnExtraFile($admin);

        $res = $this->actingAs($stranger)->getJson('/portal/files/?section=all&search=10T1G12661P')->assertOk();

        $this->assertSame([], $res->json('folders'));
        $this->assertSame([], $res->json('files'));
    }

    public function test_pickers_open_on_the_applications_library(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [$root] = $this->filedWithAnExtraFile($admin);

        $this->actingAs($admin)
            ->getJson('/portal/files/?section=all&only=folders&start=cip')
            ->assertOk()
            ->assertJsonPath('folder.id', $root->uuid);
    }

    public function test_the_applicants_name_finds_their_folder_but_not_every_file(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [, $clientFolder, , $file] = $this->filedWithAnExtraFile($admin);

        $res = $this->actingAs($admin)->getJson('/portal/files/?section=all&search=chen%20wei')->assertOk();

        $this->assertContains($clientFolder->uuid, array_column($res->json('folders'), 'id'), 'the folder sits three levels down');
        $this->assertNotContains($file->uuid, array_column($res->json('files'), 'id'), 'a name is not a tag');
    }

    public function test_a_dependants_name_finds_the_family_folder(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [, $clientFolder, $application] = $this->filedWithAnExtraFile($admin);
        \App\Models\CipPerson::create([
            'application_id' => $application->id, 'role' => \App\Models\CipPerson::ROLE_DEPENDENT,
            'first_name' => 'Mei', 'last_name' => 'Lin',
        ]);

        $folders = $this->actingAs($admin)->getJson('/portal/files/?section=all&only=folders&search=mei%20lin')->assertOk()->json('folders');

        $this->assertContains($clientFolder->uuid, array_column($folders, 'id'));
    }

    public function test_a_name_search_never_shows_another_firms_applicant(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        $stranger = $this->user(Role::CLIENT, 'stranger@other-firm.test');
        $this->filedWithAnExtraFile($admin);

        $this->actingAs($stranger)->getJson('/portal/files/?section=all&search=chen')->assertOk()->assertJsonPath('folders', []);
    }

    public function test_a_short_search_is_still_a_name_search(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'admin@example.com');
        [, , , $file] = $this->filedWithAnExtraFile($admin);

        $files = $this->actingAs($admin)->getJson('/portal/files/?section=all&only=files&search=10T')->assertOk()->json('files');

        $this->assertNotContains($file->uuid, array_column($files, 'id'));
    }
}
