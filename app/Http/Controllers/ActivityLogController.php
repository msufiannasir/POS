<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use Illuminate\Http\Request;

class ActivityLogController extends BaseController
{
    //------------- Audit log: recent actions (who did what) -------------\\
    public function index(Request $request)
    {
        $q = ActivityLog::query()
            ->leftJoin('users', 'users.id', '=', 'activity_logs.user_id')
            ->orderBy('activity_logs.id', 'desc');

        if ($request->filled('action'))   $q->where('activity_logs.action', $request->action);
        if ($request->filled('user_id'))  $q->where('activity_logs.user_id', $request->user_id);
        if ($request->boolean('sensitive')) $q->where('activity_logs.sensitive', 1);

        $rows = $q->limit(200)->get([
            'activity_logs.id', 'activity_logs.action', 'activity_logs.entity', 'activity_logs.entity_id',
            'activity_logs.description', 'activity_logs.sensitive', 'activity_logs.created_at',
            'users.username as user',
        ]);

        // Staff who have activity (for the "select a staff member" filter). Derived from this
        // company's logs (ActivityLog is company-scoped), so it can never leak another shop's users.
        $staffIds = ActivityLog::query()->whereNotNull('user_id')->distinct()->pluck('user_id')->all();
        $staff = \App\Models\User::whereIn('id', $staffIds)->orderBy('username')
            ->get(['id', 'username', 'firstname', 'lastname'])
            ->map(fn($u) => [
                'id'   => $u->id,
                'name' => trim($u->firstname . ' ' . $u->lastname) ?: $u->username,
            ])->values();

        return response()->json(['success' => true, 'logs' => $rows, 'staff' => $staff]);
    }
}
