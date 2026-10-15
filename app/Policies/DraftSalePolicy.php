<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class DraftSalePolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user owns the draft.
     *
     * Only consulted for users whose role lacks 'record_view'; the POS gates the
     * draft actions themselves on the 'Sales_pos' permission.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\DraftSale  $draft
     * @return mixed
     */
    public function check_record(User $user, $draft)
    {
        return $user->id === $draft->user_id;
    }
}
