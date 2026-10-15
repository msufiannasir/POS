<?php

namespace App\Http\Controllers;

use App\Models\QuickSaleShortcut;
use App\Services\ShortcutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Quick Sale keyboard-shortcut management + resolution API.
 *
 * Scopes:
 *   - Company : requires the `quick_sale_shortcuts_company` permission
 *               (policy ability manageCompany). company_id is ALWAYS taken from
 *               the authenticated user — never from the request — so a user can
 *               only ever touch their own company's rows.
 *   - User    : any authenticated user may edit THEIR OWN shortcuts. user_id is
 *               always Auth::id(); the request cannot target another user.
 */
class QuickSaleShortcutController extends Controller
{
    /** GET quick_sale/shortcuts — the effective config for the logged-in user. */
    public function resolved(Request $request)
    {
        return response()->json([
            'success'   => true,
            'shortcuts' => ShortcutService::resolve($request->user('api')),
        ]);
    }

    /** Shared metadata block for the management screens. */
    private function meta(): array
    {
        return [
            'actions'      => ShortcutService::actions(),
            'labels'       => ShortcutService::labels(),
            'defaults'     => ShortcutService::defaults(),
            'allowed_keys' => ShortcutService::allowedKeys(),
            'reserved_keys' => ShortcutService::reservedKeys(),
        ];
    }

    // ------------------------------------------------------------------ COMPANY

    /** GET quick_sale/shortcuts/company */
    public function companyIndex(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'manageCompany', QuickSaleShortcut::class);

        $companyId = (int) $user->company_id;

        return response()->json([
            'success'   => true,
            'scope'     => 'company',
            'effective' => ShortcutService::resolveForCompany($companyId),
            'overrides' => ShortcutService::companyOverrides($companyId),
            'meta'      => $this->meta(),
        ]);
    }

    /** POST quick_sale/shortcuts/company  { action, shortcut } */
    public function companySave(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'manageCompany', QuickSaleShortcut::class);

        $companyId = (int) $user->company_id;
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'No company context.'], 422);
        }

        [$action, $key, $error] = $this->validatePayload($request, 'company', $companyId, null);
        if ($error) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        // updateOrCreate enforces one row per (company, action) at company scope.
        QuickSaleShortcut::allCompanies()->updateOrCreate(
            ['company_id' => $companyId, 'user_id' => null, 'action' => $action],
            ['shortcut' => $key]
        );

        return response()->json([
            'success'   => true,
            'message'   => 'Company shortcut saved.',
            'effective' => ShortcutService::resolveForCompany($companyId),
            'overrides' => ShortcutService::companyOverrides($companyId),
        ]);
    }

    /** POST quick_sale/shortcuts/company/reset  { action? } — omit action to reset all. */
    public function companyReset(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'manageCompany', QuickSaleShortcut::class);

        $companyId = (int) $user->company_id;
        $query = QuickSaleShortcut::allCompanies()
            ->where('company_id', $companyId)
            ->whereNull('user_id');

        if ($request->filled('action')) {
            $action = ShortcutService::normalizeAction($request->input('action'));
            $query->where('action', $action);
        }
        $query->delete();

        return response()->json([
            'success'   => true,
            'message'   => 'Company shortcut(s) reset to system default.',
            'effective' => ShortcutService::resolveForCompany($companyId),
            'overrides' => ShortcutService::companyOverrides($companyId),
        ]);
    }

    // --------------------------------------------------------------------- USER

    /** GET quick_sale/shortcuts/user */
    public function userIndex(Request $request)
    {
        $user = $request->user('api');
        $companyId = (int) $user->company_id;

        return response()->json([
            'success'   => true,
            'scope'     => 'user',
            'effective' => ShortcutService::resolve($user),
            'company'   => ShortcutService::resolveForCompany($companyId),
            'overrides' => ShortcutService::userOverrides($companyId, $user->id),
            'meta'      => $this->meta(),
        ]);
    }

    /** POST quick_sale/shortcuts/user  { action, shortcut } — self only. */
    public function userSave(Request $request)
    {
        $user = $request->user('api');
        $companyId = (int) $user->company_id;
        if (!$companyId) {
            return response()->json(['success' => false, 'message' => 'No company context.'], 422);
        }

        [$action, $key, $error] = $this->validatePayload($request, 'user', $companyId, $user->id);
        if ($error) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        QuickSaleShortcut::allCompanies()->updateOrCreate(
            ['company_id' => $companyId, 'user_id' => $user->id, 'action' => $action],
            ['shortcut' => $key]
        );

        return response()->json([
            'success'   => true,
            'message'   => 'Your shortcut was saved.',
            'effective' => ShortcutService::resolve($user),
            'overrides' => ShortcutService::userOverrides($companyId, $user->id),
        ]);
    }

    /** POST quick_sale/shortcuts/user/reset  { action? } — omit action to reset all. */
    public function userReset(Request $request)
    {
        $user = $request->user('api');
        $companyId = (int) $user->company_id;

        $query = QuickSaleShortcut::allCompanies()
            ->where('company_id', $companyId)
            ->where('user_id', $user->id);

        if ($request->filled('action')) {
            $action = ShortcutService::normalizeAction($request->input('action'));
            $query->where('action', $action);
        }
        $query->delete();

        return response()->json([
            'success'   => true,
            'message'   => 'Your shortcut(s) reset — falling back to company/default.',
            'effective' => ShortcutService::resolve($user),
            'overrides' => ShortcutService::userOverrides($companyId, $user->id),
        ]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Validate an { action, shortcut } payload for a scope.
     * Returns [normalizedAction, normalizedKey, errorString|null].
     */
    private function validatePayload(Request $request, string $scope, int $companyId, ?int $userId): array
    {
        $action = ShortcutService::normalizeAction($request->input('action'));
        $key    = ShortcutService::normalize($request->input('shortcut'));

        if (!ShortcutService::isValidAction($action)) {
            return [$action, $key, "Unknown action '{$action}'."];
        }
        if ($err = ShortcutService::keyError($key)) {
            return [$action, $key, $err];
        }
        if ($err = ShortcutService::duplicateError($scope, $companyId, $userId, $action, $key)) {
            return [$action, $key, $err];
        }
        return [$action, $key, null];
    }
}
