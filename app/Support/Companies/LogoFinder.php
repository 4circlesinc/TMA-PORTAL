<?php

namespace App\Support\Companies;

use App\Models\Company;
use App\Support\AvatarService;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds a firm's logo on its own website and stores it as the company's
 * picture.
 *
 * Reads the site the firm already gave us (or the domain of its email address
 * when it is not a free mail provider) and takes the best image the site
 * itself declares: a large touch icon, a sized icon, an <img> named logo, the
 * social preview image, then the favicon. Nothing is sent to a third-party
 * logo service, so no outside company learns which firms we work with.
 *
 * Every request is to a public address only (no private, loopback or
 * link-local hosts, checked again on every redirect) and capped in time and
 * size, because the URL is something a person typed.
 */
class LogoFinder
{
    private const TIMEOUT = 6;

    private const MAX_HTML = 1_500_000;

    private const MAX_IMAGE = 3_000_000;

    private const MIN_SIDE = 32;

    /** Swapped in tests, where made-up hosts have no DNS. Returns the host's IPs. */
    public static ?\Closure $resolver = null;

    private const FREE_MAIL = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'live.com',
        'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com', 'gmx.com', 'msn.com',
    ];

    /** Find and store a logo. Returns the stored URL, or null when none was found. */
    public static function findFor(Company $company): ?string
    {
        $site = self::siteFor($company);
        if ($site === null) {
            return null;
        }

        foreach (self::candidates($site) as $url) {
            $bytes = self::fetch($url, self::MAX_IMAGE, true);
            if ($bytes === null || ! self::usable($bytes)) {
                continue;
            }

            $stored = AvatarService::storeBinary($bytes, $company->logo_url, true);
            if ($stored !== null) {
                $company->forceFill(['logo_url' => $stored])->save();

                return $stored;
            }
        }

        return null;
    }

    /** The firm's website, or its email domain as one. */
    public static function siteFor(Company $company): ?string
    {
        $website = trim((string) $company->website);
        if ($website !== '') {
            return preg_match('#^https?://#i', $website) ? $website : 'https://'.$website;
        }

        $domain = strtolower((string) substr(strrchr((string) $company->email, '@') ?: '', 1));
        if ($domain !== '' && ! in_array($domain, self::FREE_MAIL, true)) {
            return 'https://'.$domain;
        }

        return null;
    }

    /**
     * Image URLs the site declares, best first.
     *
     * @return list<string>
     */
    public static function candidates(string $site): array
    {
        $html = self::fetch($site, self::MAX_HTML, false);
        $found = [];

        if ($html !== null) {
            $dom = new DOMDocument;
            @$dom->loadHTML($html);
            $xpath = new DOMXPath($dom);
            $base = self::baseOf($site, $xpath);

            foreach ($xpath->query('//link[@href]') as $link) {
                $rel = strtolower((string) $link->getAttribute('rel'));
                if (! str_contains($rel, 'icon')) {
                    continue;
                }
                $size = (int) preg_replace('/x.*/', '', (string) $link->getAttribute('sizes'));
                $score = str_contains($rel, 'apple-touch') ? 900 : 300;
                $found[] = [$score + $size, self::absolute($base, $link->getAttribute('href'))];
            }

            foreach ($xpath->query('//img[@src]') as $img) {
                $hint = strtolower($img->getAttribute('src').' '.$img->getAttribute('class').' '.$img->getAttribute('alt').' '.$img->getAttribute('id'));
                if (str_contains($hint, 'logo')) {
                    $found[] = [800, self::absolute($base, $img->getAttribute('src'))];
                    break;
                }
            }

            foreach ($xpath->query('//meta[@property="og:image" or @name="og:image"]') as $meta) {
                $found[] = [200, self::absolute($base, $meta->getAttribute('content'))];
            }
        }

        $found[] = [100, self::absolute($site, '/favicon.ico')];
        usort($found, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_values(array_unique(array_filter(
            array_column($found, 1),
            // GD cannot read SVG, and a data: URI is not a fetch.
            fn ($url) => is_string($url) && preg_match('#^https?://#i', $url) && ! preg_match('#\.svg(\?|$)#i', $url),
        )));
    }

    private static function usable(string $bytes): bool
    {
        $size = @getimagesizefromstring($bytes);

        return is_array($size) && min($size[0], $size[1]) >= self::MIN_SIDE;
    }

    /** GET with a public-host guard on every hop, a timeout and a size cap. */
    private static function fetch(string $url, int $maxBytes, bool $image): ?string
    {
        for ($hop = 0; $hop < 4; $hop++) {
            if (! self::isPublicUrl($url)) {
                return null;
            }

            try {
                $response = Http::timeout(self::TIMEOUT)
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; PortalLogoFinder/1.0)'])
                    ->get($url);
            } catch (Throwable) {
                return null;
            }

            if ($response->redirect()) {
                $next = (string) $response->header('Location');
                if ($next === '') {
                    return null;
                }
                $url = self::absolute($url, $next);

                continue;
            }

            if (! $response->successful()) {
                return null;
            }

            $type = strtolower((string) $response->header('Content-Type'));
            if ($image && $type !== '' && ! str_starts_with($type, 'image/') && ! str_contains($type, 'octet-stream')) {
                return null;
            }

            $body = $response->body();

            return strlen($body) <= $maxBytes ? $body : null;
        }

        return null;
    }

    /** http(s) to a host that resolves only to public addresses. */
    public static function isPublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            : (self::$resolver ? (self::$resolver)($host) : (@gethostbynamel($host) ?: []));
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    private static function baseOf(string $site, DOMXPath $xpath): string
    {
        $base = $xpath->query('//base[@href]')->item(0);

        return $base ? self::absolute($site, $base->getAttribute('href')) : $site;
    }

    private static function absolute(string $base, string $href): string
    {
        $href = trim($href);
        if ($href === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return $href;
        }

        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https').'://'.($b['host'] ?? '').(isset($b['port']) ? ':'.$b['port'] : '');
        if (str_starts_with($href, '//')) {
            return ($b['scheme'] ?? 'https').':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }

        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');

        return $origin.$dir.$href;
    }
}
