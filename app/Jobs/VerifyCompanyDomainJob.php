<?php

namespace App\Jobs;

use App\Models\CompanyDomain;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 5 (infra) — queued DNS-TXT verification for a custom domain.
 *
 * Dispatch it after a client adds a domain; it polls DNS with backoff and, when
 * the TXT token appears, marks the domain verified and kicks off SSL issuance.
 *
 * Dispatch:  VerifyCompanyDomainJob::dispatch($companyDomain->id);
 * Schedule a re-check loop in app/Console/Kernel.php, e.g. every 5 min for
 * still-unverified domains younger than 48h (see DNS_SSL.md).
 */
class VerifyCompanyDomainJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Retry the job a few times with backoff while DNS propagates. */
    public $tries = 10;
    public $backoff = 300; // 5 min between attempts

    public function __construct(public int $companyDomainId)
    {
    }

    public function handle(): void
    {
        $domain = CompanyDomain::find($this->companyDomainId);
        if (!$domain || $domain->verified_at) {
            return; // gone or already verified
        }

        $expected = $domain->verification_token;
        $found = false;

        $records = @dns_get_record($domain->domain, DNS_TXT);
        if (is_array($records)) {
            foreach ($records as $r) {
                if (isset($r['txt']) && trim($r['txt']) === $expected) {
                    $found = true;
                    break;
                }
            }
        }

        if (!$found) {
            // not propagated yet — let the queue retry (throws to re-queue with backoff)
            $this->release($this->backoff);
            return;
        }

        // verified: promote to primary + trigger SSL
        CompanyDomain::where('company_id', $domain->company_id)->update(['is_primary' => 0]);
        $domain->update([
            'verified_at' => now(),
            'is_primary'  => 1,
            'ssl_status'  => 'pending',
        ]);

        IssueSslCertificateJob::dispatch($domain->id);
    }
}
