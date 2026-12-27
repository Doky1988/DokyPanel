<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    public function index(Request $request): View
    {
        if ($user = $request->user()) {
            $latestId = (int) AuditLog::max('id');
            if ($latestId > (int) ($user->audit_last_seen_id ?? 0)) {
                $user->audit_last_seen_id = $latestId;
                $user->saveQuietly();
            }
        }

        $query = AuditLog::with('user')->latest('id');

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function ($q) use ($like) {
                $q->where('action', 'like', $like)
                    ->orWhere('subject', 'like', $like)
                    ->orWhere('details', 'like', $like)
                    ->orWhere('ip', 'like', $like);
            });
        }

        return view('audit.index', [
            'logs' => $query->paginate(25)->withQueryString(),
            'search' => $search,
        ]);
    }
}
