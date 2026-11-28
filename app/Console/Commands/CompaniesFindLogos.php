<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Support\Companies\LogoFinder;
use Illuminate\Console\Command;

/**
 * Look up logos for the service providers that do not have one yet, on each
 * firm's own website (or its email domain). Safe to run again: firms that
 * already have a logo are skipped, and one that has no site is reported.
 */
class CompaniesFindLogos extends Command
{
    protected $signature = 'companies:find-logos {--limit=200 : Most firms to try in one run}';

    protected $description = 'Find logos on service providers’ websites for firms that have none';

    public function handle(): int
    {
        $found = 0;
        $noSite = 0;
        $missed = 0;

        Company::query()
            ->whereNull('logo_url')
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get()
            ->each(function (Company $company) use (&$found, &$noSite, &$missed) {
                if (LogoFinder::siteFor($company) === null) {
                    $noSite++;

                    return;
                }

                if (LogoFinder::findFor($company) !== null) {
                    $found++;
                    $this->line("found  {$company->name}");
                } else {
                    $missed++;
                    $this->line("none   {$company->name}");
                }
            });

        $this->info("Logos found: {$found}. No logo on their site: {$missed}. No website or company email: {$noSite}.");

        return self::SUCCESS;
    }
}
