<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $query = AuditLog::query()->with('user');
        if ($q = trim((string) $request->input('q'))) {
            $query->where('action', 'like', "%{$q}%");
        }

        return view('admin.logs', ['logs' => $query->latest('created_at')->paginate(30)->withQueryString()]);
    }
}
