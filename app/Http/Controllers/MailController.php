<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeMailbox;
use App\Jobs\BackfillMailbox;
use App\Jobs\ResolveSenderPhoto;
use App\Jobs\SyncMailbox;
use App\Models\ConnectedAccount;
use App\Models\Folder;
use App\Models\MailAttachment;
use App\Models\MailDraft;
use App\Models\MailLabel;
use App\Models\MailMessage;
use App\Models\MailSenderPhoto;
use App\Models\MailSyncProgress;
use App\Models\Template;
use App\Models\User;
use App\Support\Activity\ActivityLogger;
use App\Support\Mail\DraftContent;
use App\Support\Mail\MailAuthException;
use App\Support\Mail\Mailbox;
use App\Support\Mail\MailCorrespondents;
use App\Support\Mail\MailSynchronizer;
use App\Support\Mail\MailTokens;
use App\Support\Mail\OutboundFiles;
use App\Support\Mail\OutboundImages;
use App\Support\Mail\RecipientSuggester;
use App\Support\Mail\SignatureImages;
use App\Support\Mail\SignatureImporter;
use App\Support\Microsoft\ChangeNotifications;
use App\Support\Templates\ComposeTemplates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The email page's API.
 *
 * Every write goes to the provider first and is only mirrored locally once it
 * succeeds, the mailbox is the source of truth, and a local row that claims
 * something the provider rejected would be a lie the user acts on. Reads come
 * from the mirror, so the list paints without waiting on a round trip.
 *
 * Messages are addressed by uuid; provider ids stay server-side.
 */
class MailController extends Controller
{
    private const PER_PAGE = 100;

    /** Page sizes the inbox's "per page" control offers. */
    public const PER_PAGE_OPTIONS = [25, 50, 100, 200];

    /** The most hits a search returns; also the cap on the `limit` parameter. */
    public const SEARCH_LIMIT = 50;

    /**
     * Views that are a flag rather than a place. They read like folders to the
     * client, same listing endpoint, same paging, same badge, but they select
     * on a column instead of on `folder`, so a starred message stays in the
     * inbox while also appearing under Starred.
     */
    public const VIRTUAL_FOLDERS = ['important', 'starred', 'pinned', 'snoozed'];

    /** The flag column behind each of the three flag-shaped virtual views. */
    private const VIRTUAL_FOLDER_COLUMNS = [
        'important' => 'is_important',
        'starred' => 'is_starred',
        'pinned' => 'is_pinned',
    ];

    /** Bootstrap: connection state, folder counts, labels. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $account = Mailbox::accountFor($user);

        if (! $account) {
            return response()->json([
                'connected' => false,
                'folders' => [],
                'labels' => [],
            ]);
        }

        // Freshen in the background; the page renders from the mirror either
        // way. Guarded because on a synchronous queue this runs inline, and a
        // provider outage must not stop the mailbox from opening, the stored
        // sync status is how a failure gets reported.
        //
        // Behind a cache gate, because this endpoint is polled: the dashboard
        // asks every 30 seconds per open tab, and although the job's
        // uniqueness drops the duplicates, every attempt still cost a lock
        // check and a jobs-table insert per uniqueness window. One poke a
        // minute per account is as fresh as a 30-second poll can ever see;
        // the manual sync, the send paths and the Graph webhook dispatch
        // directly and stay immediate.
        if (Cache::add('mail-sync-poke:'.$account->id, 1, 60)) {
            rescue(function () use ($account) {
                // Called as a statement, not returned: dispatch() hands back a
                // PendingDispatch that only fires when it is destroyed, and
                // returning it would push that past this guard.
                SyncMailbox::dispatch($account);

                // A mailbox whose history was never fully imported gets the
                // analyze → import pipeline (re)started here. Both jobs are
                // unique per account, so opening the page twice costs nothing —
                // and a backfill that quietly died resumes from its saved page
                // tokens instead of leaving the panel spinning forever.
                if (! $account->mail_backfilled_at) {
                    AnalyzeMailbox::dispatch($account);
                }
            }, report: false);
        }

        return response()->json([
            'connected' => true,
            'account' => [
                'provider' => $account->provider,
                'email' => $account->email,
                'name' => $account->name,
                'canWrite' => $account->canWriteMail(),
                'status' => $account->mail_status,
                'error' => $account->mail_error,
                'syncedAt' => $account->mail_synced_at?->toIso8601String(),
            ],
            'folders' => $this->folderCounts($user->id),
            // The reader's mail preferences travel with the bootstrap so the
            // sidebar mode, layout and inbox categories are known before the
            // first paint. Fetching them separately meant the mailbox opened
            // in the default shape and then rearranged itself a moment later.
            'preferences' => $this->mailPreferences($user->preferences ?? []),
            // Only user-created portal labels, do not surface provider-synced
            // defaults (Gmail categories, etc.) in the Labels section.
            'labels' => MailLabel::where('user_id', $user->id)
                ->where('is_system', false)
                ->where('remote_id', 'like', MailLabel::LOCAL_PREFIX.'%')
                ->withCount('messages')
                ->orderBy('name')
                ->get()
                ->map->toRecord()
                ->values(),
        ]);
    }

    /** A folder listing, or a provider-side search when `q` is present. */
    public function messages(Request $request): JsonResponse
    {
        $data = $request->validate([
            // `important`, `starred`, `pinned` and `snoozed` are virtual views,
            // not provider folders: they cut across the real folders by flag
            // instead of by location. They are what the inbox category strip
            // switches between, so they page and count like any other folder.
            'folder' => [
                'sometimes', 'string',
                'in:'.implode(',', Mailbox::FOLDERS).','.implode(',', self::VIRTUAL_FOLDERS),
            ],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'label' => ['sometimes', 'nullable', 'string', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'perPage' => ['sometimes', 'integer', 'in:'.implode(',', self::PER_PAGE_OPTIONS)],
            // A search is capped by `limit`, not `perPage`: the sidebar and
            // the global search ask for a handful of hits, and 8 is not a
            // page size the inbox offers.
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::SEARCH_LIMIT],
            'live' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $search = trim((string) ($data['q'] ?? ''));

        if ($search !== '') {
            $limit = (int) ($data['limit'] ?? self::SEARCH_LIMIT);
            // A typeahead (the mail drawer, the site search) sends live=0 and
            // is answered from the mirror alone: it asks on every pause in
            // typing, and a provider round trip per keystroke is exactly what
            // Graph throttles. Enter and the header field ask without it and
            // get the provider's full-text hits as well.
            $live = filter_var($data['live'] ?? true, FILTER_VALIDATE_BOOLEAN);

            return response()->json([
                'messages' => $this->withThreadCounts($this->search($request, $search, $limit, $live), $user->id),
            ]);
        }

        $folder = $data['folder'] ?? 'inbox';
        $labelUuid = $data['label'] ?? null;

        $query = MailMessage::query()
            ->with(['labels', 'attachments'])
            ->where('user_id', $user->id);

        $this->scopeToFolder($query, $folder, 'mail_messages');

        if ($labelUuid) {
            $query->whereHas('labels', fn ($q) => $q->where('uuid', $labelUuid));
        }

        if ($folder === 'snoozed') {
            $query->orderBy('snoozed_until');
        }

        // Conversation view: one row per conversation instead of per message.
        if ($this->mailPreferences($user->preferences ?? [])['conversationView']) {
            $this->onlyNewestInThread($query, $user->id, $folder, $labelUuid);
        }

        $perPage = (int) ($data['perPage'] ?? self::PER_PAGE);

        // Pinned messages float above everything else in the folder, the way
        // Outlook pins do; within each group newest comes first.
        $page = $query
            ->orderByDesc('is_pinned')
            ->orderByDesc('sent_at')
            ->paginate(
                $perPage,
                array_map(fn (string $column) => 'mail_messages.'.$column, MailMessage::listColumns()),
                'page',
                $data['page'] ?? 1,
            );

        return response()->json([
            'messages' => $this->withThreadCounts(
                $this->withAvatars(collect($page->items())),
                $user->id,
            ),
            'total' => $page->total(),
            'hasMore' => $page->hasMorePages(),
            'page' => $page->currentPage(),
            'perPage' => $page->perPage(),
            'lastPage' => $page->lastPage(),
            'perPageOptions' => self::PER_PAGE_OPTIONS,
        ]);
    }

    /**
     * Everything the progress panel on the email page shows: the stage the
     * sync is in, real counts, an honest percentage, stall detection and the
     * failure reason when there is one.
     *
     * `total` is what the provider says the mailbox holds; it is absent for a
     * folder the provider does not report, so the UI shows a count rather than
     * a false percentage.
     */
    public function syncStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $account = Mailbox::accountFor($user);

        if (! $account) {
            return response()->json(['connected' => false, 'running' => false]);
        }

        $synced = MailMessage::where('user_id', $user->id)
            ->selectRaw('folder, count(*) as c')
            ->groupBy('folder')
            ->pluck('c', 'folder')
            ->map(fn ($c) => (int) $c)
            ->all();

        $progress = $account->mail_backfill ?? [];
        $totals = array_map('intval', $progress['_totals'] ?? []);

        $folders = [];
        foreach (Mailbox::FOLDERS as $folder) {
            $folders[] = [
                'folder' => $folder,
                'synced' => $synced[$folder] ?? 0,
                'total' => $totals[$folder] ?? null,
                'done' => (bool) ($progress[$folder]['done'] ?? false),
            ];
        }

        $tracker = MailSyncProgress::where('connected_account_id', $account->id)->first();

        $done = $account->mail_backfilled_at !== null
            || ($tracker && $tracker->status === 'completed');
        $failed = ! $done && $tracker && $tracker->status === 'failed';
        $running = ! $done && ! $failed;

        // The watchdog. A run that has shown no life for STALL_AFTER_SECONDS
        // is diagnosed (worker down? token dead? job failed?) and, where a
        // retry could actually help, re-dispatched automatically.
        $stalled = false;
        $stallReason = null;
        $retried = false;

        if ($tracker && $tracker->isStalled()) {
            $stalled = true;
            $stallReason = $this->diagnoseStall($account, $tracker);
            $retried = $this->autoRetry($account, $tracker, $stallReason);
        }

        return response()->json([
            'connected' => true,
            // Running while there is history still to pull. The panel hides
            // itself once this goes false.
            'running' => $running,
            'done' => $done,
            'failed' => $failed,
            'status' => $account->mail_status,
            'error' => $failed ? $tracker->error_message : $account->mail_error,
            'errorCode' => $failed ? $tracker->error_code : null,
            'synced' => array_sum($synced),
            'total' => $totals === [] ? null : array_sum($totals),
            'folders' => $folders,
            'syncedAt' => $account->mail_synced_at?->toIso8601String(),
            'progress' => $tracker ? $this->progressPayload($tracker, $running, $stalled, $stallReason, $retried) : null,
        ]);
    }

    /**
     * The stage/count/timing block of the sync-status payload.
     *
     * @return array<string, mixed>
     */
    private function progressPayload(
        MailSyncProgress $tracker,
        bool $running,
        bool $stalled,
        ?string $stallReason,
        bool $retried,
    ): array {
        // Estimated time remaining, from the measured import rate, never a
        // made-up number. Only offered once enough messages have landed for
        // the rate to mean something.
        $eta = null;

        if ($running && $tracker->total_messages && $tracker->started_at && $tracker->processed_messages >= 100) {
            $elapsed = max(1, (int) abs($tracker->started_at->diffInSeconds(now())));
            $rate = $tracker->processed_messages / $elapsed;

            if ($rate > 0) {
                $eta = (int) round(max(0, $tracker->total_messages - $tracker->processed_messages) / $rate);
            }
        }

        return [
            'stage' => $tracker->current_stage,
            'stageLabel' => $tracker->stageLabel(),
            'stageNumber' => $tracker->stageNumber(),
            'stageCount' => count(MailSyncProgress::STAGES),
            'status' => $tracker->status,
            'estimated' => (bool) $tracker->totals_estimated,
            'totalMessages' => $tracker->total_messages,
            'processedMessages' => (int) $tracker->processed_messages,
            'totalConversations' => $tracker->total_conversations,
            'totalAttachments' => $tracker->total_attachments,
            'attachmentsFound' => (int) $tracker->processed_attachments,
            'totalImages' => $tracker->total_images,
            'totalDocuments' => $tracker->total_documents,
            'failedMessages' => (int) $tracker->failed_messages,
            'currentFolder' => $tracker->current_folder,
            'percentage' => $tracker->percentage !== null ? (int) $tracker->percentage : null,
            'startedAt' => $tracker->started_at?->toIso8601String(),
            'lastProgressAt' => $tracker->last_progress_at?->toIso8601String(),
            'completedAt' => $tracker->completed_at?->toIso8601String(),
            'elapsedSeconds' => $tracker->started_at ? (int) abs($tracker->started_at->diffInSeconds(now())) : null,
            'etaSeconds' => $eta,
            'stalled' => $stalled,
            'stallReason' => $stallReason,
            'retried' => $retried,
        ];
    }

    /**
     * Why a sync has stopped moving. Checked in order of what the user can
     * least do anything about: a dead grant needs a reconnect, a stopped
     * worker needs ops, a failed job can simply be retried.
     */
    private function diagnoseStall(ConnectedAccount $account, MailSyncProgress $tracker): string
    {
        if ($account->mail_status === 'error' && $account->mail_error) {
            return 'auth';
        }

        // Database queue: a job nobody has claimed in 30s means no worker is
        // pulling work at all, dispatching more jobs cannot help that.
        if (config('queue.default') === 'database') {
            $oldestWaiting = DB::table('jobs')->whereNull('reserved_at')->min('available_at');

            if ($oldestWaiting !== null && now()->getTimestamp() - (int) $oldestWaiting > 30) {
                return 'queue';
            }

            $queuedMailJob = DB::table('jobs')->where('payload', 'like', '%Mailbox%')->exists();

            if (! $queuedMailJob) {
                $recentFailure = DB::table('failed_jobs')
                    ->where('payload', 'like', '%Mailbox%')
                    ->where('failed_at', '>=', $tracker->started_at ?? now()->subDay())
                    ->exists();

                return $recentFailure ? 'job-failed' : 'job-missing';
            }
        }

        return 'unknown';
    }

    /**
     * Re-dispatch the pipeline for a stalled run, where a retry can help.
     * Throttled to once a minute so a poll every few seconds does not turn
     * into a dispatch storm; the jobs' own uniqueness/overlap locks are the
     * second line of defence.
     */
    private function autoRetry(ConnectedAccount $account, MailSyncProgress $tracker, string $reason): bool
    {
        // A dead grant needs the user to reconnect; a stopped worker needs
        // the worker started. Neither is fixed by queueing more jobs.
        if (in_array($reason, ['auth', 'queue'], true)) {
            return false;
        }

        if ($tracker->last_retry_at && $tracker->last_retry_at->gt(now()->subSeconds(60))) {
            return false;
        }

        $tracker->forceFill(['last_retry_at' => now()])->save();

        rescue(function () use ($account, $tracker) {
            // Mid-import resumes from the saved page tokens; anything earlier
            // re-runs the (cheap) analysis, which re-enters the pipeline.
            $tracker->current_stage === 'importing' && ! $account->mail_backfilled_at
                ? BackfillMailbox::dispatch($account)
                : AnalyzeMailbox::dispatch($account);
        }, report: false);

        return true;
    }

    /**
     * Manual "Retry" from the progress panel: clear the failure and re-enter
     * the pipeline. The import resumes from its stored page tokens, a retry
     * never means starting the mailbox over.
     */
    public function retrySync(Request $request): JsonResponse
    {
        $account = Mailbox::requireAccountFor($request->user());
        $tracker = MailSyncProgress::for($account);

        $tracker->forceFill([
            'status' => 'running',
            'error_code' => null,
            'error_message' => null,
            'last_retry_at' => now(),
            'last_progress_at' => now(),
        ])->save();

        rescue(function () use ($account, $tracker) {
            $tracker->current_stage === 'importing' && ! $account->mail_backfilled_at
                ? BackfillMailbox::dispatch($account)
                : AnalyzeMailbox::dispatch($account);
        }, report: false);

        return $this->syncStatus($request);
    }

    /**
     * Sign out of the mailbox, and only the mailbox.
     *
     * This stops mail sync and returns the email page to its "connect"
     * state, but the Microsoft/Google account itself stays connected to the
     * portal (sign-in, calendar, files are untouched). Imported messages are
     * kept, so reconnecting later picks up where this left off instead of
     * re-importing history; the provider-message-id upsert prevents
     * duplicates either way. Fully disconnecting the account lives in
     * Security settings, deliberately elsewhere.
     */
    public function signOut(Request $request): JsonResponse
    {
        $account = Mailbox::accountFor($request->user());

        if (! $account) {
            return response()->json(['message' => 'No mailbox is connected.'], 422);
        }

        $account->forceFill(['sync_email' => false])->save();

        rescue(fn () => ChangeNotifications::releaseMail($account), report: false);

        ActivityLogger::log([
            'actor' => $request->user(),
            'type' => 'email.disconnected',
            'description' => $request->user()->name.' signed out of their '.ucfirst($account->provider).' mailbox',
            'subject' => $account,
        ]);

        return response()->json([
            'signedOut' => true,
            'provider' => $account->provider,
        ]);
    }

    /**
     * A sender's cached profile photo.
     *
     * Read-only: this never calls the provider. A page can reference dozens of
     * distinct senders at once, and the first version of this endpoint fetched
     * from Microsoft Graph inline here, a burst of <img> loads meant a burst
     * of blocking ~1s Graph calls, which was enough to take the whole mailbox
     * page down. Fetching now happens only in the background
     * ({@see ResolveSenderPhoto}); this just serves whatever has
     * already been cached and queues that job if nobody has asked yet.
     *
     * Addressed by hash so no email address ends up in page markup. A sender
     * with no photo (yet, or ever) gets a 404, which the UI treats as "draw
     * initials", never blocking on it.
     */
    /**
     * A sender's photo for an iPhone email notification (MessagePush): the
     * app's notification service extension cannot sign in, so the push
     * carries a signed, expiring link to this. A face only: a company's logo
     * cropped into the round photo reads wrong, and initials say more.
     */
    public function senderPhotoForPush(string $hash): mixed
    {
        $row = MailSenderPhoto::where('hash', $hash)->first();
        abort_unless($row && $row->has_photo && $row->isFacePhoto(), 404);

        $photo = MailSenderPhoto::cachedOnly((string) $row->email);
        abort_unless($photo, 404);

        return response($photo['body'], 200, [
            'Content-Type' => $photo['mime'],
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function senderPhoto(Request $request, string $hash): mixed
    {
        $account = Mailbox::accountFor($request->user());
        abort_unless($account, 404);

        $row = MailSenderPhoto::where('hash', $hash)->first();

        // Only serve addresses this mailbox has actually corresponded with, so
        // the endpoint can't be used to probe the directory for arbitrary people.
        // Distinct addresses only, there are a few hundred of those against
        // tens of thousands of messages.
        $email = $row?->email ?? MailMessage::where('user_id', $request->user()->id)
            ->whereNotNull('from_email')
            ->distinct()
            ->pluck('from_email')
            ->first(fn ($address) => MailSenderPhoto::hashFor((string) $address) === $hash);

        abort_unless($email, 404);

        $photo = MailSenderPhoto::cachedOnly($email);

        if (! $photo) {
            if (MailSenderPhoto::needsBackgroundResolve($email)) {
                ResolveSenderPhoto::dispatch($account, $email);
            }
            abort(404);
        }

        return response($photo['body'], 200, [
            'Content-Type' => $photo['mime'],
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Attach a sender picture to each row. Senders who have a portal account
     * with a real photo get it; everyone else falls back to initials in the UI,
     * so nobody is given an invented avatar.
     *
     * @param  Collection<int, MailMessage>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function withAvatars(Collection $messages): array
    {
        $emails = $messages
            ->map(fn (MailMessage $m) => $m->avatarAddress())
            ->filter()
            ->map(fn ($e) => mb_strtolower((string) $e))
            ->unique()
            ->values()
            ->all();

        $avatars = $emails === [] ? [] : User::query()
            ->whereIn(DB::raw('lower(email)'), $emails)
            ->get(['email', 'avatar_url', 'provider_avatar_url'])
            ->mapWithKeys(function (User $u) {
                $url = $u->photoUrl();

                return $url ? [mb_strtolower($u->email) => $url] : [];
            })
            ->all();

        // Sender photos come from two places: the provider directory (a real
        // photo for a colleague) and the sender domain's brand logo (PayPal, a
        // bank, a newsletter). Nothing here calls either, a URL is only handed
        // out for a sender whose photo is already cached. Anyone not yet
        // resolved gets a background job queued (once per address, not per row)
        // and initials now, so the page never waits on a live lookup.
        $account = Mailbox::accountFor(request()->user());
        $own = $account ? mb_strtolower((string) $account->email) : null;

        // Skip the mailbox's own address and any sender who already resolves to
        // a portal photo; everyone else is a candidate for a directory or brand
        // logo.
        $resolvable = $account
            ? collect($emails)->reject(fn ($e) => $e === $own || isset($avatars[$e]))->values()
            : collect();

        $cached = $resolvable->isEmpty() ? [] : MailSenderPhoto::query()
            ->whereIn('hash', $resolvable->map(fn ($e) => MailSenderPhoto::hashFor($e)))
            ->get()
            ->keyBy('email')
            ->all();

        foreach ($resolvable as $email) {
            $row = $cached[$email] ?? null;
            $fresh = $row && $row->isFresh();

            if ($fresh && $row->has_photo) {
                continue; // Already have the photo; nothing to queue.
            }
            if (! $fresh) {
                ResolveSenderPhoto::dispatch($account, $email);
            }
        }

        return $messages->map(function (MailMessage $m) use ($avatars, $cached) {
            $row = $m->toRow();
            $row['avatarUrl'] = self::avatarFor($m, $avatars, $cached);

            return $row;
        })->values()->all();
    }

    /**
     * The folder predicate, written against a given table or alias.
     *
     * Conversation grouping has to apply exactly the same scope to its inner
     * query as the listing does to its outer one, otherwise a thread whose
     * newest message happens to sit in Sent would drop out of the Inbox.
     *
     * @param  \Illuminate\Contracts\Database\Query\Builder|Builder  $query
     */
    private function scopeToFolder($query, string $folder, string $table): void
    {
        if (in_array($folder, ['important', 'starred', 'pinned'], true)) {
            // Spam, trash and drafts are excluded the way Gmail's Important
            // view excludes them, flagged junk is still junk. Snoozed mail is
            // resting: it shows up here again when it wakes.
            $query->where($table.'.'.self::VIRTUAL_FOLDER_COLUMNS[$folder], true)
                ->whereNotIn($table.'.folder', ['trash', 'spam', 'draft'])
                ->whereNull($table.'.snoozed_until');

            return;
        }

        if ($folder === 'snoozed') {
            $query->whereNotNull($table.'.snoozed_until');

            return;
        }

        // A snoozed message hides from its real folder until it wakes, that
        // is the whole point of snoozing it.
        $query->where($table.'.folder', $folder)
            ->whereNull($table.'.snoozed_until');
    }

    /**
     * Keep only the newest message of each conversation.
     *
     * Without this a three-message thread is three rows that look like three
     * separate emails, each carrying its own expand arrow onto the same two
     * siblings. The row kept is the newest of the thread *within this folder*;
     * its arrow then opens the whole conversation, wherever the rest lives.
     *
     * Written as an anti-join rather than a group-by so the listing can still
     * be answered by walking the (user_id, folder, sent_at) index backwards.
     * A mailbox here holds tens of thousands of messages, and grouping all of
     * them to return fifty rows does not scale.
     */
    private function onlyNewestInThread(
        Builder $query,
        int $userId,
        string $folder,
        ?string $labelUuid,
    ): void {
        $query->where(function ($outer) use ($userId, $folder, $labelUuid) {
            // A provider that left the thread id empty gives a thread of one.
            // Grouping on an empty value would fold every such message into a
            // single row, which is how a mailbox loses mail.
            $outer->whereNull('mail_messages.thread_id')
                ->orWhereNotExists(function ($inner) use ($userId, $folder, $labelUuid) {
                    $inner->selectRaw('1')
                        ->from('mail_messages as newer')
                        ->where('newer.user_id', $userId)
                        ->whereColumn('newer.thread_id', 'mail_messages.thread_id')
                        // Ties on sent_at are broken by id so exactly one
                        // message in a thread survives, never zero or two.
                        ->where(function ($later) {
                            $later->whereColumn('newer.sent_at', '>', 'mail_messages.sent_at')
                                ->orWhere(function ($sameInstant) {
                                    $sameInstant
                                        ->whereColumn('newer.sent_at', '=', 'mail_messages.sent_at')
                                        ->whereColumn('newer.id', '>', 'mail_messages.id');
                                });
                        });

                    $this->scopeToFolder($inner, $folder, 'newer');

                    if ($labelUuid) {
                        $inner->whereExists(function ($tagged) use ($labelUuid) {
                            $tagged->selectRaw('1')
                                ->from('mail_label_message')
                                ->join('mail_labels', 'mail_labels.id', '=', 'mail_label_message.mail_label_id')
                                ->whereColumn('mail_label_message.mail_message_id', 'newer.id')
                                ->where('mail_labels.uuid', $labelUuid);
                        });
                    }
                });
        });
    }

    /**
     * How many messages each row's conversation holds.
     *
     * The list draws its expand arrow from this, and it must be exact: an arrow
     * on a one-message conversation opens onto nothing, which reads as broken.
     * One grouped query for the whole page, over the existing
     * (user_id, thread_id) index, never a count per row.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withThreadCounts(array $rows, int $userId): array
    {
        $threadIds = collect($rows)
            ->pluck('threadId')
            ->filter()
            ->unique()
            ->values();

        $counts = $threadIds->isEmpty() ? collect() : MailMessage::query()
            ->selectRaw('thread_id, count(*) as total')
            ->where('user_id', $userId)
            ->whereIn('thread_id', $threadIds->all())
            // Drafts belong to the compose window, not the transcript, so they
            // must not inflate the count either.
            ->where('folder', '!=', 'draft')
            ->groupBy('thread_id')
            ->pluck('total', 'thread_id');

        return collect($rows)->map(function (array $row) use ($counts): array {
            $row['threadCount'] = max(1, (int) $counts->get((string) ($row['threadId'] ?? ''), 1));

            return $row;
        })->all();
    }

    /**
     * The rest of a conversation, as list rows, for the inbox's expand arrow.
     *
     * Deliberately not {@see thread}: this never touches the provider and never
     * hydrates a body. Opening a dropdown in the message list is a glance, not
     * a read, it must cost one local query, or expanding a few conversations
     * would stall the inbox behind a queue of provider round trips.
     */
    public function conversation(Request $request, string $uuid): JsonResponse
    {
        $message = $this->findMessage($request, $uuid);

        $messages = $message->thread_id
            ? MailMessage::query()
                ->with(['attachments', 'labels'])
                ->where('user_id', $request->user()->id)
                ->where('thread_id', $message->thread_id)
                ->where('folder', '!=', 'draft')
                ->orderByDesc('sent_at')
                ->orderByDesc('id')
                ->get()
            : collect([$message->load(['attachments', 'labels'])]);

        return response()->json([
            'threadId' => $message->thread_id,
            'messages' => $this->withThreadCounts(
                $this->withAvatars($messages),
                $request->user()->id,
            ),
        ]);
    }

    /**
     * The same sender-picture resolution as {@see withAvatars}, but over the
     * full record each thread card needs rather than the list row.
     *
     * @param  Collection<int, MailMessage>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function withThreadAvatars(Collection $messages): array
    {
        // Reuse the list path for the lookups and the background queuing, then
        // key what it found by message so the record shape can borrow it.
        $rows = collect($this->withAvatars($messages))->keyBy('id');

        return $messages->map(function (MailMessage $m) use ($rows) {
            $record = $m->toRecord();
            $record['avatarUrl'] = $rows[$m->uuid]['avatarUrl'] ?? null;

            return $record;
        })->values()->all();
    }

    /**
     * A portal account's own photo first, then whatever the directory or brand
     * lookup has already cached. Never a live call, and never an invented
     * picture, the UI draws initials when this returns null.
     *
     * @param  array<string, string>  $avatars
     * @param  array<string, MailSenderPhoto>  $cached
     */
    private static function avatarFor(MailMessage $m, array $avatars, array $cached): ?string
    {
        $email = mb_strtolower((string) ($m->avatarAddress() ?? ''));

        if ($url = $avatars[$email] ?? null) {
            return $url;
        }

        $photo = $cached[$email] ?? null;

        return $photo && $photo->isFresh() && $photo->has_photo
            ? '/portal/mail/sender-photo/'.$photo->hash
            : null;
    }

    /**
     * One message, with its body. Bodies are fetched from the provider on
     * first open and cached, so the second open is local.
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $message = $this->findMessage($request, $uuid);

        $this->hydrate($message);

        $message->load('labels');

        // Same sender-photo resolution as the list and the thread, so a card
        // expanded through this endpoint doesn't lose the picture it had.
        $record = $this->withThreadAvatars(collect([$message]));

        return response()->json(['message' => $record[0] ?? $message->toRecord()]);
    }

    /**
     * Every message in one conversation, oldest first.
     *
     * The reading pane used to show only the message that was clicked, with
     * the rest of the conversation nowhere, replies, forwards and quoted
     * history simply were not rendered. This returns the whole thread so each
     * message can be its own card.
     *
     * Only the message being opened is hydrated from the provider here. A long
     * thread would otherwise cost one round trip per message before anything
     * painted; the others carry whatever body is already cached and report
     * `bodyLoaded: false` so the client can pull them from {@see show} when
     * the reader expands them.
     */
    public function thread(Request $request, string $uuid): JsonResponse
    {
        $message = $this->findMessage($request, $uuid);

        $this->hydrate($message);

        // A message with no thread id (some providers leave it empty on
        // single-message conversations) is a thread of one rather than an
        // error, grouping on an empty string would pull in every other
        // message that also lacks one.
        $messages = $message->thread_id
            ? MailMessage::query()
                ->with(['attachments', 'labels'])
                ->where('user_id', $request->user()->id)
                ->where('thread_id', $message->thread_id)
                // Drafts belong to the compose window, not the transcript.
                ->where('folder', '!=', 'draft')
                ->orderBy('sent_at')
                ->orderBy('id')
                ->get()
            : collect([$message->load(['attachments', 'labels'])]);

        // The opened message carries freshly hydrated body/attachments on this
        // instance; the query above re-read it from the database, so swap the
        // hydrated copy back in rather than serving the stale row. Its labels
        // are loaded to match what the query gave every other message —
        // without it the opened card would be the one showing no label chips.
        $message->load('labels');

        $messages = $messages->map(
            fn (MailMessage $m) => $m->id === $message->id ? $message : $m
        );

        return response()->json([
            'threadId' => $message->thread_id,
            // The conversation is titled by what it is about, which is the
            // subject the *first* message set, not the "Re: Re: Fwd:" the
            // newest reply happens to be carrying.
            'subject' => $messages->first()?->subject ?? $message->subject,
            'messages' => $this->withThreadAvatars($messages),
        ]);
    }

    /**
     * The opened message as its own window, what a double-click, or the row
     * menu's "Open in new window", opens.
     *
     * Same contract as the inbox reading pane: the message that was clicked,
     * not every other message that shares its thread. The list is where the
     * rest of the conversation lives. Server-rendered on purpose so the mail
     * is there when the window appears.
     */
    public function window(Request $request, string $uuid): SymfonyResponse
    {
        $message = $this->findMessage($request, $uuid);

        $this->hydrate($message);
        $message->load(['labels', 'attachments', 'account']);

        $subject = $message->subject ?: '(no subject)';
        if (is_string($message->thread_id) && $message->thread_id !== '') {
            $firstSubject = MailMessage::query()
                ->where('user_id', $request->user()->id)
                ->where('thread_id', $message->thread_id)
                ->where('folder', '!=', 'draft')
                ->orderBy('sent_at')
                ->orderBy('id')
                ->value('subject');
            if (is_string($firstSubject) && $firstSubject !== '') {
                $subject = $firstSubject;
            }
        }

        $avatars = collect($this->withThreadAvatars(collect([$message])))->mapWithKeys(function (array $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                return [];
            }
            $url = $row['avatarUrl'] ?? null;
            if (is_string($url) && $url !== '') {
                return [$id => $url];
            }
            $name = trim((string) ($row['fromName'] ?? $row['sender'] ?? '')) ?: '?';
            $seed = trim((string) ($row['email'] ?? '')) ?: $name;

            return [$id => self::initialsDataUri($name, $seed)];
        })->all();

        return response()->view('mail.window', [
            'opened' => $message,
            'messages' => collect([$message]),
            'subject' => $subject,
            'avatars' => $avatars,
            'mailboxEmail' => $message->account?->email ?: $request->user()->email,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * The same coloured initials chip current-user.js draws, so a conversation
     * window matches the inbox when no sender photo is on file.
     */
    private static function initialsDataUri(string $displayName, string $seed): string
    {
        $trimmed = trim($displayName) !== '' ? trim($displayName) : '?';
        $words = preg_split('/\s+/', $trimmed) ?: ['?'];
        $initials = strtoupper(implode('', array_map(
            static fn (string $word) => mb_substr($word, 0, 1),
            array_slice($words, 0, 2)
        )));
        if ($initials === '') {
            $initials = '?';
        }

        $colors = ['#136da0', '#03a5e9', '#0f9d8c', '#3f9142', '#c77d18', '#b5497e', '#3b6fb8'];
        $n = 0;
        $s = $seed !== '' ? $seed : $displayName;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $n = ($n + ord($s[$i])) % 997;
        }
        $bg = $colors[$n % count($colors)];
        $safe = htmlspecialchars($initials, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40">'
            .'<rect width="40" height="40" rx="20" fill="'.$bg.'"/>'
            .'<text x="20" y="21" font-family="Inter, system-ui, sans-serif" font-size="15" font-weight="600" '
            .'fill="#ffffff" text-anchor="middle" dominant-baseline="central">'.$safe.'</text></svg>';

        return 'data:image/svg+xml,'.rawurlencode($svg);
    }

    /**
     * Fetch and cache a message's body, recipients and attachment list.
     *
     * Safe to call on an already-hydrated message: it only reaches the provider
     * when something is genuinely missing.
     */
    private function hydrate(MailMessage $message): void
    {
        $noBody = $message->body_html === null && $message->body_text === null;
        // A message flagged as having attachments but with zero attachment
        // rows was opened before attachments were fetched at all - the body
        // came back cached with nothing to show underneath it. This affects
        // every message read before that support existed, not just the
        // `cid:` case below, so it is checked unconditionally.
        $missingAttachments = $message->has_attachments && $message->attachments()->doesntExist();
        $justFetched = false;

        if ($noBody || $missingAttachments) {
            $full = $this->fetchFromProvider($message);

            if ($full) {
                $message->forceFill([
                    'body_html' => $full['body_html'] ?? $message->body_html,
                    'body_text' => $full['body_text'] ?? $message->body_text,
                    'subject' => $full['subject'] ?? $message->subject,
                    'to' => $full['to'] ?? $message->to,
                    'cc' => $full['cc'] ?? $message->cc,
                    'bcc' => $full['bcc'] ?? $message->bcc,
                    'reply_to' => $full['reply_to'] ?? $message->reply_to,
                    'has_attachments' => ! empty($full['attachments']),
                ])->save();

                if (! empty($full['attachments'])) {
                    // The body is already saved above, so a malformed
                    // attachment list costs the attachments and nothing more —
                    // the message itself still reads.
                    try {
                        $this->saveAttachments($message, $full['attachments']);
                    } catch (\Throwable $e) {
                        logger()->error('mail: attachment metadata failed to save', [
                            'message_uuid' => $message->uuid,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                // load() refreshes the relation on this same instance, rather
                // than fresh()'s whole new (and disconnected) copy, three
                // separate remote round trips used to go into what should be
                // one open: this reload, then another to re-read what
                // embedInlineImages had to persist on that disconnected copy
                // to get it back, then a third at the very end for labels.
                $message->load('attachments');
                $this->embedInlineImages($message);
                $justFetched = true;
            }
        }

        if (! $message->relationLoaded('attachments')) {
            $message->load('attachments');
        }

        // A body cached before embedded pictures were supported still carries
        // raw `cid:` references, which render as broken images. Repair it on
        // this open rather than leaving it broken for good. Only reachable
        // for a message that did NOT just go through the fetch above - that
        // path already called embedInlineImages with current data.
        if (! $justFetched && $message->body_html && str_contains($message->body_html, 'cid:')) {
            if ($message->attachments->whereNotNull('content_id')->isEmpty()) {
                $this->refreshAttachments($message);
                $message->load('attachments');
            }

            $this->embedInlineImages($message);
        }
    }

    /**
     * One provider read for a message, with the failure recorded rather than
     * swallowed. A null return means the caller serves whatever is cached.
     *
     * @return array<string, mixed>|null
     */
    private function fetchFromProvider(MailMessage $message): ?array
    {
        try {
            return Mailbox::provider($message->account)->getMessage($message->remote_id);
        } catch (\Throwable $e) {
            // Deliberately not rethrown: a message whose body will not load is
            // still worth opening for its headers and whatever is cached. But
            // it must not vanish silently the way `report: false` left it —
            // "the body is blank" was unreportable before this.
            logger()->error('mail: message body fetch failed', [
                'message_uuid' => $message->uuid,
                'provider' => $message->account?->provider,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Write a message's attachment rows in one statement, not one per file.
     *
     * The database is remote (Cloud Postgres), so each individual `->create()`
     * costs a real network round trip - a message with Outlook's habit of
     * stamping 5-10 tiny signature images as attachments turned "open an email
     * for the first time" into several extra seconds of nothing but sequential
     * inserts, on top of the provider call itself.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    private function saveAttachments(MailMessage $message, array $attachments): void
    {
        $message->attachments()->delete();

        $now = now();
        $rows = array_map(fn (array $a) => [
            'uuid' => (string) Str::uuid(),
            'mail_message_id' => $message->id,
            'remote_id' => $a['remote_id'] ?? null,
            'filename' => $a['filename'] ?? 'attachment',
            'mime_type' => $a['mime_type'] ?? null,
            'size' => $a['size'] ?? 0,
            'is_inline' => $a['is_inline'] ?? false,
            'content_id' => $a['content_id'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $attachments);

        MailAttachment::insert($rows);
    }

    /** Re-read the message's attachment list from the provider. */
    private function refreshAttachments(MailMessage $message): void
    {
        $full = rescue(
            fn () => Mailbox::provider($message->account)->getMessage($message->remote_id),
            null,
            report: false
        );

        if (empty($full['attachments'])) {
            return;
        }

        $this->saveAttachments($message, $full['attachments']);
    }

    /**
     * Point the body's `cid:` references at the attachment endpoint.
     *
     * Embedded pictures arrive as separate attachments the HTML refers to by
     * content id. They are rewritten to URLs rather than embedded as data URIs:
     * inlining the bytes grew one real message from 0.16 MB to 1.63 MB, which
     * is then stored and re-sent on every open. The body frame runs same-origin
     * (scripts still blocked), so these load over the authenticated session.
     */
    private function embedInlineImages(MailMessage $message): void
    {
        $html = $message->body_html;
        if (! $html || ! str_contains($html, 'cid:')) {
            return;
        }

        $inline = $message->attachments->filter(
            fn (MailAttachment $a) => $a->content_id && $a->remote_id
        );

        if ($inline->isEmpty()) {
            // The body points at embedded pictures the attachment list does not
            // describe, so those `cid:` references stay unresolved and render
            // as broken images. Worth knowing about; not worth failing the open.
            logger()->warning('mail: body references cid: with no matching attachment', [
                'message_uuid' => $message->uuid,
            ]);

            return;
        }

        $replaced = false;

        foreach ($inline as $attachment) {
            $cid = trim((string) $attachment->content_id, '<>');
            if ($cid === '') {
                continue;
            }

            $url = route('mail.attachment', ['uuid' => $attachment->uuid]).'?inline=1';

            foreach (['cid:'.$cid, 'cid:'.rawurlencode($cid)] as $needle) {
                if (str_contains($html, $needle)) {
                    $html = str_replace($needle, $url, $html);
                    $replaced = true;
                }
            }
        }

        if ($replaced) {
            $message->forceFill(['body_html' => $html])->save();
        }
    }

    /** Read / starred / important / pinned / snooze flags. */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'read' => ['sometimes', 'boolean'],
            'starred' => ['sometimes', 'boolean'],
            'important' => ['sometimes', 'boolean'],
            'pinned' => ['sometimes', 'boolean'],
            // A future instant to wake the message, or null to unsnooze now.
            'snooze' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);

        $message = $this->findMessage($request, $uuid);
        $provider = Mailbox::provider($message->account);

        if (array_key_exists('read', $data)) {
            $provider->markRead($message->remote_id, $data['read']);
            $message->is_read = $data['read'];
        }

        if (array_key_exists('starred', $data)) {
            $provider->star($message->remote_id, $data['starred']);
            $message->is_starred = $data['starred'];
        }

        // Only mirrored where the provider has the concept; on Outlook the
        // local flag would drift from a mailbox that cannot store it.
        if (array_key_exists('important', $data) && $provider->supportsImportant()) {
            $provider->markImportant($message->remote_id, $data['important']);
            $message->is_important = $data['important'];
        }

        // Pins are portal-only (no provider API exposes them), so this never
        // talks to Gmail or Graph and cannot fail on a dead token.
        if (array_key_exists('pinned', $data)) {
            $message->is_pinned = $data['pinned'];
        }

        // Snooze is portal-only too. The scheduled wake pass clears it when
        // due and raises the reminder notification (mail:wake-snoozed).
        if (array_key_exists('snooze', $data)) {
            $message->snoozed_until = $data['snooze'] ? Carbon::parse($data['snooze']) : null;
        }

        $message->save();

        return response()->json(['message' => $message->fresh('labels')->toRow()]);
    }

    /** Archive / trash / spam / restore to inbox. */
    public function move(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'in:inbox,archive,spam,trash'],
        ]);

        $message = $this->findMessage($request, $uuid);

        if ($data['folder'] === 'trash' && $message->folder === 'trash') {
            Mailbox::provider($message->account)->delete($message->remote_id);
            $message->delete();

            return response()->json([
                'folders' => $this->folderCounts($request->user()->id),
            ]);
        }

        Mailbox::provider($message->account)->move($message->remote_id, $data['folder']);
        $message->forceFill(['folder' => $data['folder']])->save();

        return response()->json([
            'message' => $message->toRow(),
            'folders' => $this->folderCounts($request->user()->id),
        ]);
    }

    /** Permanent delete, bypassing Trash. */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $message = $this->findMessage($request, $uuid);

        Mailbox::provider($message->account)->delete($message->remote_id);
        $message->delete();

        return response()->json(['folders' => $this->folderCounts($request->user()->id)]);
    }

    /**
     * Hydrate attachment metadata for inbox chips without opening each
     * message in the reading pane. Limited and best-effort so a slow provider
     * cannot stall the list itself.
     */
    public function hydrateAttachments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:40'],
            'ids.*' => ['string', 'uuid'],
        ]);

        $messages = MailMessage::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('uuid', $data['ids'])
            ->where('has_attachments', true)
            ->with('attachments')
            ->get();

        $out = [];

        foreach ($messages as $message) {
            if ($message->attachments->isEmpty()) {
                // Prefer a light attachment refresh; fall back to full hydrate
                // when the provider only returns attachments with the body.
                $this->refreshAttachments($message);
                $message->load('attachments');

                if ($message->attachments->isEmpty()) {
                    $this->hydrate($message);
                    $message->load('attachments');
                }
            }

            $out[] = [
                'id' => $message->uuid,
                'attachmentsPreview' => $message->attachments->take(8)->map->toRecord()->values()->all(),
                'attachmentCount' => $message->attachments->count(),
            ];
        }

        return response()->json(['messages' => $out]);
    }

    /**
     * The toolbar's multi-select actions. Applied one at a time because
     * neither provider offers a batch endpoint covering all of them; failures
     * are collected rather than aborting the rest.
     */
    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['string', 'uuid'],
            'action' => ['required', 'string', 'in:read,unread,star,unstar,pin,unpin,archive,trash,spam,inbox,delete'],
        ]);

        $messages = MailMessage::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('uuid', $data['ids'])
            ->get();

        $failed = 0;

        foreach ($messages as $message) {
            try {
                $this->applyBulk($message, $data['action']);
            } catch (\Throwable) {
                $failed++;
            }
        }

        return response()->json([
            'applied' => $messages->count() - $failed,
            'failed' => $failed,
            'folders' => $this->folderCounts($request->user()->id),
        ]);
    }

    private function applyBulk(MailMessage $message, string $action): void
    {
        $provider = Mailbox::provider($message->account);

        // The provider call comes first in every branch: if it throws, the
        // local row keeps its old state and the caller counts a failure.
        switch ($action) {
            case 'read':
            case 'unread':
                $provider->markRead($message->remote_id, $action === 'read');
                $message->forceFill(['is_read' => $action === 'read'])->save();
                break;

            case 'star':
            case 'unstar':
                $provider->star($message->remote_id, $action === 'star');
                $message->forceFill(['is_starred' => $action === 'star'])->save();
                break;

            case 'pin':
            case 'unpin':
                // Portal-only; no provider call to make or fail on.
                $message->forceFill(['is_pinned' => $action === 'pin'])->save();
                break;

            case 'delete':
                $provider->delete($message->remote_id);
                $message->delete();
                break;

            default:
                $provider->move($message->remote_id, $action);
                $message->forceFill(['folder' => $action])->save();
        }
    }

    /** Apply or remove one label on one message. */
    public function setLabel(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'uuid'],
            'applied' => ['required', 'boolean'],
        ]);

        $message = $this->findMessage($request, $uuid);

        $label = MailLabel::where('user_id', $request->user()->id)
            ->where('uuid', $data['label'])
            ->firstOrFail();

        // Portal-only labels have nothing at the provider to write to.
        if (! $label->isLocalOnly()) {
            Mailbox::provider($message->account)
                ->setLabel($message->remote_id, $label->remote_id, $data['applied']);
        }

        $data['applied']
            ? $message->labels()->syncWithoutDetaching([$label->id])
            : $message->labels()->detach($label->id);

        return response()->json(['message' => $message->fresh('labels')->toRow()]);
    }

    /**
     * Create a portal-owned label for the Labels section. Provider defaults
     * are not mirrored here, users only see labels they create themselves.
     */
    public function createLabel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'tone' => ['required', 'string', 'in:'.implode(',', MailLabel::TONES)],
        ]);

        $user = $request->user();
        $account = Mailbox::requireAccountFor($user);
        $name = trim($data['name']);

        $exists = MailLabel::where('user_id', $user->id)
            ->where('is_system', false)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->exists();
        if ($exists) {
            return response()->json(['message' => 'You already have a label with that name.'], 422);
        }

        // Portal-owned labels only, the Labels section is for user-created
        // chips, not a mirror of the provider's default categories.
        $label = MailLabel::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'connected_account_id' => $account->id,
            'remote_id' => MailLabel::LOCAL_PREFIX.Str::uuid(),
            'name' => $name,
            'tone' => $data['tone'],
            'is_system' => false,
        ]);

        $label->messages_count = 0;

        return response()->json(['label' => $label->toRecord()], 201);
    }

    /** Rename and/or recolour a label. The colour is a portal concept; the name is pushed to the provider where possible. */
    public function updateLabel(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'tone' => ['sometimes', 'string', 'in:'.implode(',', MailLabel::TONES)],
        ]);

        $user = $request->user();

        $label = MailLabel::where('user_id', $user->id)
            ->where('is_system', false)
            ->where('uuid', $uuid)
            ->firstOrFail();

        if (isset($data['name'])) {
            $name = trim($data['name']);

            $exists = MailLabel::where('user_id', $user->id)
                ->where('is_system', false)
                ->where('id', '!=', $label->id)
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->exists();
            if ($exists) {
                return response()->json(['message' => 'You already have a label with that name.'], 422);
            }

            if ($name !== $label->name && ! $label->isLocalOnly()) {
                rescue(
                    fn () => Mailbox::provider($label->account)->renameLabel($label->remote_id, $name),
                    report: false,
                );
            }

            $label->name = $name;
        }

        if (isset($data['tone'])) {
            $label->tone = $data['tone'];
        }

        $label->save();
        $label->loadCount('messages');

        return response()->json(['label' => $label->toRecord()]);
    }

    /** Delete a label everywhere: pivot rows, the portal row, and (best effort) the provider. */
    public function deleteLabel(Request $request, string $uuid): JsonResponse
    {
        $label = MailLabel::where('user_id', $request->user()->id)
            ->where('is_system', false)
            ->where('uuid', $uuid)
            ->firstOrFail();

        if (! $label->isLocalOnly()) {
            // Best effort, a provider hiccup must not leave the label
            // undeletable in the portal. Gmail removes a deleted label from
            // its messages itself; Outlook keeps the category text on old
            // messages, which is also what Outlook itself does.
            rescue(
                fn () => Mailbox::provider($label->account)->deleteLabel($label->remote_id),
                report: false,
            );
        }

        $label->messages()->detach();
        $label->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Recipient typeahead for To / Cc / Bcc.
     *
     * Merges portal users, clients (staff only), expandable groups, and
     * everyone this mailbox has written to or heard from.
     */
    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        return response()->json([
            'suggestions' => RecipientSuggester::suggest(
                $request->user(),
                (string) ($data['q'] ?? ''),
            ),
        ]);
    }

    /** Send a message, optionally consuming a draft. */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', 'array', 'min:1'],
            'to.*.email' => ['required', 'email'],
            'to.*.name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'cc' => ['sometimes', 'array'],
            'cc.*.email' => ['required', 'email'],
            'bcc' => ['sometimes', 'array'],
            'bcc.*.email' => ['required', 'email'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:998'],
            'bodyHtml' => ['sometimes', 'nullable', 'string'],
            'draftId' => ['sometimes', 'nullable', 'string', 'uuid'],
            'inReplyTo' => ['sometimes', 'nullable', 'string', 'uuid'],
            'mode' => ['sometimes', 'string', 'in:new,reply,reply-all,forward'],
            'attachments' => ['sometimes', 'array', 'max:'.OutboundFiles::MAX_COUNT],
            'attachments.*.name' => ['required_with:attachments', 'string', 'max:255'],
            'attachments.*.mime' => ['sometimes', 'nullable', 'string', 'max:200'],
            'attachments.*.content' => ['required_with:attachments', 'string'],
        ]);

        $account = Mailbox::requireAccountFor($request->user());
        $provider = Mailbox::provider($account);

        $mode = $data['mode'] ?? 'new';
        $replyUuid = $data['inReplyTo'] ?? null;
        $original = null;

        // Older clients sent inReplyTo without a mode; that is a reply.
        if ($replyUuid && $mode === 'new') {
            $mode = 'reply';
        }

        $draft = null;
        if ($draftUuid = $data['draftId'] ?? null) {
            $draft = MailDraft::where('user_id', $request->user()->id)
                ->where('uuid', $draftUuid)
                ->first();
        }

        $payload = [
            'to' => $data['to'],
            'cc' => $data['cc'] ?? [],
            'bcc' => $data['bcc'] ?? [],
            'subject' => $data['subject'] ?? '',
            // A reply quoting an opened message carries authenticated
            // /portal/mail/attachments/ URLs only this session can load;
            // re-embed the bytes so they leave as real inline images.
            'bodyHtml' => OutboundImages::embed($account, $data['bodyHtml'] ?? ''),
            'mode' => $mode,
            'attachments' => OutboundFiles::fromRequest($data['attachments'] ?? []),
        ];

        // The original's provider id is what Gmail/Graph need to stamp
        // In-Reply-To / conversationIndex. Putting that id *in* those headers
        // (the previous behaviour) made every reply look like a new email.
        if ($replyUuid) {
            $original = $this->findMessage($request, $replyUuid);
            $payload['inReplyToRemoteId'] = $original->remote_id;
            if (in_array($mode, ['reply', 'reply-all'], true)) {
                $payload['threadId'] = $original->thread_id;
            }
        } elseif ($draft?->remote_id) {
            $payload['remoteDraftId'] = $draft->remote_id;
        }

        try {
            $sentId = $provider->send($payload);
        } catch (MailAuthException $e) {
            throw $e;
        } catch (\Throwable $e) {
            logger()->warning('mail: send failed', [
                'user' => $request->user()->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => $e->getMessage() !== ''
                    ? $e->getMessage()
                    : 'This message could not be sent.',
            ], 502);
        }

        rescue(fn () => MailCorrespondents::record($account, [[
            'from_email' => $account->email,
            'from_name' => $account->name,
            'to' => $data['to'],
            'cc' => $data['cc'] ?? [],
            'bcc' => $data['bcc'] ?? [],
            'sent_at' => now(),
        ]]), report: false);

        $draftRemoteId = $draft?->remote_id;
        if ($draft) {
            // A reply/forward mints a conversation draft at send time; the
            // autosaved standalone copy would otherwise linger in Outlook.
            $consumed = $payload['remoteDraftId'] ?? null;
            if ($draftRemoteId && $draftRemoteId !== $consumed) {
                rescue(fn () => $provider->deleteDraft($draftRemoteId), report: false);
            }

            $draft->delete();
        }

        $dropRemoteIds = array_values(array_unique(array_filter([
            $sentId,
            $payload['remoteDraftId'] ?? null,
            $draftRemoteId,
        ], fn ($id) => is_string($id) && $id !== '')));

        if ($dropRemoteIds !== []) {
            MailMessage::query()
                ->where('user_id', $request->user()->id)
                ->where('connected_account_id', $account->id)
                ->where('folder', 'draft')
                ->whereIn('remote_id', $dropRemoteIds)
                ->delete();
        }

        SyncMailbox::dispatch($account);

        $sentRow = $this->rememberSentMessage(
            $account,
            is_string($sentId) ? $sentId : '',
            $payload,
            $original,
        );

        return response()->json([
            'sent' => true,
            'message' => $sentRow
                ? ($this->withAvatars(collect([$sentRow]))[0] ?? null)
                : null,
        ]);
    }

    /**
     * Mirror a just-sent message locally so the conversation dropdown can
     * list it immediately. SyncMailbox still runs and will overwrite this
     * row with the provider's copy of the same remote id.
     */
    private function rememberSentMessage(
        ConnectedAccount $account,
        string $sentId,
        array $payload,
        ?MailMessage $original,
    ): ?MailMessage {
        if ($sentId === '') {
            return null;
        }

        $html = (string) ($payload['bodyHtml'] ?? '');
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/\s+/', ' ', $text);

        $message = [
            'remote_id' => $sentId,
            'thread_id' => $payload['threadId'] ?? $original?->thread_id,
            'folder' => 'sent',
            'subject' => $payload['subject'] ?? '',
            'snippet' => Str::limit($text, 180),
            'from_name' => DraftContent::cleanName($account->name),
            'from_email' => DraftContent::cleanName($account->email),
            'to' => $payload['to'] ?? [],
            'cc' => $payload['cc'] ?? [],
            'bcc' => $payload['bcc'] ?? [],
            'is_read' => true,
            'has_attachments' => ($payload['attachments'] ?? []) !== [],
            'body_html' => $html !== '' ? $html : null,
            'body_text' => $text !== '' ? $text : null,
            'sent_at' => time(),
        ];

        return rescue(
            fn () => (new MailSynchronizer($account))->ingest($message),
            report: false,
        );
    }

    /**
     * Compose templates this mailbox can start from: firm defaults plus the
     * signed-in person's own. capability:mail.use on this group is the gate.
     */
    public function composeTemplates(Request $request): JsonResponse
    {
        return response()->json([
            'templates' => ComposeTemplates::visibleTo($request->user())
                ->orderBy('name')
                ->get()
                ->map(fn (Template $t) => ComposeTemplates::mailboxRecord($t))
                ->values(),
        ]);
    }

    public function drafts(Request $request): JsonResponse
    {
        return response()->json([
            'drafts' => MailDraft::where('user_id', $request->user()->id)
                ->latest('updated_at')
                ->get()
                ->map->toRecord()
                ->values(),
        ]);
    }

    /** Autosave. Creates on first call, updates thereafter. */
    public function saveDraft(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['sometimes', 'nullable', 'string', 'uuid'],
            'to' => ['sometimes', 'array'],
            'cc' => ['sometimes', 'array'],
            'bcc' => ['sometimes', 'array'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:998'],
            'bodyHtml' => ['sometimes', 'nullable', 'string'],
            'mode' => ['sometimes', 'string', 'in:new,reply,reply-all,forward'],
            'inReplyTo' => ['sometimes', 'nullable', 'string'],
            'threadId' => ['sometimes', 'nullable', 'string'],
            'attachments' => ['sometimes', 'array', 'max:'.OutboundFiles::MAX_COUNT],
            'attachments.*.name' => ['required_with:attachments', 'string', 'max:255'],
            'attachments.*.mime' => ['sometimes', 'nullable', 'string', 'max:200'],
            'attachments.*.content' => ['required_with:attachments', 'string'],
        ]);

        $account = Mailbox::requireAccountFor($request->user());

        $draft = MailDraft::firstOrNew([
            'user_id' => $request->user()->id,
            'uuid' => $data['id'] ?? (string) Str::uuid(),
        ]);

        $draft->fill([
            'connected_account_id' => $account->id,
            'to' => $data['to'] ?? [],
            'cc' => $data['cc'] ?? [],
            'bcc' => $data['bcc'] ?? [],
            'subject' => $data['subject'] ?? null,
            'body_html' => $data['bodyHtml'] ?? null,
            'mode' => $data['mode'] ?? 'new',
            'in_reply_to' => $data['inReplyTo'] ?? null,
            'thread_id' => $data['threadId'] ?? null,
        ]);

        if (! $draft->exists) {
            $draft->user_id = $request->user()->id;
        }

        $draft->save();

        $signatures = DraftContent::signaturesFromPreferences($request->user()->preferences ?? []);
        $files = OutboundFiles::fromRequest($data['attachments'] ?? []);
        $payload = [
            'to' => $draft->to ?? [],
            'cc' => $draft->cc ?? [],
            'bcc' => $draft->bcc ?? [],
            'subject' => $draft->subject ?? '',
            'bodyHtml' => $draft->body_html ?? '',
            'mode' => $draft->mode ?? 'new',
            'threadId' => $draft->thread_id,
            'attachments' => $files,
        ];

        // A blank window (signature only) must not become an Outlook/Gmail
        // Drafts-folder message — those sync back as sender-less list rows.
        // Once the user has typed a recipient, subject, or real body, or a
        // remote draft already exists, keep the provider in step.
        if ($draft->remote_id || ! DraftContent::isBlank($payload, $signatures)) {
            try {
                $existingRemote = $draft->remote_id;
                $remoteId = Mailbox::provider($account)->saveDraft(
                    $payload + ['skipInlineAttach' => filled($existingRemote)],
                    $existingRemote ?: null,
                );

                if ($remoteId !== '' && $remoteId !== $existingRemote) {
                    $draft->remote_id = $remoteId;
                    $draft->save();
                }
            } catch (\Throwable $e) {
                logger()->warning('mail: provider draft save failed', [
                    'draft' => $draft->uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(['draft' => $draft->toRecord()]);
    }

    /**
     * Open a Drafts-folder message in compose, reusing the Outlook/Gmail
     * draft so a later send does not mint a second copy.
     */
    public function continueDraft(Request $request, string $uuid): JsonResponse
    {
        $message = $this->findMessage($request, $uuid);
        abort_unless($message->folder === 'draft', 422, 'Only drafts can be continued.');

        $this->hydrate($message);

        $draft = MailDraft::query()
            ->where('user_id', $request->user()->id)
            ->where('remote_id', $message->remote_id)
            ->first();

        $fromMessage = [
            'to' => $message->to ?? [],
            'cc' => $message->cc ?? [],
            'bcc' => $message->bcc ?? [],
            'subject' => $message->subject,
            'body_html' => $message->body_html ?: $message->body_text,
            'thread_id' => $message->thread_id,
        ];

        if (! $draft) {
            $draft = new MailDraft([
                'uuid' => (string) Str::uuid(),
                'user_id' => $request->user()->id,
                'connected_account_id' => $message->connected_account_id,
                'remote_id' => $message->remote_id,
                'mode' => 'new',
            ]);
            $draft->fill($fromMessage);
        } else {
            // Autosave is newer than the last sync; only fill blanks from the
            // mirrored row so a lagging listing cannot wipe To / subject.
            $draft->fill([
                'to' => ($draft->to ?: []) !== [] ? $draft->to : $fromMessage['to'],
                'cc' => ($draft->cc ?: []) !== [] ? $draft->cc : $fromMessage['cc'],
                'bcc' => ($draft->bcc ?: []) !== [] ? $draft->bcc : $fromMessage['bcc'],
                'subject' => filled($draft->subject) ? $draft->subject : $fromMessage['subject'],
                'body_html' => filled($draft->body_html) ? $draft->body_html : $fromMessage['body_html'],
                'thread_id' => $draft->thread_id ?: $fromMessage['thread_id'],
            ]);
        }
        $draft->save();

        return response()->json([
            'draft' => $draft->toRecord() + [
                'attachments' => $this->draftFilePayload($message),
            ],
        ]);
    }

    /**
     * Non-inline files on a Drafts-folder message, as the composer posts them.
     *
     * @return list<array{name: string, mime: string, content: string, size: int}>
     */
    private function draftFilePayload(MailMessage $message): array
    {
        if (! $message->relationLoaded('attachments')) {
            $message->load('attachments');
        }

        $out = [];
        foreach ($message->attachments as $attachment) {
            if ($attachment->is_inline || ! $attachment->remote_id) {
                continue;
            }
            try {
                $bytes = Mailbox::provider($message->account)
                    ->getAttachment($message->remote_id, $attachment->remote_id);
            } catch (\Throwable $e) {
                logger()->warning('mail: draft attachment download failed', [
                    'attachment_uuid' => $attachment->uuid,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }
            if ($bytes === '') {
                continue;
            }
            $out[] = [
                'name' => $attachment->filename,
                'mime' => $attachment->mime_type ?: 'application/octet-stream',
                'content' => base64_encode($bytes),
                'size' => strlen($bytes),
            ];
        }

        return $out;
    }

    public function deleteDraft(Request $request, string $uuid): JsonResponse
    {
        $draft = MailDraft::where('user_id', $request->user()->id)
            ->where('uuid', $uuid)
            ->firstOrFail();

        if ($draft->remote_id) {
            rescue(
                fn () => Mailbox::provider($draft->account)->deleteDraft($draft->remote_id),
                report: false
            );
        }

        $draft->delete();

        return response()->json(['deleted' => true]);
    }

    /** Streams attachment bytes straight from the provider. */
    /**
     * Save a copy of an email attachment into a folder of the document
     * library. The bytes are fetched from the mailbox the same way a
     * download is, and filed through the same checks an upload gets.
     */
    public function saveAttachment(Request $request, string $uuid): JsonResponse
    {
        $attachment = MailAttachment::where('uuid', $uuid)->firstOrFail();
        $message = $attachment->message;

        abort_unless($message && $message->user_id === $request->user()->id, 404);

        $data = $request->validate(['folderId' => ['required', 'string', 'max:64']]);
        $folder = Folder::query()->where('uuid', $data['folderId'])->firstOrFail();

        try {
            $bytes = Mailbox::provider($message->account)
                ->getAttachment($message->remote_id, $attachment->remote_id);
        } catch (\Throwable $e) {
            logger()->error('mail: attachment save failed', [
                'attachment_uuid' => $attachment->uuid,
                'error' => $e->getMessage(),
            ]);

            abort(502, 'This attachment could not be fetched from the mail provider.');
        }

        // Nothing came back (a linked or cloud attachment has no bytes to hand
        // over): say so, rather than filing an empty file and calling it saved.
        if ((string) $bytes === '') {
            abort(502, 'The mail provider did not send this attachment’s contents. Download it and upload it instead.');
        }

        // The column is `filename`; reading `name` (which does not exist) saved
        // every attachment as "Attachment", with no extension to keep its type.
        $name = (string) ($attachment->filename ?: 'Attachment');
        $scratch = \App\Support\Files\Vault::scratchFromBytes((string) $bytes, pathinfo($name, PATHINFO_EXTENSION));

        try {
            $file = \App\Support\Files\SaveToFolder::fromPath($request->user(), $folder, $scratch, $name, 'mail');
        } catch (\App\Support\Files\FileValidationException $e) {
            abort(422, $e->getMessage());
        } finally {
            \App\Support\Files\Vault::cleanupLocalCopy($scratch);
        }

        return response()->json([
            'file' => ['id' => $file->uuid, 'name' => $file->name],
            'folder' => ['id' => $folder->uuid, 'name' => $folder->name],
        ], 201);
    }

    public function attachment(Request $request, string $uuid): SymfonyResponse
    {
        $attachment = MailAttachment::where('uuid', $uuid)->firstOrFail();
        $message = $attachment->message;

        abort_unless($message && $message->user_id === $request->user()->id, 404);

        try {
            $bytes = Mailbox::provider($message->account)
                ->getAttachment($message->remote_id, $attachment->remote_id);
        } catch (\Throwable $e) {
            logger()->error('mail: attachment download failed', [
                'attachment_uuid' => $attachment->uuid,
                'message_uuid' => $message->uuid,
                'error' => $e->getMessage(),
            ]);

            abort(502, 'This attachment could not be downloaded from the mail provider.');
        }

        $mime = $attachment->mime_type ?: 'application/octet-stream';

        // Viewing is opt-in and limited to types a browser renders safely, so
        // an attachment can be previewed instead of only downloaded. Anything
        // else always downloads rather than being handed to the browser to
        // interpret in our origin.
        //
        // SVG is the exception that has to be earned: it is a document that can
        // carry script and external references, not an inert picture, so it is
        // only served inline after being stripped down, see sanitizeSvg().
        $isSvg = $mime === 'image/svg+xml';

        $viewable = str_starts_with($mime, 'image/')
            || str_starts_with($mime, 'audio/')
            || str_starts_with($mime, 'video/')
            || $mime === 'application/pdf'
            || $mime === 'text/plain'
            || $mime === 'text/csv';

        if ($request->boolean('inline') && $viewable) {
            if ($isSvg) {
                $bytes = self::sanitizeSvg($bytes);
            }

            return response($bytes, 200, [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="'.addslashes($attachment->filename).'"',
                'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; object-src 'none'; script-src 'none'",
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        return response()->streamDownload(
            fn () => print ($bytes),
            $attachment->filename,
            ['Content-Type' => $mime],
        );
    }

    /**
     * The live-mail check behind the page's five-second timer.
     *
     * Kept separate from the full sync so it can never inherit its cost: one
     * inbox request, no cursor movement, and a failure that reports itself
     * without turning into a 500 on a timer.
     */
    private function quickSync(Request $request, ConnectedAccount $account): JsonResponse
    {
        try {
            $written = new MailSynchronizer($account)->quickCheck();
        } catch (MailAuthException $e) {
            // A dead grant still has to surface as the reconnect prompt, even
            // on the background timer, otherwise the mailbox silently stops
            // receiving and nothing on screen says why.
            throw $e;
        } catch (\Throwable $e) {
            logger()->warning('mail: live check failed', [
                'account' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['synced' => 0, 'fast' => true, 'error' => 'unavailable']);
        }

        return response()->json([
            'synced' => $written,
            'fast' => true,
            // Always included: two indexed local count queries, and the price
            // of skipping them was sidebar badges that only refreshed on a
            // full reload. Reads/moves made in Gmail or Outlook change counts
            // without changing this page's list, so the poll is the only
            // thing keeping the numbers honest.
            'folders' => $this->folderCounts($request->user()->id),
        ]);
    }

    /**
     * Strip the executable parts out of an SVG so it can be previewed.
     *
     * An SVG is a document, not a picture: it can carry <script>, event
     * handlers, <foreignObject> with arbitrary HTML, and external references
     * that phone home. Served from our own origin those would run as us, so a
     * sender could get script execution just by attaching a logo. The response
     * also carries `script-src 'none'`, this is the belt to that CSP's braces,
     * because a Content-Security-Policy is only as good as the browser reading it.
     *
     * Deliberately a whitelist-shaped strip rather than a full parse: anything
     * that survives is inert markup, and a malformed SVG simply renders as
     * nothing rather than being handed through intact.
     */
    private static function sanitizeSvg(string $svg): string
    {
        // Elements that can execute, embed, or fetch.
        $svg = preg_replace(
            '#<\s*(script|foreignObject|iframe|embed|object|use|image|audio|video|animate|set|handler)\b[^>]*>.*?<\s*/\s*\1\s*>#is',
            '',
            $svg
        ) ?? '';

        // …and their self-closing forms, which the pair above cannot match.
        $svg = preg_replace(
            '#<\s*(script|foreignObject|iframe|embed|object|use|image|animate|set|handler)\b[^>]*/?>#is',
            '',
            $svg
        ) ?? '';

        // Inline event handlers: on* on any element.
        $svg = preg_replace('#\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#is', '', $svg) ?? '';

        // javascript:/data: URLs in href, xlink:href and style.
        $svg = preg_replace(
            '#(href|xlink:href|src)\s*=\s*(?:"\s*(?:javascript|data|vbscript):[^"]*"|\'\s*(?:javascript|data|vbscript):[^\']*\')#is',
            '',
            $svg
        ) ?? '';

        // CSS can fetch too, url() in a style attribute or <style> block.
        return preg_replace('#(?:@import|expression\s*\(|url\s*\(\s*["\']?\s*(?:https?:|//|javascript:))#is', '', $svg) ?? '';
    }

    /**
     * Manual "Sync now" from the settings panel (and the email page refresh).
     *
     * Queues the full folder walk so a large mailbox cannot 504 the request.
     * Probes the grant first so a dead token still surfaces as the reconnect
     * prompt immediately — waiting for the worker would only show "Synced 0".
     */
    public function sync(Request $request): JsonResponse
    {
        $account = Mailbox::requireAccountFor($request->user());

        // The page's live-mail timer asks for the fast path: one request
        // against the inbox rather than a walk of every folder. A full pass
        // cannot run every five seconds, it is still going when the next one
        // starts, so asking for one here would defeat the point.
        if ($request->boolean('fast')) {
            return $this->quickSync($request, $account);
        }

        // Minting an access token is the whole check — a revoked grant throws
        // MailAuthException here (rendered as 409 reconnect) before anything
        // is queued. Without this, an async worker would swallow the failure
        // and the settings button would report "Synced 0 messages".
        MailTokens::accessToken($account);

        // SyncMailbox is unique per mailbox, so the ~1-minute poll, the
        // mail:sync-all scheduler and the "Sync now" button all collapse into
        // one queued run. The fast path above still pulls new inbox mail in
        // live on every tick, so the page stays current without blocking on
        // the heavy pass.
        SyncMailbox::dispatch($account);

        return response()->json([
            'synced' => 0,
            'queued' => true,
            'folders' => $this->folderCounts($request->user()->id),
            'syncedAt' => $account->fresh()->mail_synced_at?->toIso8601String(),
        ]);
    }

    /** Mailbox settings: which account, and whether mail sync is on. */
    public function settings(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            // Mailboxes only: an Apple sign-in has no mail to offer.
            'accounts' => $user->connectedAccounts()
                ->whereIn('provider', ['google', 'microsoft'])
                ->get()
                ->map(fn ($account): array => [
                    'provider' => $account->provider,
                    'email' => $account->email,
                    'name' => $account->name,
                    'syncEnabled' => (bool) $account->sync_email,
                    'canWrite' => $account->canWriteMail(),
                    'status' => $account->mail_status,
                    'error' => $account->mail_error,
                    'syncedAt' => $account->mail_synced_at?->toIso8601String(),
                ])
                ->values(),
            'preferences' => $this->mailPreferences($user->preferences ?? []),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['sometimes', 'string', 'in:google,microsoft'],
            'syncEnabled' => ['sometimes', 'boolean'],
            'preferences' => ['sometimes', 'array'],
            // Room for a few full-resolution logo data-URIs inside HTML signatures.
            'preferences.signature' => ['sometimes', 'nullable', 'string', 'max:'.SignatureImporter::MAX_LENGTH],
            'preferences.activeSignatureId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'preferences.signatures' => ['sometimes', 'array', 'max:10'],
            'preferences.signatures.*.id' => ['required', 'string', 'max:64'],
            'preferences.signatures.*.name' => ['required', 'string', 'max:80'],
            'preferences.signatures.*.html' => ['nullable', 'string', 'max:'.SignatureImporter::MAX_LENGTH],
            'preferences.readReceipts' => ['sometimes', 'boolean'],
            'preferences.conversationView' => ['sometimes', 'boolean'],
            'preferences.previewPane' => ['sometimes', 'boolean'],
            'preferences.undoSendSeconds' => ['sometimes', 'integer', 'min:0', 'max:30'],
            'preferences.sidebarMode' => ['sometimes', 'string', 'in:full,icons,hidden'],
            'preferences.layout' => ['sometimes', 'string', 'in:split,single'],
            'preferences.inboxCategories' => ['sometimes', 'array'],
            'preferences.inboxCategories.*' => ['string', 'in:'.implode(',', self::INBOX_CATEGORIES)],
            'preferences.showInboxCategories' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        if (isset($data['provider'], $data['syncEnabled'])) {
            $account = $user->connectedAccounts()
                ->where('provider', $data['provider'])
                ->firstOrFail();

            $account->forceFill(['sync_email' => $data['syncEnabled']])->save();

            if ($data['syncEnabled']) {
                rescue(function () use ($account) {
                    SyncMailbox::dispatch($account);

                    // Re-enabling sync re-enters the pipeline: a mailbox seen
                    // before completes analysis in seconds (history is kept,
                    // duplicates prevented by message-id upsert); a new one
                    // starts its background import.
                    AnalyzeMailbox::start($account);
                    ChangeNotifications::ensureMail($account);
                }, report: false);
            } else {
                rescue(fn () => ChangeNotifications::releaseMail($account), report: false);
            }
        }

        if (isset($data['preferences'])) {
            $current = $user->preferences ?? [];

            // Merge the incoming keys *onto what is stored* before normalising.
            // Normalising the payload on its own fills every absent key with
            // its default, so saving one preference silently reset the rest.
            // Pass the request keys separately so a blur-save of `signature`
            // alone can update the active library entry without looking like
            // a full library rewrite.
            $current['mail'] = $this->mailPreferences(
                array_merge($current['mail'] ?? [], $data['preferences']),
                raw: true,
                incoming: $data['preferences'],
            );

            $user->forceFill(['preferences' => $current])->save();
        }

        return $this->settings($request);
    }

    /**
     * Collect distinct signatures from the mailbox and return them so the
     * user can pick. Nothing is written until they confirm one.
     */
    public function importSignature(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            $account = Mailbox::requireAccountFor($user);
        } catch (MailAuthException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $importer = SignatureImporter::for($account);
        $choices = $importer->choices();
        $hint = $importer->reconnectHint();

        if ($choices === []) {
            return response()->json([
                'message' => $hint ?? 'No signature was found in this mailbox yet. Send a few messages with your signature, sync mail, then try again.',
                'reconnect' => $hint !== null,
                'choices' => [],
                'signature' => null,
                'preferences' => $this->mailPreferences($user->preferences ?? []),
            ], 422);
        }

        return response()->json([
            'choices' => $choices,
            // Sent-mail guesses are on offer, but the signature saved in the
            // mailbox itself needs a broader grant; the chooser says so.
            'reconnect' => $hint !== null,
            'preferences' => $this->mailPreferences($user->preferences ?? []),
        ]);
    }

    /**
     * Save the signature the user picked from the import chooser.
     */
    public function applyImportedSignature(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            $account = Mailbox::requireAccountFor($user);
        } catch (MailAuthException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $data = $request->validate([
            'html' => ['required', 'string', 'max:'.SignatureImporter::MAX_LENGTH],
            'name' => ['nullable', 'string', 'max:80'],
        ]);

        $html = SignatureImporter::for($account)->clean($data['html']);
        if ($html === '') {
            return response()->json([
                'message' => 'That signature could not be used. Pick another, or paste it into the editor.',
            ], 422);
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $name = match ($account->provider) {
                'microsoft' => 'Default From Outlook',
                'google' => 'Default From Gmail',
                default => 'Default From Mailbox',
            };
        }

        $current = $user->preferences ?? [];
        $mail = $this->mailPreferences($current['mail'] ?? [], raw: true);
        $signatures = $mail['signatures'];
        $importedId = null;

        foreach ($signatures as $index => $entry) {
            $entryName = (string) ($entry['name'] ?? '');
            if ($entryName !== $name && ! $this->isMailboxImportName($entryName)) {
                continue;
            }
            $signatures[$index]['html'] = $html;
            $signatures[$index]['name'] = $name;
            $importedId = $entry['id'];
            break;
        }

        if ($importedId === null) {
            if (count($signatures) >= 10) {
                $last = count($signatures) - 1;
                $signatures[$last]['html'] = $html;
                $signatures[$last]['name'] = $name;
                $importedId = $signatures[$last]['id'];
            } else {
                $importedId = (string) Str::uuid();
                $signatures[] = [
                    'id' => $importedId,
                    'name' => $name,
                    'html' => $html,
                ];
            }
        }

        $payload = [
            'signatures' => $signatures,
            'activeSignatureId' => $importedId,
            'signature' => $html,
        ];
        $current['mail'] = $this->mailPreferences(
            array_merge($mail, $payload),
            raw: true,
            incoming: $payload,
        );
        $user->forceFill(['preferences' => $current])->save();

        return response()->json([
            'signature' => $html,
            'preferences' => $this->mailPreferences($user->fresh()->preferences ?? []),
        ]);
    }

    private function isMailboxImportName(string $name): bool
    {
        if (in_array($name, [
            'Imported',
            'Default From Outlook',
            'Default From Gmail',
            'Default From Mailbox',
        ], true)) {
            return true;
        }

        return str_starts_with($name, 'Outlook ·')
            || str_starts_with($name, 'From sent mail')
            || str_starts_with($name, 'Gmail ·');
    }

    /** Inbox category strips the reader may switch on, beyond Inbox itself. */
    public const INBOX_CATEGORIES = ['important', 'starred', 'pinned'];

    /** Mail preference defaults, kept alongside the rest in users.preferences. */
    private function mailPreferences(array $stored, bool $raw = false, ?array $incoming = null): array
    {
        $defaults = [
            'signature' => '',
            // Named signatures the user can switch between. `signature` stays
            // the active HTML so compose and older clients keep working.
            'signatures' => [],
            'activeSignatureId' => null,
            'readReceipts' => false,
            'conversationView' => true,
            'previewPane' => true,
            'undoSendSeconds' => 5,
            // Hidden by default so the folder list is off until they open it.
            'sidebarMode' => 'hidden',
            // Split keeps folders, list and message on screen together; single
            // gives the list the full width and opens messages over it.
            'layout' => 'split',
            // Which category tabs sit above the inbox, in the order shown.
            'inboxCategories' => self::INBOX_CATEGORIES,
            'showInboxCategories' => true,
        ];

        $source = $raw ? $stored : ($stored['mail'] ?? []);
        $merged = array_merge($defaults, array_intersect_key($source, $defaults));

        // A stored value from an older client (or a hand-edited row) must never
        // put the UI into a state it has no rendering for.
        if (! in_array($merged['sidebarMode'], ['full', 'icons', 'hidden'], true)) {
            $merged['sidebarMode'] = 'hidden';
        }
        if (! in_array($merged['layout'], ['split', 'single'], true)) {
            $merged['layout'] = 'split';
        }
        $merged['inboxCategories'] = collect((array) $merged['inboxCategories'])
            ->filter(fn ($id) => in_array($id, self::INBOX_CATEGORIES, true))
            ->unique()
            ->values()
            ->all();

        return $this->normalizeSignatureLibrary($merged, $incoming);
    }

    /**
     * Keep the signature library coherent with the active HTML field.
     *
     * Older clients only knew `signature`. Newer ones manage `signatures[]`
     * and `activeSignatureId`. Either shape can arrive on a save; this makes
     * both views agree before anything is stored.
     *
     * @param  array<string, mixed>  $merged
     * @param  array<string, mixed>|null  $incoming  Keys actually sent on this request
     * @return array<string, mixed>
     */
    private function normalizeSignatureLibrary(array $merged, ?array $incoming = null): array
    {
        // On reads, never treat the mirrored `signature` string as an edit of
        // the active library entry, only real request payloads should do that.
        $hadLibrary = $incoming === null ? true : array_key_exists('signatures', $incoming);
        $hadActiveHtml = $incoming !== null && array_key_exists('signature', $incoming);

        $signatures = collect($merged['signatures'] ?? [])
            ->filter(fn ($entry) => is_array($entry) && is_string($entry['id'] ?? null) && $entry['id'] !== '')
            ->map(function (array $entry): array {
                $name = trim((string) ($entry['name'] ?? 'Signature'));

                return [
                    'id' => (string) $entry['id'],
                    'name' => $name !== '' ? mb_substr($name, 0, 80) : 'Signature',
                    'html' => $this->clipSignatureHtml((string) ($entry['html'] ?? '')),
                ];
            })
            ->take(10)
            ->values()
            ->all();

        // A legacy single-string signature becomes the first library entry.
        if ($signatures === [] && trim((string) ($merged['signature'] ?? '')) !== '') {
            $signatures[] = [
                'id' => (string) Str::uuid(),
                'name' => 'Signature',
                'html' => $this->clipSignatureHtml((string) $merged['signature']),
            ];
        }

        $activeId = is_string($merged['activeSignatureId'] ?? null)
            ? $merged['activeSignatureId']
            : null;

        $ids = collect($signatures)->pluck('id');
        if (! $activeId || ! $ids->contains($activeId)) {
            $activeId = $signatures[0]['id'] ?? null;
        }

        // Editor blur saves only `signature`. Mirror that into the active entry
        // unless the request already supplied a full library.
        if (! $hadLibrary && $hadActiveHtml && $activeId !== null) {
            foreach ($signatures as $index => $entry) {
                if ($entry['id'] === $activeId) {
                    $signatures[$index]['html'] = $this->clipSignatureHtml((string) ($merged['signature'] ?? ''));
                    break;
                }
            }
        }

        $activeHtml = '';
        foreach ($signatures as $entry) {
            if ($entry['id'] === $activeId) {
                $activeHtml = $entry['html'];
                break;
            }
        }

        $merged['signatures'] = $signatures;
        $merged['activeSignatureId'] = $activeId;
        $merged['signature'] = $activeHtml;

        return $merged;
    }

    /**
     * A signature on its way into `users.preferences`.
     *
     * Pictures go to object storage first and leave a URL behind, so the
     * column keeps settings rather than megabytes of base64 (see
     * {@see SignatureImages}). Every save path — the editor's blur save, a
     * full library write, the importer's chosen signature — arrives here,
     * which is why the upload belongs at this one point and not at each of
     * them. The length cap then applies to what is actually stored.
     */
    private function clipSignatureHtml(string $html): string
    {
        return mb_substr(SignatureImages::store($html), 0, SignatureImporter::MAX_LENGTH);
    }

    /**
     * Unread counts drive the sidebar badges; Drafts shows a total instead,
     * since an unread draft is not a thing.
     *
     * @return array<string, array{total: int, unread: int}>
     */
    private function folderCounts(int $userId): array
    {
        // Every badge on the sidebar answers from one pass over the mailbox.
        //
        // This used to be five aggregations: one grouped by folder, one per
        // flag view, one for snoozed. Each scanned the same rows with a
        // different predicate, and the email page asks for them every 30
        // seconds per signed-in person, so twenty open tabs meant a hundred
        // full-mailbox aggregations a minute. The predicates are cheap; the
        // scan is what costs. Folding them into conditional sums leaves the
        // numbers identical and live, and reads the rows once.
        $flags = '';
        foreach (self::VIRTUAL_FOLDER_COLUMNS as $view => $column) {
            // Flag views cut across folders but match the listing's scope:
            // no trash, spam or drafts, and nothing currently snoozed.
            $visible = "{$column} and folder not in ('trash', 'spam', 'draft') and snoozed_until is null";
            $flags .= ", sum(case when {$visible} then 1 else 0 end) as {$view}_total";
            $flags .= ", sum(case when {$visible} and not is_read then 1 else 0 end) as {$view}_unread";
        }

        // Snoozed mail is hidden from its real folder, so it must not badge
        // it either, an Inbox count including invisible rows reads as a bug.
        $rows = MailMessage::query()
            ->selectRaw(
                'folder'
                .', sum(case when snoozed_until is null then 1 else 0 end) as total'
                .', sum(case when snoozed_until is null and not is_read then 1 else 0 end) as unread'
                .', sum(case when snoozed_until is not null then 1 else 0 end) as snoozed_total'
                .', sum(case when snoozed_until is not null and not is_read then 1 else 0 end) as snoozed_unread'
                .$flags
            )
            ->where('user_id', $userId)
            ->groupBy('folder')
            ->get()
            ->keyBy('folder');

        $counts = [];

        foreach (Mailbox::FOLDERS as $folder) {
            $row = $rows->get($folder);

            $counts[$folder] = [
                'total' => (int) ($row->total ?? 0),
                'unread' => (int) ($row->unread ?? 0),
            ];
        }

        // The flag views and Snoozed span every folder, so their totals are
        // the per-folder sums added up.
        foreach ([...array_keys(self::VIRTUAL_FOLDER_COLUMNS), 'snoozed'] as $view) {
            $counts[$view] = [
                'total' => (int) $rows->sum(fn ($row) => (int) $row->{$view.'_total'}),
                'unread' => (int) $rows->sum(fn ($row) => (int) $row->{$view.'_unread'}),
            ];
        }

        return $counts;
    }

    /**
     * Provider-side search, so hits are not limited to what has synced. The
     * results are mapped back onto local rows where they exist so the UI gets
     * consistent uuids and label chips.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Two searches, one answer: the mirrored mailbox is matched here by
     * subject, sender and preview text, and the provider is asked for its
     * own full-text hits. The union is what comes back, newest first.
     *
     * The mirror goes first because it is always there. Provider search is
     * a live call against a token that may have expired, a mailbox still
     * backfilling, or a Graph tenant that rate-limits `$search`; when it
     * fails the reader should still see the mail that is already here rather
     * than "No results" for a subject that is sitting in their inbox. A
     * provider hit that has never been synced has no uuid to open it by, so
     * it is skipped rather than rendered as an unopenable row.
     */
    private function search(Request $request, string $query, int $limit = self::SEARCH_LIMIT, bool $live = true): array
    {
        $account = Mailbox::requireAccountFor($request->user());

        $local = $this->searchMirror($account, $query, $limit);

        $hits = [];
        if ($live) {
            try {
                $hits = Mailbox::provider($account)->search($query, $limit);
            } catch (\Throwable $e) {
                Log::info('Provider mail search failed; answering from the mirror only.', [
                    'account' => $account->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $remoteIds = collect($hits)
            ->pluck('remote_id')
            ->filter()
            ->reject(fn ($id) => $local->contains(fn (MailMessage $m) => $m->remote_id === $id))
            ->values()
            ->all();

        // Graph's $search spans Deleted Items and Junk; the mirror's half
        // skips them, so the provider's half does too.
        $remote = $remoteIds === [] ? collect() : MailMessage::query()
            ->with(['labels', 'attachments'])
            ->where('connected_account_id', $account->id)
            ->whereIn('remote_id', $remoteIds)
            ->whereNotIn('folder', ['spam', 'trash'])
            ->get();

        $messages = $local->concat($remote)
            ->unique('uuid')
            ->sortByDesc(fn (MailMessage $m) => $m->sent_at?->getTimestamp() ?? 0)
            ->values();

        // Conversation view folds a thread to its newest match, as the
        // listing folds a folder; otherwise every "Re:" is its own row with
        // the same expand arrow onto the same siblings.
        if ($this->mailPreferences($request->user()->preferences ?? [])['conversationView']) {
            $messages = $messages
                ->unique(fn (MailMessage $m) => $m->thread_id ?: 'msg:'.$m->id)
                ->values();
        }

        return $this->withAvatars($messages->take($limit)->values());
    }

    /**
     * The mirror's side of a search. Every word must appear somewhere in the
     * subject, the sender's name or address, or the preview text; the body is
     * left to the provider, whose index is built for it. Spam and Trash are
     * skipped, as Gmail's own search skips them. Scoped to the user, as the
     * listing is, so someone with two mailboxes connected searches both.
     *
     * @return Collection<int, MailMessage>
     */
    private function searchMirror(ConnectedAccount $account, string $query, int $limit): Collection
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return collect();
        }

        $builder = MailMessage::query()
            ->with(['labels', 'attachments'])
            ->where('user_id', $account->user_id)
            ->whereNotIn('folder', ['spam', 'trash']);

        foreach ($words as $word) {
            // `\` is the escape character on both Postgres and SQLite once it
            // is named, so a literal % or _ in the query matches itself.
            $like = '%'.addcslashes($word, '%_\\').'%';

            $builder->where(function (Builder $any) use ($like) {
                foreach (['subject', 'from_name', 'from_email', 'snippet'] as $column) {
                    $any->orWhereRaw("lower({$column}) like ? escape '\\'", [$like]);
                }
            });
        }

        return $builder
            ->orderByDesc('sent_at')
            ->limit($limit)
            ->get();
    }

    private function findMessage(Request $request, string $uuid): MailMessage
    {
        return MailMessage::query()
            ->where('user_id', $request->user()->id)
            ->where('uuid', $uuid)
            ->firstOrFail();
    }
}
