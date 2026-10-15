<?php

namespace App\Jobs;

use App\Models\CompanyDomain;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Phase 5 (infra) — issue a TLS certificate for a verified custom domain.
 *
 * Two deployment models (pick ONE — see DNS_SSL.md):
 *   A) Caddy/Traefik on-demand TLS  -> this job is NOT needed; the reverse proxy
 *      fetches the cert on first request. Set SSL_MODE=proxy and it just marks issued.
 *   B) Apache + certbot             -> this job shells out to certbot for the domain,
 *      then reloads the web server. Set SSL_MODE=certbot.
 *
 * SECURITY: only ever runs for a domain that is already verified (ownership proven).
 */
class IssueSslCertificateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = 120;

    public function __construct(public int $companyDomainId)
    {
    }

    public function handle(): void
    {
        $domain = CompanyDomain::find($this->companyDomainId);
        if (!$domain || !$domain->verified_at) {
            return; // never issue for an unverified domain
        }

        $mode = env('SSL_MODE', 'proxy');

        // A) reverse proxy handles TLS on demand — nothing to do here.
        if ($mode === 'proxy') {
            $domain->update(['ssl_status' => 'issued']);
            return;
        }

        // B) certbot path (Apache/XAMPP-style hosts).
        try {
            $email = env('CERTBOT_EMAIL', 'admin@example.com');
            $process = new Process([
                'certbot', 'certonly', '--webroot',
                '-w', public_path(),
                '-d', $domain->domain,
                '--non-interactive', '--agree-tos', '-m', $email,
            ]);
            $process->setTimeout(300);
            $process->run();

            if ($process->isSuccessful()) {
                // reload apache so the new cert is picked up
                (new Process(['apachectl', 'graceful']))->run();
                $domain->update(['ssl_status' => 'issued']);
            } else {
                Log::error('certbot failed for ' . $domain->domain . ': ' . $process->getErrorOutput());
                $domain->update(['ssl_status' => 'failed']);
            }
        } catch (\Throwable $e) {
            Log::error('SSL issuance error for ' . $domain->domain . ': ' . $e->getMessage());
            $domain->update(['ssl_status' => 'failed']);
        }
    }
}
