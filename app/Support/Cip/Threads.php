<?php

namespace App\Support\Cip;

use App\Events\CipThreadChanged;
use App\Events\MessageDeleted;
use App\Models\CipApplication;
use App\Models\CipApplicationMessage;
use App\Models\CipApplicationMessageReaction;
use App\Models\CipApplicationMessageRead;
use App\Models\CipApplicationMessageReceipt;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Companies\ContactIdentity;
use App\Support\Companies\NotificationEmail;
use App\Support\Mail\Deliveries;
use App\Support\Mail\Postcards;
use App\Support\Messaging\Broadcaster;
use App\Support\Messaging\ClientConversations;
use App\Support\Messaging\Mentions;
use App\Support\Messaging\MessagingPresenter;
use App\Support\Notifications\Notifier;
use App\Support\Realtime\Live;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The application messaging centre (section 24).
 *
 * One thread per file, two lanes on the row. Internal notes are filtered
 * out of every read the provider side makes. Provider messages replace the
 * email side-channel: one postcard per other-side mailbox, a bell for portal
 * accounts, and a realtime signal that never carries the body.
 */
class Threads
{
    public const MAX_LENGTH = 4000;

    /** How long the author may correct a message after they sent it. */
    public const EDIT_WINDOW_MINUTES = 15;

    public const PROVIDER_LABEL = 'Service provider';

    public static function canPostInternal(?User $user): bool
    {
        return $user !== null && Role::isStaff($user);
    }

    /**
     * @return list<string>
     */
    public static function lanesFor(?User $user): array
    {
        return self::canPostInternal($user)
            ? [CipApplicationMessage::LANE_INTERNAL, CipApplicationMessage::LANE_PROVIDER]
            : [CipApplicationMessage::LANE_PROVIDER];
    }

    /**
     * Tell open threads to refetch. A dead realtime server must not fail
     * the write that just landed, including a status change filing its note.
     */
    private static function signal(CipApplication $application, string $action): void
    {
        Broadcaster::signal(new CipThreadChanged($application, $action));
    }

    public static function create(CipApplication $application, User $author, string $body, string $lane, ?string $replyTo = null): CipApplicationMessage
    {
        $body = trim($body);
        $lane = self::normaliseLane($lane, $author);

        if ($body === '') {
            throw ValidationException::withMessages([
                'body' => 'A message can’t be empty.',
            ]);
        }

        if ($lane === CipApplicationMessage::LANE_INTERNAL && ! self::canPostInternal($author)) {
            throw ValidationException::withMessages([
                'lane' => 'Internal notes are staff only.',
            ]);
        }

        $parent = self::resolveReply($application, $author, $replyTo, $lane);

        $application->loadMissing('provider');
        $stamp = ContactIdentity::stamp($author, $application->provider?->company_id);

        $message = CipApplicationMessage::create([
            'application_id' => $application->id,
            'author_id' => $author->id,
            'company_member_id' => $stamp['company_member_id'],
            'author_name' => $stamp['actor_name'] ?: $author->name,
            'lane' => $lane,
            'reply_to_id' => $parent?->id,
            'body' => $body,
        ]);

        /*
         * The message is filed. Nothing after this line may turn that into an
         * error: a case chat that cannot be opened, a mailbox that refuses a
         * postcard, a push service that is down — each of those used to
         * answer the Send with a server error for a message that had in fact
         * been saved, and the natural thing to do then is press Send again,
         * which filed it twice. Each step is tried on its own, and what fails
         * is reported to the log, not to the person who wrote it.
         */
        $steps = [
            'read' => fn () => self::markRead($application, $author, $message->id),
            // Into the case chat first, so the notification can open that chat.
            'mirror' => fn () => self::mirrorToCaseChat($message),
            'announce' => fn () => self::announce($application, $message, $author),
            'signal' => fn () => self::signal($application, 'created'),
            'live' => function () use ($application, $message, $author) {
                Live::staff(Live::CIP);
                Live::users(Live::CIP, self::recipientUserIds($application, $message, $author));
            },
        ];

        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                report($e);
                \Illuminate\Support\Facades\Log::warning('cip thread: a step after saving a message failed', [
                    'step' => $name,
                    'message' => $message->uuid,
                    'application' => $application->uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $message;
    }

    /**
     * The application a case chat belongs to.
     */
    public static function applicationForConversation(Conversation $conversation): ?CipApplication
    {
        if ($conversation->cip_application_id) {
            $found = CipApplication::query()->find($conversation->cip_application_id);
            if ($found) {
                return $found;
            }
        }

        if (! $conversation->client_id) {
            return null;
        }

        return CipApplication::query()
            ->where('client_id', $conversation->client_id)
            ->latest('id')
            ->first();
    }

    /**
     * A line written in the case chat that the file could not take as text.
     *
     * Plain text sent in Messages is filed on the application first and
     * copied back to the chat. A message with a file, a voice note, an
     * announcement or a very long line was not, so the application's
     * Messages tab never showed it while the chat did: two histories of one
     * conversation. It is filed here as it stands — its words, if any, and
     * its attachments read through the chat copy — and linked, so the chat
     * never copies it back a second time. Nobody is mailed again: the chat
     * already told everyone.
     */
    public static function recordFromChat(Conversation $conversation, Message $message, User $author, string $lane): ?CipApplicationMessage
    {
        if ($message->cip_application_message_id || $message->isSystem()) {
            return null;
        }

        $application = self::applicationForConversation($conversation);
        if ($application === null) {
            return null;
        }

        $lane = in_array($lane, CipApplicationMessage::LANES, true) ? $lane : CipApplicationMessage::LANE_PROVIDER;
        $application->loadMissing('provider');
        $stamp = ContactIdentity::stamp($author, $application->provider?->company_id);
        $parentId = $message->reply_to_id
            ? Message::query()->whereKey($message->reply_to_id)->value('cip_application_message_id')
            : null;

        $filed = DB::transaction(function () use ($application, $author, $stamp, $lane, $message, $parentId) {
            $filed = new CipApplicationMessage([
                'application_id' => $application->id,
                'author_id' => $author->id,
                'company_member_id' => $stamp['company_member_id'],
                'author_name' => $stamp['actor_name'] ?: $author->name,
                'lane' => $lane,
                'reply_to_id' => $parentId,
                'body' => (string) ($message->body ?? ''),
            ]);
            $filed->timestamps = false;
            $filed->created_at = $message->created_at ?? now();
            $filed->updated_at = $filed->created_at;
            $filed->save();

            $message->forceFill([
                'cip_application_message_id' => $filed->id,
                'lane' => $message->lane ?? $lane,
            ])->save();

            return $filed;
        });

        self::markRead($application, $author, $filed->id);
        self::signal($application, 'created');
        Live::staff(Live::CIP);

        return $filed;
    }

    /**
     * The author takes their own message back; an administrator may remove
     * anyone's, which is the moderation path. Gone from the case chat too.
     */
    public static function canDelete(CipApplicationMessage $message, User $viewer): bool
    {
        return (int) $message->author_id === (int) $viewer->id || Role::isAdmin($viewer);
    }

    public static function remove(CipApplication $application, CipApplicationMessage $message, User $actor): void
    {
        if ((int) $message->application_id !== (int) $application->id) {
            abort(404);
        }

        if ($message->isInternal() && ! self::canPostInternal($actor)) {
            abort(404);
        }

        if (! self::canDelete($message, $actor)) {
            abort(403, 'You cannot delete this message.');
        }

        $copies = DB::transaction(function () use ($message, $actor) {
            $copies = Message::query()->where('cip_application_message_id', $message->id)->get();

            foreach ($copies as $copy) {
                // The chat's own rule for a deleted message: the bubble stays a
                // placeholder, its files go to the Recycle Bin.
                $copy->attachments()->each(function (MessageAttachment $attachment) use ($actor) {
                    $attachment->forceFill(['deleted_by' => $actor->id])->save();
                    $attachment->delete();
                });
                $copy->delete();
                Mentions::forget($copy);
            }

            $message->delete();

            return $copies;
        });

        foreach ($copies as $copy) {
            $copy->load('conversation');
            if ($copy->conversation) {
                Broadcaster::to(new MessageDeleted($copy));
            }
        }

        self::signal($application, 'deleted');
        Live::staff(Live::CIP);
    }

    /** A copy deleted in the case chat takes the file's line with it. */
    public static function forgetChatCopy(Message $copy): void
    {
        if (! $copy->cip_application_message_id) {
            return;
        }

        $file = CipApplicationMessage::query()->with('application')->find($copy->cip_application_message_id);
        if ($file === null) {
            return;
        }

        $application = $file->application;
        $file->delete();

        if ($application) {
            self::signal($application, 'deleted');
        }
    }

    /**
     * An internal note was the wrong lane.
     *
     * The row stays — same author, same words — and becomes a service-provider
     * message. That is the moment the provider side is told: the same postcard
     * and bell a message written on that lane would have sent. Sending it
     * again is refused, so a second click cannot mail them twice.
     */
    public static function shareWithProvider(CipApplication $application, CipApplicationMessage $message, User $actor): CipApplicationMessage
    {
        if (! self::canPostInternal($actor)) {
            abort(404);
        }

        if ((int) $message->application_id !== (int) $application->id) {
            abort(404);
        }

        if ($message->lane !== CipApplicationMessage::LANE_INTERNAL) {
            throw ValidationException::withMessages([
                'lane' => 'This message is already with the service provider.',
            ]);
        }

        $message->forceFill(['lane' => CipApplicationMessage::LANE_PROVIDER])->save();

        $author = $message->author ?? $actor;
        self::mirrorToCaseChat($message);
        self::announce($application, $message, $author);
        self::signal($application, 'shared');
        Live::staff(Live::CIP);
        Live::users(Live::CIP, self::recipientUserIds($application, $message, $author));

        return $message;
    }

    /**
     * File a message the portal is already sending by another route.
     *
     * The covering note on a status dialog — "the Unit wants the spouse's
     * police certificate" — goes out inside that status change's own section 22
     * letter. It is also the firm talking to the provider side about this
     * file, which is exactly what the thread is for, and a reader who opens
     * Messages a week later should find it there rather than only in their
     * mailbox.
     *
     * So the row is written and the announcement is NOT: create() emails
     * every provider mailbox and rings every bell, and doing that here would
     * mean two emails and two notifications for one action. The status
     * notice has already said it.
     *
     * Returns null when there is nothing to file, so callers can hand this
     * an optional field without guarding first.
     */
    public static function record(
        CipApplication $application,
        User $author,
        ?string $body,
        string $lane = CipApplicationMessage::LANE_PROVIDER,
    ): ?CipApplicationMessage {
        $body = trim((string) $body);

        if ($body === '') {
            return null;
        }

        $application->loadMissing('provider');
        $stamp = ContactIdentity::stamp($author, $application->provider?->company_id);

        $message = CipApplicationMessage::create([
            'application_id' => $application->id,
            'author_id' => $author->id,
            'company_member_id' => $stamp['company_member_id'],
            'author_name' => $stamp['actor_name'] ?: $author->name,
            'lane' => self::normaliseLane($lane, $author),
            'body' => $body,
        ]);

        // The author has plainly read what they just typed; without this the
        // thread would come back with an unread badge for its own writer.
        self::markRead($application, $author, $message->id);
        self::mirrorToCaseChat($message);

        // The signal, but not the letter: screens showing this thread should
        // repaint, and the status change's own notice is the email.
        self::signal($application, 'created');
        Live::staff(Live::CIP);
        Live::users(Live::CIP, self::recipientUserIds($application, $message, $author));

        return $message;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listed(CipApplication $application, User $viewer): array
    {
        $lanes = self::lanesFor($viewer);

        $messages = CipApplicationMessage::query()
            ->where('application_id', $application->id)
            ->whereIn('lane', $lanes)
            ->with(['author', 'companyMember', 'replyTo', 'reactions.user', 'chatCopy.attachments'])
            ->orderBy('id')
            ->get();

        $seen = self::seenByFor($messages, $viewer);

        return $messages
            ->map(fn (CipApplicationMessage $message) => self::present($message, $viewer, $seen[$message->id] ?? []))
            ->all();
    }

    public static function markRead(CipApplication $application, User $viewer, ?int $through = null): void
    {
        $through ??= (int) CipApplicationMessage::query()
            ->where('application_id', $application->id)
            ->whereIn('lane', self::lanesFor($viewer))
            ->max('id');

        if ($through < 1) {
            return;
        }

        $row = CipApplicationMessageRead::query()->firstOrNew([
            'user_id' => $viewer->id,
            'application_id' => $application->id,
        ]);

        $previous = (int) $row->last_read_id;
        $wrote = self::recordReceipts($application, $viewer, $row, $through);

        if ($previous >= $through) {
            return;
        }

        $row->forceFill(['last_read_id' => $through])->save();

        // The other side of the file is looking at the thread and needs the
        // new face. A caught-up reopen writes nothing, so it does not loop.
        if ($wrote) {
            self::signal($application, 'read');
        }

        // Unread belongs to this reader. The file's channel only reaches tabs
        // that already have it open, so the menu badge and the other tabs
        // hear it here. The early return above is a reopen that moved nothing.
        Live::user(Live::CIP, $viewer->id);
    }

    /**
     * Unread application-thread messages, keyed by client id, for the table
     * envelope. Internal notes never count for an account that cannot see them.
     *
     * @param  list<int>  $clientIds
     * @return array<int, int>
     */
    public static function unreadByClient(User $viewer, array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter($clientIds)));

        if ($clientIds === []) {
            return [];
        }

        $lanes = self::lanesFor($viewer);

        $rows = CipApplicationMessage::query()
            ->join('cip_applications', 'cip_applications.id', '=', 'cip_application_messages.application_id')
            ->leftJoin('cip_application_message_reads as reads', function ($join) use ($viewer) {
                $join->on('reads.application_id', '=', 'cip_application_messages.application_id')
                    ->where('reads.user_id', '=', $viewer->id);
            })
            ->whereIn('cip_applications.client_id', $clientIds)
            ->whereIn('cip_application_messages.lane', $lanes)
            ->where(function ($q) use ($viewer) {
                $q->whereNull('cip_application_messages.author_id')
                    ->orWhere('cip_application_messages.author_id', '!=', $viewer->id);
            })
            ->whereRaw('cip_application_messages.id > COALESCE(reads.last_read_id, 0)')
            // Reading the copy in Messages stamps a receipt without moving the
            // cursor past an internal note they have not opened on the file.
            ->whereRaw('NOT EXISTS (
                SELECT 1 FROM cip_application_message_receipts AS seen_copies
                WHERE seen_copies.message_id = cip_application_messages.id
                  AND seen_copies.user_id = ?
            )', [$viewer->id])
            ->groupBy('cip_applications.client_id')
            ->selectRaw('cip_applications.client_id as client_id, COUNT(*) as n')
            ->pluck('n', 'client_id');

        $out = [];

        foreach ($rows as $clientId => $n) {
            $out[(int) $clientId] = (int) $n;
        }

        return $out;
    }

    /**
     * The case group is one conversation for both lanes.
     *
     * Internal notes are copied too, tagged so a service provider never sees
     * them. The copy is filed as the message is written, into the inbox of
     * every administrator and of the officers holding the file, not only
     * once somebody opens Messages.
     */
    private static function mirrorToCaseChat(CipApplicationMessage $message): void
    {
        ClientConversations::mirrorProviderMessage($message);
    }

    /**
     * Reading the case chat is reading the application message it was copied from.
     *
     * The receipt is what the applications list counts, so the unread dot
     * goes away for this reader without pretending they also opened an
     * internal note that was never in the inbox. The cursor only advances
     * through a run of lines that are actually seen.
     */
    public static function noteSeenInMessages(User $viewer, int $conversationId, int $through): void
    {
        if ($through < 1) {
            return;
        }

        $sourceIds = Message::query()
            ->where('conversation_id', $conversationId)
            ->whereNotNull('cip_application_message_id')
            ->where('id', '<=', $through)
            ->pluck('cip_application_message_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        if ($sourceIds === []) {
            return;
        }

        $byApplication = CipApplicationMessage::query()
            ->whereIn('id', $sourceIds)
            ->get(['id', 'application_id'])
            ->groupBy('application_id');

        foreach ($byApplication as $applicationId => $rows) {
            self::applyChatSeen(
                $viewer,
                (int) $applicationId,
                $rows->map(fn (CipApplicationMessage $row) => (int) $row->id)->all(),
            );
        }
    }

    /**
     * @param  list<int>  $sourceIds
     */
    private static function applyChatSeen(User $viewer, int $applicationId, array $sourceIds): void
    {
        $application = CipApplication::query()->find($applicationId);

        if (! $application || $sourceIds === []) {
            return;
        }

        $stampIds = CipApplicationMessage::query()
            ->where('application_id', $applicationId)
            ->whereIn('id', $sourceIds)
            ->whereIn('lane', self::lanesFor($viewer))
            ->where(function ($query) use ($viewer) {
                $query->whereNull('author_id')
                    ->orWhere('author_id', '!=', $viewer->id);
            })
            ->pluck('id');

        $inserted = 0;
        $stamp = now()->toDateTimeString();

        foreach ($stampIds->chunk(400) as $chunk) {
            $inserted += CipApplicationMessageReceipt::query()->insertOrIgnore($chunk->map(fn ($id) => [
                'application_id' => $applicationId,
                'message_id' => $id,
                'user_id' => $viewer->id,
                'seen_at' => $stamp,
            ])->all());
        }

        $read = CipApplicationMessageRead::query()->firstOrNew([
            'user_id' => $viewer->id,
            'application_id' => $applicationId,
        ]);

        $cursor = (int) $read->last_read_id;
        $receipts = CipApplicationMessageReceipt::query()
            ->where('application_id', $applicationId)
            ->where('user_id', $viewer->id)
            ->pluck('message_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true]);

        $covered = array_fill_keys($sourceIds, true);
        $target = $cursor;

        $fileMessages = CipApplicationMessage::query()
            ->where('application_id', $applicationId)
            ->whereIn('lane', self::lanesFor($viewer))
            ->orderBy('id')
            ->get(['id', 'author_id']);

        foreach ($fileMessages as $message) {
            $id = (int) $message->id;
            $seen = $id <= $cursor
                || (int) $message->author_id === (int) $viewer->id
                || isset($covered[$id])
                || isset($receipts[$id]);

            if (! $seen) {
                break;
            }

            $target = $id;
        }

        $cursorMoved = $target > $cursor;

        if ($inserted === 0 && ! $cursorMoved) {
            return;
        }

        // A receipt with the cursor left behind still has to be a reader, or
        // the face under the message has nobody to hang on.
        if (! $read->exists || $cursorMoved) {
            $read->forceFill(['last_read_id' => $target])->save();
        }

        self::signal($application, 'read');
        Live::user(Live::CIP, $viewer->id);
    }

    /**
     * The author corrects their own message, inside the edit window.
     *
     * The lane does not change, and nobody is mailed again. A copy already
     * sitting in the case chat is corrected with it.
     */
    public static function revise(CipApplication $application, CipApplicationMessage $message, User $editor, string $body): CipApplicationMessage
    {
        if ((int) $message->application_id !== (int) $application->id) {
            abort(404);
        }

        if ($message->isInternal() && ! self::canPostInternal($editor)) {
            abort(404);
        }

        if (! self::canEdit($message, $editor)) {
            abort(403, 'This message can no longer be edited.');
        }

        $body = trim($body);

        if ($body === '') {
            throw ValidationException::withMessages([
                'body' => 'A message can’t be empty.',
            ]);
        }

        if ($body === $message->body) {
            return $message;
        }

        $message->forceFill([
            'body' => $body,
            'edited_at' => now(),
        ])->save();

        ClientConversations::reflectFileEdit($message);
        self::signal($application, 'edited');

        return $message;
    }

    /**
     * Toggle one emoji on a message this reader can see.
     *
     * The same gesture as chat: a different emoji replaces the one they
     * already hold, and the same emoji again clears it. Anyone who can read
     * the lane may react. The signal carries no body, so an internal note
     * never leaks onto a provider's screen.
     *
     * @return list<array{emoji: string, count: int, mine: bool, users: list<array{id: int, name: string}>}>
     */
    public static function react(CipApplication $application, CipApplicationMessage $message, User $viewer, string $emoji): array
    {
        if ((int) $message->application_id !== (int) $application->id) {
            abort(404);
        }

        if (! in_array($message->lane, self::lanesFor($viewer), true)) {
            abort(404);
        }

        $emoji = trim($emoji);

        if ($emoji === '' || ! self::looksLikeEmoji($emoji)) {
            throw ValidationException::withMessages([
                'emoji' => 'That is not an emoji.',
            ]);
        }

        $mine = $message->reactions()->where('user_id', $viewer->id)->get();
        $hadSame = $mine->contains('emoji', $emoji);

        if ($mine->isNotEmpty()) {
            $message->reactions()->where('user_id', $viewer->id)->delete();
        }

        if (! $hadSame) {
            $message->reactions()->create([
                'user_id' => $viewer->id,
                'emoji' => $emoji,
            ]);
        }

        $message->unsetRelation('reactions');
        $message->load('reactions.user');

        Broadcaster::toOthers(new CipThreadChanged($application, 'reacted'));

        return self::reactions($message, $viewer);
    }

    /**
     * @return list<array{emoji: string, count: int, mine: bool, users: list<array{id: int, name: string}>}>
     */
    private static function reactions(CipApplicationMessage $message, User $viewer): array
    {
        $message->loadMissing('reactions.user');

        return $message->reactions
            ->groupBy('emoji')
            ->map(fn ($group, $emoji) => [
                'emoji' => $emoji,
                'count' => $group->count(),
                'mine' => $group->contains('user_id', $viewer->id),
                'users' => $group->map(fn (CipApplicationMessageReaction $row) => [
                    'id' => (int) $row->user_id,
                    'name' => $row->user?->name ?? 'Someone',
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Reactions are drawn as themselves, so the column cannot hold prose.
     */
    private static function looksLikeEmoji(string $value): bool
    {
        if (preg_match('/[\p{L}\p{N}\s]/u', $value)) {
            return false;
        }

        return (bool) preg_match(
            '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{1F1E6}-\x{1F1FF}]/u',
            $value
        );
    }

    public static function canEdit(CipApplicationMessage $message, User $viewer): bool
    {
        return (int) $message->author_id === (int) $viewer->id
            && $message->created_at !== null
            && $message->created_at->gt(now()->subMinutes(self::EDIT_WINDOW_MINUTES));
    }

    public static function path(CipApplication $application): string
    {
        $application->loadMissing('client');

        if (! $application->client) {
            // `search`, not `q`: the applications list reads that one, see
            // Contacts::path. A `q` link landed on the unfiltered list.
            return Pages::home('search='.urlencode($application->displayNumber()));
        }

        return Pages::application($application->client->uid, 'tab=messages');
    }

    /**
     * @param  list<array{id: int, name: string, avatar: ?string, seenAt: string}>|null  $seenBy
     * @return array<string, mixed>
     */
    public static function present(CipApplicationMessage $message, User $viewer, ?array $seenBy = null): array
    {
        $author = ContactIdentity::present(
            $message->author,
            $message->companyMember,
            $message->author_name,
        );

        $seenBy ??= self::seenByFor(collect([$message]), $viewer)[(int) $message->id] ?? [];

        return [
            'id' => $message->uuid,
            'body' => $message->body,
            'lane' => $message->lane,
            'laneLabel' => $message->laneLabel(),
            'author' => [
                'name' => $author['name'],
                'email' => $author['email'],
                'avatar' => $author['avatar'],
            ],
            'mine' => ContactIdentity::isSelf(
                $viewer,
                $message->author_id,
                $message->company_member_id,
            ),
            'canShare' => $message->isInternal() && self::canPostInternal($viewer),
            'canEdit' => self::canEdit($message, $viewer) && trim((string) $message->body) !== '',
            'canDelete' => self::canDelete($message, $viewer),
            'attachments' => self::attachmentsOf($message),
            'edited' => $message->edited_at !== null,
            'replyTo' => self::presentReply($message, $viewer),
            'reactions' => self::reactions($message, $viewer),
            'seenBy' => $seenBy,
            'createdAt' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * The files a line carries, read off its case-chat copy.
     *
     * @return list<array{id: string, name: string, mime: ?string, size: int, isImage: bool, url: string, downloadUrl: string}>
     */
    private static function attachmentsOf(CipApplicationMessage $message): array
    {
        $copy = $message->relationLoaded('chatCopy') ? $message->chatCopy : $message->chatCopy()->with('attachments')->first();

        if ($copy === null) {
            return [];
        }

        return $copy->attachments
            ->map(fn (MessageAttachment $attachment) => [
                'id' => $attachment->uuid,
                'name' => (string) $attachment->name,
                'mime' => $attachment->mime,
                'size' => (int) $attachment->size,
                'isImage' => $attachment->isImage(),
                'url' => '/portal/messaging/attachments/'.$attachment->uuid,
                'downloadUrl' => '/portal/messaging/attachments/'.$attachment->uuid.'?download=1',
            ])
            ->values()
            ->all();
    }

    /**
     * Faces under these messages. The author and the person asking are left
     * off. A provider never appears on an internal note: their cursor only
     * covers the lane they can read, and the fallback below checks the lane
     * again so an interleaved id cannot leak it.
     *
     * @param  Collection<int, CipApplicationMessage>  $messages
     * @return array<int, list<array{id: int, name: string, avatar: ?string, seenAt: string}>>
     */
    private static function seenByFor(Collection $messages, User $viewer): array
    {
        $out = [];

        foreach ($messages as $message) {
            $out[(int) $message->id] = [];
        }

        if ($messages->isEmpty()) {
            return $out;
        }

        $applicationId = (int) $messages->first()->application_id;

        $reads = CipApplicationMessageRead::query()
            ->where('application_id', $applicationId)
            ->where('user_id', '!=', $viewer->id)
            ->with('user')
            ->get();

        if ($reads->isEmpty()) {
            return $out;
        }

        $rows = CipApplicationMessageReceipt::query()
            ->whereIn('message_id', $messages->map(fn (CipApplicationMessage $message) => (int) $message->id)->all())
            ->get()
            ->groupBy(fn (CipApplicationMessageReceipt $row) => $row->message_id.'-'.$row->user_id);

        $snapshotted = CipApplicationMessageReceipt::query()
            ->where('application_id', $applicationId)
            ->whereIn('user_id', $reads->pluck('user_id'))
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($messages as $message) {
            $faces = [];

            foreach ($reads as $read) {
                $reader = $read->user;

                if (! $reader || (int) $reader->id === (int) $message->author_id) {
                    continue;
                }

                if (! self::readerCanSee($reader, $message)) {
                    continue;
                }

                $row = $rows->get($message->id.'-'.$reader->id)?->first();
                $seenAt = $row?->seen_at;

                if ($seenAt === null && ! in_array((int) $reader->id, $snapshotted, true)) {
                    if ((int) $read->last_read_id >= (int) $message->id) {
                        $seenAt = $read->updated_at;
                    }
                }

                if ($seenAt === null) {
                    continue;
                }

                $faces[] = [
                    'id' => (int) $reader->id,
                    'name' => $reader->name,
                    'avatar' => $reader->photoUrl(),
                    'seenAt' => $seenAt->toIso8601String(),
                ];
            }

            usort($faces, fn (array $a, array $b) => strcmp($a['seenAt'], $b['seenAt']));
            $out[(int) $message->id] = $faces;
        }

        return $out;
    }

    private static function readerCanSee(User $reader, CipApplicationMessage $message): bool
    {
        if ($message->isInternal()) {
            return self::canPostInternal($reader);
        }

        return true;
    }

    /**
     * Stamp messages the cursor is about to cover. Already-stamped messages
     * keep the time they were first seen.
     */
    private static function recordReceipts(CipApplication $application, User $viewer, CipApplicationMessageRead $read, int $through): bool
    {
        $previous = (int) $read->last_read_id;
        $already = CipApplicationMessageReceipt::query()
            ->where('application_id', $application->id)
            ->where('user_id', $viewer->id)
            ->exists();
        $covered = min($previous, $through);
        $wrote = false;

        if (! $already && $covered > 0) {
            $wrote = self::stampReceipts($application, $viewer, 0, $covered, $read->updated_at ?? now());
        }

        $start = $already ? $previous : $covered;

        if ($through > $start) {
            $wrote = self::stampReceipts($application, $viewer, $start, $through, now()) || $wrote;
        }

        return $wrote;
    }

    private static function stampReceipts(CipApplication $application, User $viewer, int $after, int $through, mixed $seenAt): bool
    {
        $ids = CipApplicationMessage::query()
            ->where('application_id', $application->id)
            ->whereIn('lane', self::lanesFor($viewer))
            ->where('id', '>', $after)
            ->where('id', '<=', $through)
            ->where(function ($query) use ($viewer) {
                $query->whereNull('author_id')
                    ->orWhere('author_id', '!=', $viewer->id);
            })
            ->pluck('id');

        if ($ids->isEmpty()) {
            return false;
        }

        $stamp = Carbon::parse($seenAt)->toDateTimeString();

        foreach ($ids->chunk(400) as $chunk) {
            CipApplicationMessageReceipt::query()->insertOrIgnore($chunk->map(fn ($id) => [
                'application_id' => $application->id,
                'message_id' => $id,
                'user_id' => $viewer->id,
                'seen_at' => $stamp,
            ])->all());
        }

        return true;
    }

    /**
     * The quoted original, omitted when this reader must not see that lane.
     *
     * An internal note quoted inside a staff reply stays off the provider
     * payload even if a row were ever linked that way.
     *
     * @return array{id: string, senderName: string, preview: string, lane: string}|null
     */
    private static function presentReply(CipApplicationMessage $message, User $viewer): ?array
    {
        $parent = $message->replyTo;

        if ($parent === null) {
            return null;
        }

        if ($parent->isInternal() && ! self::canPostInternal($viewer)) {
            return null;
        }

        return [
            'id' => $parent->uuid,
            'senderName' => $parent->author_name,
            'preview' => Str::limit($parent->body, 140),
            'lane' => $parent->lane,
        ];
    }

    private static function resolveReply(CipApplication $application, User $author, ?string $replyTo, string $lane): ?CipApplicationMessage
    {
        $replyTo = trim((string) $replyTo);

        if ($replyTo === '') {
            return null;
        }

        $parent = CipApplicationMessage::query()
            ->where('application_id', $application->id)
            ->where('uuid', $replyTo)
            ->first();

        if ($parent === null || ($parent->isInternal() && ! self::canPostInternal($author))) {
            throw ValidationException::withMessages([
                'replyTo' => 'That message is no longer on this file.',
            ]);
        }

        if ($lane === CipApplicationMessage::LANE_PROVIDER && $parent->isInternal()) {
            throw ValidationException::withMessages([
                'replyTo' => 'An internal note can’t be quoted to the service provider.',
            ]);
        }

        return $parent;
    }

    private static function normaliseLane(string $lane, User $author): string
    {
        $lane = trim($lane);

        if ($lane === '') {
            return self::canPostInternal($author)
                ? CipApplicationMessage::LANE_INTERNAL
                : CipApplicationMessage::LANE_PROVIDER;
        }

        if (! in_array($lane, CipApplicationMessage::LANES, true)) {
            throw ValidationException::withMessages([
                'lane' => 'Choose Internal or Service provider.',
            ]);
        }

        return $lane;
    }

    private static function announce(CipApplication $application, CipApplicationMessage $message, User $author): void
    {
        $path = self::path($application);
        $url = rtrim(config('app.url'), '/').$path;
        $number = $application->displayNumber();
        $preview = Str::limit($message->body, 140);
        $facts = Contacts::facts($application);
        $title = Contacts::label($facts).': new message';
        $from = trim((string) ($message->author_name ?: $author->name)) ?: 'Someone';
        $email = $message->lane === CipApplicationMessage::LANE_PROVIDER;
        // The case group chat the message was copied into (mirrorToCaseChat).
        $chat = Message::query()
            ->where('cip_application_message_id', $message->id)
            ->with('conversation.client', 'conversation.activeParticipants.user')
            ->first()?->conversation;

        foreach (self::recipients($application, $message, $author) as $recipient) {
            // A firm that chose one notification email: the rest of its
            // people get the bell below and not the postcard.
            if ($email && ! NotificationEmail::quiet($recipient)) {
                // Who wrote, about which application: the reader must see
                // at a glance that this concerns a file, not a general chat.
                Deliveries::send(
                    Postcards::cipMessage(
                        $facts,
                        $from,
                        $preview,
                        $url,
                        $recipient['name'] ? (strtok($recipient['name'], ' ') ?: $recipient['name']) : null,
                    ),
                    $recipient['email'],
                    $application,
                    'cip-message',
                );
            }

            if ($recipient['userId'] === null) {
                continue;
            }

            $user = User::find($recipient['userId']);

            Notifier::send([
                'user' => $user,
                'actor' => $author,
                'type' => 'cip.message',
                'title' => $title,
                'message' => $preview,
                'subject' => $application,
                'action_url' => $path,
                'email' => false,
                // On the phone the file's thread reads like a group: who wrote,
                // the file, the message, and a reply goes back into this lane
                // (MessagePush).
                'metadata' => array_filter([
                    'applicationId' => $application->uuid,
                    'number' => $number,
                    'lane' => $message->lane,
                    'messageId' => $message->uuid,
                    'pushBody' => $preview,
                    // The phone opens the group chat, named as Messages names
                    // it (the client, which is the application's name).
                    'conversationId' => $chat?->uuid,
                    'chatName' => $chat && $user ? MessagingPresenter::title($chat, $user) : null,
                ]),
            ]);
        }
    }

    /**
     * @return list<array{email:string, name:?string, userId:?int}>
     */
    private static function recipients(CipApplication $application, CipApplicationMessage $message, User $author): array
    {
        $pool = $message->lane === CipApplicationMessage::LANE_INTERNAL
            ? [...Contacts::administrators(), ...Contacts::assignedOfficers($application)]
            : (Role::isStaff($author)
                ? Contacts::providerSide($application)
                // Written at the firm: TMA hears it, and so do the firm's own
                // Service Provider admins (the author is skipped below).
                : [...Contacts::administrators(), ...Contacts::assignedOfficers($application), ...Contacts::providerAdmins($application)]);

        $out = [];

        foreach ($pool as $recipient) {
            $email = trim((string) ($recipient['email'] ?? ''));

            if ($email === '') {
                continue;
            }

            if ($recipient['userId'] !== null && (int) $recipient['userId'] === (int) $author->id) {
                continue;
            }

            if (mb_strtolower($email) === mb_strtolower((string) $author->email)) {
                continue;
            }

            $out[mb_strtolower($email)] = $recipient;
        }

        return array_values($out);
    }

    /**
     * @return list<int>
     */
    private static function recipientUserIds(CipApplication $application, CipApplicationMessage $message, User $author): array
    {
        $ids = [];

        foreach (self::recipients($application, $message, $author) as $recipient) {
            if ($recipient['userId']) {
                $ids[] = (int) $recipient['userId'];
            }
        }

        return array_values(array_unique($ids));
    }
}
