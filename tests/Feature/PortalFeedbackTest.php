<?php

namespace Tests\Feature;

use App\Models\PortalFeedback;
use App\Models\User;
use App\Support\Access\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Send feedback, and its review by administrators. */
class PortalFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.avatar_disk' => 'local']);
    }

    private function user(string $type): User
    {
        return User::factory()->create([
            'status' => 'approved', 'account_type' => $type,
            'email_verified_at' => now(), 'profile_completed_at' => now(), 'onboarding_completed_at' => now(),
        ]);
    }

    private function send(User $from, array $body = [])
    {
        return $this->actingAs($from)->post('/portal/feedback', $body + [
            'category' => 'bug', 'subject' => 'Upload button does nothing',
            'description' => 'On the Documents tab the Upload button does not open the picker.',
            'pageUrl' => '/citizenship-applications',
        ], ['Accept' => 'application/json']);
    }

    public function test_anyone_signed_in_can_send_feedback_with_a_screenshot(): void
    {
        $client = $this->user(Role::CLIENT);

        $this->send($client, ['attachment' => UploadedFile::fake()->image('screen.png')])
            ->assertCreated()
            ->assertJsonPath('feedback.status', 'new')
            ->assertJsonPath('feedback.categoryLabel', 'Bug Report')
            ->assertJsonPath('feedback.notes', null);

        $feedback = PortalFeedback::firstOrFail();
        $this->assertSame($client->id, $feedback->user_id);
        Storage::disk('local')->assertExists($feedback->attachment_path);

        // The sender can open their own attachment.
        $this->actingAs($client)->get('/portal/feedback/'.$feedback->uuid.'/attachment')->assertOk();
    }

    public function test_feedback_needs_a_category_subject_and_description(): void
    {
        $this->send($this->user(Role::REVIEWING_OFFICER), ['category' => 'praise', 'subject' => '', 'description' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category', 'subject', 'description']);
    }

    public function test_administrators_review_categorise_and_note_feedback(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $this->send($this->user(Role::CLIENT))->assertCreated();
        $this->send($this->user(Role::CLIENT), ['category' => 'feature', 'subject' => 'Dark mode'])->assertCreated();
        $feedback = PortalFeedback::where('category', 'bug')->firstOrFail();

        $list = $this->actingAs($admin)->getJson('/portal/feedback')->assertOk()->json();
        $this->assertCount(2, $list['feedback']);
        $this->assertNotNull($list['feedback'][0]['from']['name'], 'who sent it');
        $this->assertNotNull($list['feedback'][0]['submittedAt'], 'when');

        $this->actingAs($admin)->patchJson('/portal/feedback/'.$feedback->uuid, [
            'status' => 'in_progress', 'category' => 'improvement', 'notes' => 'Reproduced on Safari.',
        ])->assertOk()
            ->assertJsonPath('feedback.statusLabel', 'In Progress')
            ->assertJsonPath('feedback.categoryLabel', 'Improvement Request')
            ->assertJsonPath('feedback.notes', 'Reproduced on Safari.')
            ->assertJsonPath('feedback.reviewedBy', $admin->name);

        $this->actingAs($admin)->getJson('/portal/feedback?status=in_progress')->assertOk()->assertJsonCount(1, 'feedback');
    }

    public function test_only_administrators_see_the_review_list_and_others_attachments(): void
    {
        $sender = $this->user(Role::CLIENT);
        $this->send($sender, ['attachment' => UploadedFile::fake()->image('screen.png')])->assertCreated();
        $feedback = PortalFeedback::firstOrFail();
        $other = $this->user(Role::REVIEWING_OFFICER);

        $this->actingAs($other)->getJson('/portal/feedback')->assertForbidden();
        $this->actingAs($other)->patchJson('/portal/feedback/'.$feedback->uuid, ['status' => 'completed'])->assertForbidden();
        $this->actingAs($other)->get('/portal/feedback/'.$feedback->uuid.'/attachment')->assertNotFound();
        $this->assertSame('new', $feedback->fresh()->status);
    }
}
