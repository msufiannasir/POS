<?php

namespace App\Policies;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Authorization for Quick Sale shortcut management.
 *
 * - manageCompany : gated by the `quick_sale_shortcuts_company` permission.
 * - Personal (own) shortcuts are always allowed for the authenticated user and
 *   are handled directly in the controller (no permission required), so there
 *   is no ability method for them here.
 */
class QuickSaleShortcutPolicy
{
    use HandlesAuthorization;

    public function manageCompany(User $user)
    {
        $permission = Permission::where('name', 'quick_sale_shortcuts_company')->first();
        if (!$permission) {
            return false;
        }
        return $user->hasRole($permission->roles);
    }
}
