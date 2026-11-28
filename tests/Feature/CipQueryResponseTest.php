<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Status;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The query loop: Pending Review -> Query Received -> QR Submitted ->
 * Pending Review, and round again, with every round kept in the history.
 */
class CipQueryResponseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type, string $email = 'ada@example.com'): User
    {
        $user = User::create(['name' => 'Ada Admin', 'email' => $email, 'password' => bcrypt('password12345')]);
        $user->forceFill([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'onboarding_completed_at' => now(), 'status' => 'approved', 'account_type' => $type,
        ])->save();

        return $user;
    }

    private function pending(User $staff): CipApplication
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id]);
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'company_id' => $company->id]);
        $application = Applications::create($provider, $staff);
        CipPerson::create([
            'application_id' => $application->id, 'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Chen', 'last_name' => 'Wei',
        ]);
        $application->forceFill([
            'status' => Status::PENDING_REVIEW, 'cip_number' => '10T1G12661P',
            'submitted_at' => '2026-08-01', 'locked_at' => now(),
        ])->save();

        return $application->refresh();
    }

    private function verb(User $actor, CipApplication $application, string $verb, array $body)
    {
        return $this->actingAs($actor)->postJson('/portal/cip/applications/'.$application->uuid.'/'.$verb, $body);
    }

    public function test_the_query_loop_runs_round_twice_and_keeps_every_round(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->pending($officer);

        // Round one.
        $this->verb($officer, $application, 'query', ['queryReceivedAt' => '2026-08-18'])
            ->assertOk()->assertJsonPath('application.statusLabel', 'Query Received');
        $this->verb($officer, $application, 'qr-submitted', ['qrSubmittedAt' => '2026-08-25'])
            ->assertOk()
            ->assertJsonPath('application.status', Status::QR_SUBMITTED)
            ->assertJsonPath('application.statusLabel', 'QR Submitted')
            ->assertJsonPath('application.qrSubmittedAt', '2026-08-25');

        // Back to Pending Review through the ordinary picker.
        $this->verb($officer, $application, 'status', ['status' => Status::PENDING_REVIEW])->assertOk();
        $this->assertSame(Status::PENDING_REVIEW, $application->refresh()->status);

        // Round two: another query is still possible after a response.
        $this->verb($officer, $application, 'query', ['queryReceivedAt' => '2026-09-02'])->assertOk();
        $this->verb($officer, $application, 'qr-submitted', ['qrSubmittedAt' => '2026-09-09'])->assertOk();

        $application->refresh();
        $this->assertSame(Status::QR_SUBMITTED, $application->status);
        $this->assertSame('2026-09-09', $application->qr_submitted_at->toDateString());
        $this->assertNotNull($application->locked_at, 'the package stays locked while the Unit has it');

        // Both rounds are in the history.
        $this->assertSame(2, CipEvent::where('application_id', $application->id)->where('action', CipEvent::ACTION_QUERY_RECEIVED)->count());
        $responses = CipEvent::where('application_id', $application->id)->where('action', CipEvent::ACTION_QR_SUBMITTED)
            ->orderBy('id')->get()->map(fn ($e) => $e->meta['qrSubmittedAt'])->all();
        $this->assertSame(['2026-08-25', '2026-09-09'], $responses);
    }

    public function test_qr_submitted_needs_a_query_first_and_its_date(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->pending($officer);

        $this->verb($officer, $application, 'qr-submitted', ['qrSubmittedAt' => '2026-08-25'])->assertStatus(422);
        $this->assertSame(Status::PENDING_REVIEW, $application->refresh()->status);

        $this->verb($officer, $application, 'query', ['queryReceivedAt' => '2026-08-18'])->assertOk();
        $this->verb($officer, $application, 'qr-submitted', [])->assertStatus(422)->assertJsonValidationErrors('qrSubmittedAt');
    }

    public function test_an_officer_cannot_skip_the_date_through_the_bare_status_route(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->pending($officer);
        $this->verb($officer, $application, 'query', ['queryReceivedAt' => '2026-08-18'])->assertOk();

        $this->verb($officer, $application, 'status', ['status' => Status::QR_SUBMITTED])->assertStatus(422);
        $this->assertSame(Status::NON_COMPLIANT, $application->refresh()->status);
    }
}
