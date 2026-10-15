<?php

namespace App\Http\Controllers;

use App\Services\CompanyOnboardingService;
use Illuminate\Http\Request;

/**
 * Phase 2 — public self-signup: a prospective client creates their own company
 * + owner account without any deployment. Reuses the same onboarding service
 * as the super-admin panel.
 */
class CompanyOnboardingController extends Controller
{
    public function store(Request $request, CompanyOnboardingService $onboarding)
    {
        $data = $request->validate([
            'company_name'   => 'required|string|max:191',
            'owner_email'    => 'required|email|unique:users,email',
            'owner_password' => 'required|string|min:8',
            'owner_firstname'=> 'nullable|string|max:191',
            'owner_lastname' => 'nullable|string|max:191',
        ]);

        $company = $onboarding->create($data);

        return response()->json([
            'message' => 'Your company has been created. You can now log in.',
            'company' => ['id' => $company->id, 'name' => $company->name, 'slug' => $company->slug],
        ], 201);
    }
}
