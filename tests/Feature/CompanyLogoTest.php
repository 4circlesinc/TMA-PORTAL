<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Companies\LogoFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Service provider logos: upload, find on the firm's website, remove. */
class CompanyLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.avatar_disk' => 'local']);
    }

    protected function tearDown(): void
    {
        LogoFinder::$resolver = null;
        parent::tearDown();
    }

    private function user(string $type): User
    {
        return User::factory()->create([
            'status' => 'approved', 'account_type' => $type,
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'onboarding_completed_at' => now(),
        ]);
    }

    private function png(int $w = 200, int $h = 80): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 10, 120, 200));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function upload(User $actor, string $uid)
    {
        return $this->actingAs($actor)->post(
            '/portal/companies/'.$uid.'/logo',
            ['logo' => UploadedFile::fake()->createWithContent('logo.png', $this->png())],
            ['Accept' => 'application/json'],
        );
    }

    public function test_staff_upload_a_logo_fitted_whole_on_white_and_can_remove_it(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id]);

        $url = $this->upload($staff, 'galaxy')->assertOk()->json('logoUrl');

        $this->assertMatchesRegularExpression('#^/media/avatars/[a-f0-9-]{36}\.jpg$#', $url);
        $this->assertSame($url, $company->fresh()->logo_url);
        $path = substr($url, strlen('/media/'));
        Storage::disk('local')->assertExists($path);

        // A wide logo is not cropped: the square's corner is the white margin.
        $stored = imagecreatefromstring(Storage::disk('local')->get($path));
        $corner = imagecolorsforindex($stored, imagecolorat($stored, 2, 2));
        $this->assertGreaterThan(240, $corner['red']);

        $this->actingAs($staff)->deleteJson('/portal/companies/galaxy/logo')->assertOk()->assertJsonPath('logoUrl', null);
        $this->assertNull($company->fresh()->logo_url);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_provider_admin_may_change_only_their_own_firms_logo(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $mine = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id]);
        Company::create(['uid' => 'nebula', 'name' => 'Nebula', 'created_by' => $staff->id]);
        $admin = $this->user(Role::SERVICE_PROVIDER_ADMIN);
        CompanyMember::create([
            'company_id' => $mine->id, 'user_id' => $admin->id, 'name' => $admin->name,
            'email' => $admin->email, 'role' => 'admin', 'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        $this->upload($admin, 'galaxy')->assertOk();
        $this->assertContains($this->upload($admin, 'nebula')->status(), [403, 404]);
    }

    public function test_the_logo_is_found_on_the_firms_own_website(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $company = Company::create([
            'uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id, 'website' => 'galaxy.example.com',
        ]);

        LogoFinder::$resolver = fn () => ['93.184.216.34'];
        Http::fake([
            'https://galaxy.example.com' => Http::response(
                '<html><head><link rel="apple-touch-icon" sizes="180x180" href="/touch.png"></head></html>',
                200, ['Content-Type' => 'text/html'],
            ),
            'https://galaxy.example.com/touch.png' => Http::response($this->png(180, 180), 200, ['Content-Type' => 'image/png']),
            '*' => Http::response('', 404),
        ]);

        $this->actingAs($staff)->postJson('/portal/companies/galaxy/logo/find')->assertOk();
        $this->assertNotNull($company->fresh()->logo_url);
    }

    public function test_finding_needs_a_website_or_a_company_email_domain(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id, 'email' => 'someone@gmail.com']);

        $this->actingAs($staff)->postJson('/portal/companies/galaxy/logo/find')->assertStatus(422);

        // A company email on its own domain counts as the website.
        $company->forceFill(['email' => 'info@galaxy-advisory.com'])->save();
        $this->assertSame('https://galaxy-advisory.com', LogoFinder::siteFor($company->fresh()));
    }

    public function test_private_and_local_addresses_are_never_fetched(): void
    {
        foreach ([
            'http://127.0.0.1/', 'http://10.0.0.5/x.png', 'http://169.254.169.254/latest',
            'http://192.168.1.1', 'file:///etc/passwd', 'ftp://example.com',
        ] as $url) {
            $this->assertFalse(LogoFinder::isPublicUrl($url), $url);
        }

        // A name that resolves to a private address is refused too.
        LogoFinder::$resolver = fn () => ['10.1.2.3'];
        $this->assertFalse(LogoFinder::isPublicUrl('https://intranet.example.com/'));
    }
}
