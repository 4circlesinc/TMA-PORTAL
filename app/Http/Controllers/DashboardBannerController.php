<?php

namespace App\Http\Controllers;

use App\Support\Access\Role;
use App\Support\Branding;
use App\Support\DashboardBanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Background photos, see {@see DashboardBanner}.
 *
 * The firm's default set (Settings → Branding → Default Background Photos):
 * every signed-in account reads it, changing it needs `settings.branding`.
 * Each user picks which of the firm's photos they see (Dashboard →
 * Customize → Background photos), read back as `active`.
 */
class DashboardBannerController extends Controller
{
    /** Wide photographs, so more room than the logo's 2 MB. */
    private const MAX_KILOBYTES = 5120;

    public function index(): JsonResponse
    {
        return response()->json(['images' => DashboardBanner::images(), 'max' => DashboardBanner::MAX, 'wash' => DashboardBanner::wash()]);
    }

    /** Switch a photo on or off for everyone without removing it. */
    public function toggle(Request $request, string $id): JsonResponse
    {
        $this->authorizeBanner($request);
        abort_unless(DashboardBanner::validId($id), 404);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return response()->json(['images' => DashboardBanner::setEnabled($id, $data['enabled']), 'max' => DashboardBanner::MAX]);
    }

    /** The firm's default lightness over the photos. */
    public function updateWash(Request $request): JsonResponse
    {
        $this->authorizeBanner($request);
        $data = $request->validate(['wash' => ['required', 'integer', 'min:0', 'max:90']]);

        return response()->json(['wash' => DashboardBanner::setWash($data['wash'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeBanner($request);

        // No SVG: it is a script container, streamed back to every browser.
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_KILOBYTES],
        ]);

        if (DashboardBanner::full()) {
            throw ValidationException::withMessages([
                'image' => 'The banner holds '.DashboardBanner::MAX.' photos. Remove one first.',
            ]);
        }

        return response()->json(['images' => DashboardBanner::add($request->file('image')), 'max' => DashboardBanner::MAX]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorizeBanner($request);

        $data = $request->validate([
            'ids' => ['required', 'array', 'max:'.DashboardBanner::MAX],
            'ids.*' => ['required', 'string'],
        ]);

        return response()->json(['images' => DashboardBanner::reorder($data['ids']), 'max' => DashboardBanner::MAX]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->authorizeBanner($request);
        abort_unless(DashboardBanner::validId($id), 404);

        return response()->json(['images' => DashboardBanner::remove($id), 'max' => DashboardBanner::MAX]);
    }

    /** The firm's photos, the ones this user picked, and what they see. */
    public function mine(Request $request): JsonResponse
    {
        return response()->json($this->mineBody($request));
    }

    /** Which of the firm's photos this user sees; none picked means all. */
    public function chooseMine(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['present', 'array', 'max:'.DashboardBanner::MAX],
            'ids.*' => ['string'],
        ]);
        DashboardBanner::choose($request->user(), $data['ids']);

        return response()->json($this->mineBody($request));
    }

    /** Streams one photo, the way BrandingController streams the logo. */
    public function image(Request $request, string $id): StreamedResponse
    {
        // Only names we generated ourselves, and only photos still in the
        // firm's set.
        abort_unless(DashboardBanner::validId($id), 404);
        // Administrators also see the photos they switched off, on their page.
        $isAdminPhoto = Role::can($request->user(), 'settings.branding')
            && in_array($id, array_column(DashboardBanner::images(), 'id'), true);
        abort_unless($isAdminPhoto || DashboardBanner::visibleTo($request->user(), $id), 404);

        $disk = Storage::disk(Branding::disk());
        $path = DashboardBanner::DIRECTORY.'/'.$id;

        abort_unless($disk->exists($path), 404);

        return response()->stream(function () use ($disk, $path) {
            $stream = $disk->readStream($path);
            if ($stream === false || $stream === null) {
                return;
            }
            while (! feof($stream)) {
                echo fread($stream, 8192);
                flush();
            }
            fclose($stream);
        }, 200, [
            'Content-Type' => $disk->mimeType($path) ?: 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{firm: list<array>, chosen: list<string>, active: list<array>, wash: int} */
    private function mineBody(Request $request): array
    {
        $user = $request->user();

        return [
            'firm' => DashboardBanner::enabled(),
            'chosen' => DashboardBanner::chosen($user),
            'active' => DashboardBanner::active($user),
            'wash' => DashboardBanner::wash(),
        ];
    }

    private function authorizeBanner(Request $request): void
    {
        abort_unless(Role::can($request->user(), 'settings.branding'), 403);
    }
}
