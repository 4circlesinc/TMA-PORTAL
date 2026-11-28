<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Support\Access\Role;
use App\Support\AvatarService;
use App\Support\Companies\CompanyAccess;
use App\Support\Companies\LogoFinder;
use App\Support\Realtime\Live;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A service provider's logo: uploaded, found on its website, or removed.
 *
 * Same people who may edit the firm (staff, or that firm's own Service
 * Provider admin). Stored like a profile photo, fitted whole on white, and
 * served through the app, never a public bucket URL.
 */
class CompanyLogoController extends Controller
{
    public function store(Request $request, string $uid): JsonResponse
    {
        $company = $this->company($request, $uid);
        $request->validate([
            'logo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:4096'],
        ], ['logo.image' => 'Choose a JPG, PNG, WebP or GIF image.']);

        $company->forceFill([
            'logo_url' => AvatarService::storeUploaded($request->file('logo'), $company->logo_url, true),
        ])->save();

        return $this->answer($company);
    }

    public function find(Request $request, string $uid): JsonResponse
    {
        $company = $this->company($request, $uid);
        $site = LogoFinder::siteFor($company);

        if ($site === null) {
            return response()->json([
                'message' => 'Add the company’s website first, then the portal can look for its logo there.',
            ], 422);
        }

        if (LogoFinder::findFor($company) === null) {
            return response()->json([
                'message' => 'No usable logo was found on '.$site.'. Upload one instead.',
            ], 422);
        }

        return $this->answer($company->refresh());
    }

    public function destroy(Request $request, string $uid): JsonResponse
    {
        $company = $this->company($request, $uid);
        AvatarService::deletePrevious($company->logo_url);
        $company->forceFill(['logo_url' => null])->save();

        return $this->answer($company);
    }

    private function company(Request $request, string $uid): Company
    {
        $user = $request->user();
        $company = CompanyAccess::directoryQuery($user)->where('uid', $uid)->firstOrFail();
        abort_unless(
            Role::can($user, 'clients.view') || CompanyAccess::isProviderAdminOf($user, $company),
            403,
            'Only staff or the firm’s own admin can change its logo.',
        );

        return $company;
    }

    private function answer(Company $company): JsonResponse
    {
        Live::staff(Live::COMPANIES);
        Live::staff(Live::CLIENTS);

        return response()->json(['logoUrl' => $company->logo_url, 'uid' => $company->uid]);
    }
}
