<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Admin Management — dedicated platform super-admin accounts (SaaS command center).
 *
 * A super-admin = users.is_super_admin = 1 AND company_id = NULL (gated by EnsureSuperAdmin).
 * These are SEPARATE logins from any shop's users — a dedicated email+password for the panel.
 * Guardrails: email unique, password hashed (bcrypt), and the LAST active super-admin can never
 * be disabled or deleted (no self-lockout).
 */
class AdminController extends Controller
{
    /** Base query for platform super-admins (bypass the tenant scope; they have no company). */
    private function adminsQuery()
    {
        return User::withoutGlobalScopes()->where('is_super_admin', 1)->whereNull('deleted_at');
    }

    public function index()
    {
        $admins = $this->adminsQuery()->orderBy('id')
            ->get(['id', 'firstname', 'lastname', 'username', 'email', 'phone', 'statut', 'created_at']);
        return response()->json(['admins' => $admins]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'firstname' => 'required|string|max:191',
            'lastname'  => 'nullable|string|max:191',
            'email'     => 'required|email|unique:users,email',
            'username'  => 'nullable|string|max:191|unique:users,username',
            'phone'     => 'nullable|string|max:40',
            'password'  => 'required|string|min:8',
        ]);

        $user = new User();
        $user->forceFill([
            'firstname'      => $data['firstname'],
            'lastname'       => $data['lastname'] ?? '',
            'username'       => $data['username'] ?? $data['email'],
            'email'          => $data['email'],
            'phone'          => $data['phone'] ?? '',
            'password'       => Hash::make($data['password']),
            'statut'             => 1,
            'is_super_admin'     => 1,
            'company_id'         => null,   // a platform admin belongs to no tenant
            'role_id'            => 1,      // mirror the existing platform super-admin
            'is_all_warehouses'  => 1,
        ])->save();

        \App\Models\ActivityLog::record('admin.create', 'Created super-admin ' . $user->email, 'user', $user->id, true);

        return response()->json(['success' => true, 'id' => $user->id], 201);
    }

    public function resetPassword(Request $request, $id)
    {
        $data = $request->validate(['password' => 'required|string|min:8']);
        $admin = $this->adminsQuery()->findOrFail($id);
        $admin->forceFill(['password' => Hash::make($data['password'])])->save();
        \App\Models\ActivityLog::record('admin.reset_password', 'Reset password for super-admin ' . $admin->email, 'user', $admin->id, true);
        return response()->json(['success' => true]);
    }

    /** Enable/disable a super-admin. Can't disable the last active one. */
    public function setActive(Request $request, $id)
    {
        $data  = $request->validate(['statut' => 'required|boolean']);
        $admin = $this->adminsQuery()->findOrFail($id);

        if (!$data['statut'] && $this->activeCount() <= 1 && $admin->statut) {
            return response()->json(['message' => 'Cannot disable the last active super-admin.'], 422);
        }
        $admin->statut = $data['statut'] ? 1 : 0;
        $admin->save();
        return response()->json(['success' => true]);
    }

    /** Delete a super-admin. Can't delete the last active one, nor yourself. */
    public function destroy(Request $request, $id)
    {
        $admin = $this->adminsQuery()->findOrFail($id);

        if ((int) $id === (int) optional($request->user())->id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }
        if ($this->activeCount() <= 1 && $admin->statut) {
            return response()->json(['message' => 'Cannot delete the last active super-admin.'], 422);
        }
        $admin->delete(); // soft delete
        \App\Models\ActivityLog::record('admin.delete', 'Deleted super-admin ' . $admin->email, 'user', $admin->id, true);
        return response()->json(['success' => true]);
    }

    private function activeCount(): int
    {
        return (int) $this->adminsQuery()->where('statut', 1)->count();
    }
}
