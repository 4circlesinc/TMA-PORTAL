<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Background photos behind the floating layout: up to MAX of them, shown in
 * order, fading one into the next.
 *
 * Administrators upload the firm's set in Settings → Branding → Default
 * Background Photos. Each user then picks which of those they see, in
 * Dashboard → Customize → Background photos; with no pick they see them all.
 *
 * The files sit on the same private disk as the branding logo and are
 * streamed back through DashboardBannerController; each list is a
 * `portal_settings` row like the branding.
 */
class DashboardBanner
{
    public const MAX = 10;

    public const DIRECTORY = 'dashboard-banner';

    private const FIRM_KEY = 'dashboard.banner';

    private const WASH_KEY = 'backgrounds.wash';

    /** How much page colour lies over the photos, 0-90, unless the firm says otherwise. */
    public const WASH_DEFAULT = 48;

    /** The firm's default lightness, which anyone who has not set their own sees. */
    public static function wash(): int
    {
        try {
            $value = Cache::remember('portal-settings.'.self::WASH_KEY, 60, function () {
                $row = DB::table('portal_settings')->where('key', self::WASH_KEY)->first();

                return $row ? (int) json_decode($row->value, true) : null;
            });
        } catch (Throwable) {
            return self::WASH_DEFAULT;
        }

        return $value === null ? self::WASH_DEFAULT : max(0, min(90, $value));
    }

    public static function setWash(int $value): int
    {
        DB::table('portal_settings')->updateOrInsert(
            ['key' => self::WASH_KEY],
            ['value' => json_encode(max(0, min(90, $value))), 'updated_at' => now()],
        );
        Cache::forget('portal-settings.'.self::WASH_KEY);

        return self::wash();
    }

    /** @return list<array{id: string, url: string, name: string}> */
    public static function images(?User $owner = null): array
    {
        $key = self::key($owner);
        try {
            $stored = Cache::remember('portal-settings.'.$key, 60, function () use ($key) {
                $row = DB::table('portal_settings')->where('key', $key)->first();

                return $row ? (json_decode($row->value, true) ?: []) : [];
            });
        } catch (Throwable) {
            return [];
        }

        $images = is_array($stored['images'] ?? null) ? $stored['images'] : [];
        $valid = array_filter($images, fn ($image) => is_array($image) && self::validId($image['id'] ?? null));

        return array_values(array_map(fn (array $image) => [
            'id' => $image['id'],
            'url' => '/media/'.self::DIRECTORY.'/'.$image['id'],
            'name' => (string) ($image['name'] ?? $image['id']),
            'enabled' => ! ($image['hidden'] ?? false),
        ], $valid));
    }

    /** The firm's photos that are switched on: the ones anybody can see or pick. */
    public static function enabled(): array
    {
        return array_values(array_filter(self::images(), fn ($image) => $image['enabled']));
    }

    /** Switch one of the firm's photos on or off without removing it. */
    public static function setEnabled(string $id, bool $enabled): array
    {
        $images = array_map(
            fn ($image) => $image['id'] === $id ? array_merge($image, ['enabled' => $enabled]) : $image,
            self::images(),
        );
        self::save(null, $images);

        return self::images();
    }

    /** What this user sees: the firm's photos they picked, or all of them. */
    public static function active(User $user): array
    {
        $firm = self::enabled();
        $chosen = self::chosen($user);
        $picked = array_values(array_filter($firm, fn ($image) => in_array($image['id'], $chosen, true)));

        return $picked ?: $firm;
    }

    /** @return list<string> the firm photo ids this user picked, in no order */
    public static function chosen(User $user): array
    {
        $key = self::choiceKey($user);
        try {
            $stored = Cache::remember('portal-settings.'.$key, 60, function () use ($key) {
                $row = DB::table('portal_settings')->where('key', $key)->first();

                return $row ? (json_decode($row->value, true) ?: []) : [];
            });
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter((array) ($stored['ids'] ?? []), fn ($id) => self::validId($id)));
    }

    /**
     * Keep this user's pick. Only the firm's photos count, so a photo an
     * administrator removed simply drops out; an empty pick means all.
     *
     * @param  list<string>  $ids
     */
    public static function choose(User $user, array $ids): void
    {
        $firm = array_column(self::enabled(), 'id');
        $keep = array_values(array_intersect($firm, $ids));
        $key = self::choiceKey($user);

        DB::table('portal_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode(['ids' => $keep]), 'updated_at' => now()],
        );

        Cache::forget('portal-settings.'.$key);
    }

    /** Only the firm's photos are ever served. */
    public static function visibleTo(User $user, string $id): bool
    {
        return in_array($id, array_column(self::enabled(), 'id'), true);
    }

    private static function choiceKey(User $user): string
    {
        return 'backgrounds.choice.'.$user->getKey();
    }

    /** Store one more photo, after the ones already there. */
    public static function add(UploadedFile $file, ?User $owner = null): array
    {
        $extension = mb_strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $id = Str::uuid()->toString().'.'.$extension;
        Storage::disk(Branding::disk())->put(self::DIRECTORY.'/'.$id, $file->get());

        $images = self::images($owner);
        $images[] = ['id' => $id, 'url' => '', 'name' => $file->getClientOriginalName(), 'enabled' => true];
        self::save($owner, $images);

        return self::images($owner);
    }

    public static function remove(string $id, ?User $owner = null): array
    {
        $images = self::images($owner);
        $kept = array_values(array_filter($images, fn ($image) => $image['id'] !== $id));

        if (count($kept) !== count($images)) {
            Storage::disk(Branding::disk())->delete(self::DIRECTORY.'/'.$id);
            self::save($owner, $kept);
        }

        return self::images($owner);
    }

    /**
     * Put the photos in this order. Only a reordering of exactly the photos
     * already there is applied, so a stale page cannot drop or revive one.
     *
     * @param  list<string>  $ids
     */
    public static function reorder(array $ids, ?User $owner = null): array
    {
        $images = self::images($owner);
        $byId = array_column($images, null, 'id');
        $same = count($ids) === count($images) && count(array_unique($ids)) === count($ids)
            && ! array_diff($ids, array_keys($byId));

        if ($same) {
            self::save($owner, array_map(fn ($id) => $byId[$id], $ids));
        }

        return self::images($owner);
    }

    public static function full(?User $owner = null): bool
    {
        return count(self::images($owner)) >= self::MAX;
    }

    /** Only names this class generated: a uuid and an image extension. */
    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9-]{36}\.(jpe?g|png|webp)$/', $id) === 1;
    }

    private static function key(?User $owner): string
    {
        return $owner ? 'backgrounds.user.'.$owner->getKey() : self::FIRM_KEY;
    }

    /** @param  list<array{id: string, name: string}>  $images */
    private static function save(?User $owner, array $images): void
    {
        $key = self::key($owner);
        $value = array_map(fn ($image) => array_filter([
            'id' => $image['id'],
            'name' => $image['name'],
            'hidden' => ($image['enabled'] ?? true) ? null : true,
        ], fn ($v) => $v !== null), $images);

        DB::table('portal_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode(['images' => $value]), 'updated_at' => now()],
        );

        Cache::forget('portal-settings.'.$key);
    }
}
