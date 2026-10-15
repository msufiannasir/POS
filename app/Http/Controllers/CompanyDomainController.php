<?php

namespace App\Http\Controllers;

use App\Models\CompanyDomain;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Phase 5 — lets a company add & verify its own custom domain (abx.com).
 * Flow (see MULTI_TENANCY_PLAN.md §9.7):
 *   1) add()    -> creates an unverified row + a verification token (TXT record)
 *   2) verify() -> looks up the DNS TXT record; if the token matches, marks verified
 *
 * Domains are scoped to the logged-in user's company.
 */
class CompanyDomainController extends Controller
{
    /** List the current company's domains. */
    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        $domains = CompanyDomain::where('company_id', $companyId)->orderByDesc('is_primary')->get();

        return response()->json(['domains' => $domains]);
    }

    /** Add a custom domain -> returns the DNS records the client must create. */
    public function add(Request $request)
    {
        $data = $request->validate([
            'domain' => 'required|string|max:191|unique:company_domains,domain',
        ]);

        $companyId = $this->companyId($request);
        $token = 'eliteposapp-verify=' . Str::random(32);

        $domain = CompanyDomain::create([
            'company_id'         => $companyId,
            'domain'             => strtolower($data['domain']),
            'type'               => 'custom',
            'is_primary'         => 0,
            'verification_token' => $token,
            'verified_at'        => null,
            'ssl_status'         => 'pending',
        ]);

        return response()->json([
            'message' => 'Domain added. Create the DNS records below, then call verify.',
            'domain'  => $domain,
            'dns_instructions' => [
                'TXT' => ['host' => '@', 'value' => $token],
                'A'   => ['host' => '@', 'value' => '<your server public IP>'],
            ],
        ], 201);
    }

    /**
     * Verify ownership by looking up the DNS TXT record for the token.
     * On success, marks verified and flips to primary.
     */
    public function verify(Request $request, $id)
    {
        // Tenant isolation: only verify a domain that belongs to the caller's company.
        $domain = CompanyDomain::where('company_id', $this->companyId($request))->findOrFail($id);

        $expected = $domain->verification_token;
        $found = false;

        // real DNS TXT lookup (skipped gracefully if the resolver can't reach it)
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
            return response()->json([
                'verified' => false,
                'message'  => 'TXT record not found yet. DNS can take minutes to a few hours to propagate.',
            ], 422);
        }

        $this->markVerifiedAsPrimary($domain);

        return response()->json(['verified' => true, 'message' => "Domain {$domain->domain} verified.", 'domain' => $domain->fresh()]);
    }

    /**
     * Local/dev helper: mark a domain verified WITHOUT real DNS (for hosts-file
     * testing of *.local domains — see §9.9). Guarded to non-production only.
     */
    public function forceVerify(Request $request, $id)
    {
        abort_if(app()->environment('production'), 403, 'Not allowed in production.');

        // Tenant isolation: only the owning company may force-verify its domain.
        $domain = CompanyDomain::where('company_id', $this->companyId($request))->findOrFail($id);
        $this->markVerifiedAsPrimary($domain);

        return response()->json(['verified' => true, 'message' => "Domain {$domain->domain} force-verified (dev).", 'domain' => $domain->fresh()]);
    }

    private function markVerifiedAsPrimary(CompanyDomain $domain): void
    {
        // demote other primaries for this company, promote this one
        CompanyDomain::where('company_id', $domain->company_id)->update(['is_primary' => 0]);
        $domain->update([
            'verified_at' => now(),
            'is_primary'  => 1,
            'ssl_status'  => 'issued',
        ]);
    }

    private function companyId(Request $request)
    {
        $user = $request->user() ?: auth()->user();
        return $user->company_id ?? (app()->bound('currentCompany') ? app('currentCompany')->id : null);
    }
}
