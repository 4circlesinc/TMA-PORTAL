<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Branding;
use App\Support\DashboardBanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Settings → Branding → Default Background Photos: up to ten photos an
 * administrator picks, which every account's Dashboard then shows.
 */
class DashboardBannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake(Branding::disk());
    }

    private function user(string $type = 'Administrator', string $email = 'admin@example.com'): User
    {
        return User::factory()->create([
            'email' => $email,
            'status' => 'approved',
            'account_type' => $type,
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ]);
    }

    private function upload(User $as, ?UploadedFile $file = null): TestResponse
    {
        return $this->actingAs($as)->post('/admin/dashboard-banner', [
            'image' => $file ?? UploadedFile::fake()->image('bay.jpg', 1600, 600),
        ], ['Accept' => 'application/json']);
    }

    public function test_it_starts_with_no_photos(): void
    {
        $this->actingAs($this->user())->getJson('/admin/dashboard-banner')
            ->assertOk()
            ->assertJsonPath('images', [])
            ->assertJsonPath('max', 10);
    }

    public function test_an_administrator_adds_a_photo_everyone_can_see(): void
    {
        $admin = $this->user();
        $this->upload($admin)->assertOk()->assertJsonCount(1, 'images');

        $image = DashboardBanner::images()[0];
        Storage::disk(Branding::disk())->assertExists(DashboardBanner::DIRECTORY.'/'.$image['id']);

        $reader = $this->user('Client', 'client@example.com');
        $this->actingAs($reader)->getJson('/admin/dashboard-banner')->assertJsonPath('images.0.url', $image['url']);
        $this->actingAs($reader)->get($image['url'])->assertOk();
    }

    public function test_the_banner_holds_ten_photos_at_most(): void
    {
        $admin = $this->user();
        foreach (range(1, 10) as $n) {
            $this->upload($admin)->assertOk()->assertJsonCount($n, 'images');
        }

        $this->upload($admin)->assertStatus(422)->assertJsonValidationErrors('image');
        $this->assertCount(10, DashboardBanner::images());
    }

    public function test_removing_a_photo_deletes_its_file(): void
    {
        $admin = $this->user();
        $this->upload($admin);
        $image = DashboardBanner::images()[0];

        $this->actingAs($admin)->deleteJson('/admin/dashboard-banner/'.$image['id'])
            ->assertOk()
            ->assertJsonPath('images', []);
        Storage::disk(Branding::disk())->assertMissing(DashboardBanner::DIRECTORY.'/'.$image['id']);
    }

    public function test_the_photos_can_be_put_in_a_new_order(): void
    {
        $admin = $this->user();
        $this->upload($admin);
        $this->upload($admin);
        [$first, $second] = array_column(DashboardBanner::images(), 'id');

        $this->actingAs($admin)->putJson('/admin/dashboard-banner/order', ['ids' => [$second, $first]])
            ->assertOk()
            ->assertJsonPath('images.0.id', $second)
            ->assertJsonPath('images.1.id', $first);

        // A list that is not the same photos changes nothing.
        $this->actingAs($admin)->putJson('/admin/dashboard-banner/order', ['ids' => [$first]])->assertOk();
        $this->assertSame([$second, $first], array_column(DashboardBanner::images(), 'id'));

        $officer = $this->user('Reviewing Officer', 'officer@example.com');
        $this->actingAs($officer)->putJson('/admin/dashboard-banner/order', ['ids' => [$first, $second]])->assertForbidden();
    }

    public function test_only_administrators_change_the_banner(): void
    {
        $admin = $this->user();
        $this->upload($admin);
        $image = DashboardBanner::images()[0];

        $officer = $this->user('Reviewing Officer', 'officer@example.com');
        $this->upload($officer)->assertForbidden();
        $this->actingAs($officer)->deleteJson('/admin/dashboard-banner/'.$image['id'])->assertForbidden();
        $this->assertCount(1, DashboardBanner::images());
    }

    public function test_it_takes_photos_only(): void
    {
        $admin = $this->user();
        $this->upload($admin, UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'))
            ->assertStatus(422)->assertJsonValidationErrors('image');
        $this->upload($admin, UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))
            ->assertStatus(422);
    }

    public function test_a_user_sees_every_default_photo_until_they_pick(): void
    {
        $admin = $this->user();
        $this->upload($admin);
        $this->upload($admin);
        $firm = array_column(DashboardBanner::images(), 'id');
        $member = $this->user('Client', 'client@example.com');

        $this->actingAs($member)->getJson('/me/backgrounds')
            ->assertOk()
            ->assertJsonPath('chosen', [])
            ->assertJsonCount(2, 'active');

        $this->actingAs($member)->putJson('/me/backgrounds', ['ids' => [$firm[1]]])
            ->assertOk()
            ->assertJsonPath('chosen', [$firm[1]])
            ->assertJsonCount(1, 'active')
            ->assertJsonPath('active.0.id', $firm[1]);

        // Clearing the pick goes back to all of them.
        $this->actingAs($member)->putJson('/me/backgrounds', ['ids' => []])->assertJsonCount(2, 'active');
    }

    public function test_a_pick_holds_only_the_firms_photos(): void
    {
        $admin = $this->user();
        $this->upload($admin);
        [$photo] = array_column(DashboardBanner::images(), 'id');
        $member = $this->user('Client', 'client@example.com');

        $this->actingAs($member)->putJson('/me/backgrounds', ['ids' => [$photo, 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa.jpg']])
            ->assertOk()
            ->assertJsonPath('chosen', [$photo]);

        // A photo the administrator removes drops out of everyone's pick.
        $this->actingAs($admin)->deleteJson('/admin/dashboard-banner/'.$photo)->assertOk();
        $this->actingAs($member)->getJson('/me/backgrounds')->assertJsonPath('active', []);
        $this->actingAs($member)->get('/media/dashboard-banner/'.$photo)->assertNotFound();
    }

    public function test_users_cannot_upload_their_own(): void
    {
        $member = $this->user('Client', 'client@example.com');
        $this->actingAs($member)->post('/me/backgrounds', [
            'image' => UploadedFile::fake()->image('mine.jpg', 1600, 600),
        ], ['Accept' => 'application/json'])->assertStatus(405);
    }

    public function test_administrators_set_the_firms_default_lightness(): void
    {
        $member = $this->user('Client', 'client@example.com');
        $this->actingAs($member)->getJson('/me/backgrounds')->assertJsonPath('wash', DashboardBanner::WASH_DEFAULT);

        $this->actingAs($member)->putJson('/admin/dashboard-banner/wash', ['wash' => 20])->assertForbidden();
        $this->actingAs($this->user())->putJson('/admin/dashboard-banner/wash', ['wash' => 20])->assertOk()->assertJsonPath('wash', 20);
        $this->actingAs($this->user('Administrator', 'admin2@example.com'))->putJson('/admin/dashboard-banner/wash', ['wash' => 95])->assertStatus(422);

        $this->actingAs($member)->getJson('/me/backgrounds')->assertJsonPath('wash', 20);
    }

    public function test_a_photo_switched_off_is_kept_but_shown_to_nobody(): void
    {
        $admin = $this->user();
        $this->upload($admin);
        $this->upload($admin);
        [$first, $second] = array_column(DashboardBanner::images(), 'id');
        $member = $this->user('Client', 'client@example.com');

        $this->actingAs($member)->putJson('/admin/dashboard-banner/'.$first.'/enabled', ['enabled' => false])->assertForbidden();
        $this->actingAs($admin)->putJson('/admin/dashboard-banner/'.$first.'/enabled', ['enabled' => false])
            ->assertOk()
            ->assertJsonCount(2, 'images')
            ->assertJsonPath('images.0.enabled', false);

        $this->actingAs($member)->getJson('/me/backgrounds')
            ->assertJsonCount(1, 'firm')
            ->assertJsonPath('active.0.id', $second);
        $this->actingAs($member)->get('/media/dashboard-banner/'.$first)->assertNotFound();

        $this->actingAs($admin)->putJson('/admin/dashboard-banner/'.$first.'/enabled', ['enabled' => true])->assertOk();
        $this->actingAs($member)->getJson('/me/backgrounds')->assertJsonCount(2, 'firm');
    }

    public function test_a_made_up_name_is_not_served(): void
    {
        $user = $this->user();
        $this->actingAs($user)->get('/media/dashboard-banner/..%2F..%2F.env')->assertNotFound();
        $this->actingAs($user)->get('/media/dashboard-banner/not-a-photo.jpg')->assertNotFound();
    }
}
