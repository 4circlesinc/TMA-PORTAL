<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PortalFeedback;
use App\Models\User;
use App\Support\Access\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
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

    public function test_a_reply_is_read_on_the_feedback_page_by_the_person_who_sent_it(): void
    {
        Mail::fake();
        $admin = $this->user(Role::ADMINISTRATOR);
        $sender = $this->user(Role::CLIENT);
        $other = $this->user(Role::CLIENT);
        $this->send($sender)->assertCreated();
        $this->send($other, ['subject' => 'Someone else'])->assertCreated();
        $feedback = PortalFeedback::where('user_id', $sender->id)->firstOrFail();

        $this->assertTrue(Notification::query()->where('type', 'feedback.received')->where('user_id', $admin->id)->where('action_url', '/feedback?open='.$feedback->uuid)->exists());
        Mail::assertNothingSent();

        $this->actingAs($admin)->patchJson('/portal/feedback/'.$feedback->uuid, [
            'reply' => 'Reproduced. A fix is in progress.',
            'status' => 'in_progress',
        ])->assertOk()->assertJsonPath('feedback.reply', 'Reproduced. A fix is in progress.');

        $this->actingAs($sender)->getJson('/portal/feedback')->assertOk()
            ->assertJsonCount(1, 'feedback')
            ->assertJsonPath('canManage', false)
            ->assertJsonPath('feedback.0.reply', 'Reproduced. A fix is in progress.')
            ->assertJsonPath('feedback.0.notes', null);

        $this->actingAs($other)->getJson('/portal/feedback')->assertOk()
            ->assertJsonCount(1, 'feedback')
            ->assertJsonPath('feedback.0.subject', 'Someone else');

        $this->assertTrue(Notification::query()->where('type', 'feedback.reply')->where('user_id', $sender->id)->exists());
        Mail::assertNothingSent();
    }

    public function test_the_feedback_page_is_open_to_every_approved_account(): void
    {
        $html = $this->actingAs($this->user(Role::CLIENT))->get('/feedback')->assertOk()->getContent();

        $this->assertStringContainsString('data-nav="feedback"', $html);
        $this->assertStringContainsString('data-view="feedback"', $html);
        $this->assertSame([], Role::pageCapabilities('feedback'));
    }

    public function test_only_administrators_review_feedback_and_open_someone_elses_attachment(): void
    {
        $sender = $this->user(Role::CLIENT);
        $this->send($sender, ['attachment' => UploadedFile::fake()->image('screen.png')])->assertCreated();
        $feedback = PortalFeedback::firstOrFail();
        $other = $this->user(Role::REVIEWING_OFFICER);

        $this->actingAs($other)->getJson('/portal/feedback')->assertOk()->assertJsonCount(0, 'feedback');
        $this->actingAs($other)->patchJson('/portal/feedback/'.$feedback->uuid, ['status' => 'completed'])->assertForbidden();
        $this->actingAs($other)->get('/portal/feedback/'.$feedback->uuid.'/attachment')->assertNotFound();
        $this->assertSame('new', $feedback->fresh()->status);
    }
}
