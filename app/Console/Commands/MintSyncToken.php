<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Print a Passport access token tied to ONE company's admin — the sync token a desktop
 * install uses to talk to this cloud. Output is the RAW token on stdout (nothing else), so
 * it can be captured over SSH:  TOKEN=$(php artisan site:mint-token 16 -q)
 *
 * Scoping to the company's OWN admin is what prevents the "crossed token" bug (a token whose
 * user belongs to a different company → every push rejected). Never the platform super-admin
 * (its token isn't limited to one site). Mirrors SiteFullInstaller::mintToken.
 */
class MintSyncToken extends Command
{
    protected $signature = 'site:mint-token {company : Company id}';
    protected $description = 'Print a per-company sync token (Passport) for a desktop install.';

    public function handle(): int
    {
        $id = (int) $this->argument('company');

        $admin = User::where('company_id', $id)->where('statut', 1)->where('is_super_admin', 0)
            ->orderBy('id')->first();
        if (!$admin) {
            $this->error("Company {$id} has no active admin user to tie a token to.");
            return self::FAILURE;
        }

        try {
            $token = $admin->createToken('desktop-' . $id)->accessToken;
        } catch (\Throwable $e) {
            // No personal-access client yet → create one, then retry.
            Artisan::call('passport:client', ['--personal' => true, '--name' => 'desktop', '--no-interaction' => true]);
            $token = $admin->createToken('desktop-' . $id)->accessToken;
        }

        // RAW token only — write straight to STDOUT so it survives -q (quiet), which would
        // otherwise suppress $this->line(). Quiet keeps any framework chatter out of the capture.
        fwrite(STDOUT, $token . PHP_EOL);
        return self::SUCCESS;
    }
}
