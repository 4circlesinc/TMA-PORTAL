<?php

namespace App\Http\Controllers;

use App\Models\PortalFeedback;
use App\Support\Access\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Send feedback (every signed-in account) and its review (administrators).
 *
 * Attachments are kept on the private disk under feedback/ and streamed back
 * through the app to the person who sent them or an administrator, never a
 * public URL.
 */
class FeedbackController extends Controller
{
    private const DISK_PATH = 'feedback/';

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(PortalFeedback::CATEGORIES))],
            'subject' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:5000'],
            'pageUrl' => ['nullable', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,pdf', 'max:8192'],
        ], [
            'category.required' => 'Choose what kind of feedback this is.',
            'subject.required' => 'Give your feedback a short subject.',
            'description.required' => 'Describe the suggestion or issue.',
            'attachment.mimes' => 'Attach an image or a PDF.',
        ]);

        $feedback = new PortalFeedback([
            'uuid' => (string) Str::uuid(),
            'user_id' => $request->user()->id,
            'category' => $data['category'],
            'subject' => trim($data['subject']),
            'description' => trim($data['description']),
            'page_url' => $data['pageUrl'] ?? null,
            'status' => 'new',
        ]);

        if ($file = $request->file('attachment')) {
            $name = $feedback->uuid.'.'.strtolower($file->getClientOriginalExtension() ?: $file->extension());
            Storage::disk($this->disk())->putFileAs(rtrim(self::DISK_PATH, '/'), $file, $name);
            $feedback->attachment_path = self::DISK_PATH.$name;
            $feedback->attachment_name = mb_substr($file->getClientOriginalName(), 0, 255);
            $feedback->attachment_mime = $file->getMimeType();
        }

        $feedback->save();

        return response()->json(['feedback' => $feedback->load('user')->toRecord(false)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(PortalFeedback::STATUSES))],
            'category' => ['nullable', Rule::in(array_keys(PortalFeedback::CATEGORIES))],
        ]);

        $items = PortalFeedback::query()
            ->with(['user:id,name,email', 'reviewer:id,name'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->latest()
            ->limit(500)
            ->get();

        return response()->json([
            'feedback' => $items->map(fn (PortalFeedback $f) => $f->toRecord(true))->all(),
            'statuses' => PortalFeedback::STATUSES,
            'categories' => PortalFeedback::CATEGORIES,
            'counts' => PortalFeedback::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $this->authorizeAdmin($request);
        $feedback = PortalFeedback::where('uuid', $uuid)->firstOrFail();

        $data = $request->validate([
            'status' => ['sometimes', Rule::in(array_keys(PortalFeedback::STATUSES))],
            'category' => ['sometimes', Rule::in(array_keys(PortalFeedback::CATEGORIES))],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        $changes = ['reviewed_by' => $request->user()->id];
        foreach (['status' => 'status', 'category' => 'category', 'notes' => 'admin_notes'] as $in => $column) {
            if (array_key_exists($in, $data)) {
                $changes[$column] = $data[$in];
            }
        }
        $feedback->forceFill($changes)->save();

        return response()->json(['feedback' => $feedback->load(['user', 'reviewer'])->toRecord(true)]);
    }

    public function attachment(Request $request, string $uuid): StreamedResponse
    {
        $feedback = PortalFeedback::where('uuid', $uuid)->firstOrFail();
        abort_unless(
            Role::isAdmin($request->user()) || (int) $feedback->user_id === (int) $request->user()->id,
            404,
        );
        abort_unless($feedback->attachment_path && Storage::disk($this->disk())->exists($feedback->attachment_path), 404);

        return Storage::disk($this->disk())->download(
            $feedback->attachment_path,
            $feedback->attachment_name ?: basename($feedback->attachment_path),
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(Role::isAdmin($request->user()), 403, 'Only administrators review feedback.');
    }

    private function disk(): string
    {
        return config('filesystems.avatar_disk', 'local');
    }
}
