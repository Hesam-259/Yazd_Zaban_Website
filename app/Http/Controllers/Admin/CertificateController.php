<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Services\AuditService;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function index(Request $request)
    {
        $query = Certificate::query()->with(['user', 'course']);
        if ($q = trim((string) $request->input('q'))) {
            $query->where('code', 'like', "%{$q}%")->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%"));
        }

        return view('admin.certificates', ['certificates' => $query->latest('issued_at')->paginate(20)->withQueryString()]);
    }

    public function revoke(Request $request, Certificate $certificate)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $certificate->update(['revoked_at' => now(), 'revocation_reason' => $data['reason']]);
        AuditService::log('admin.certificate.revoke', $certificate, ['reason' => $data['reason']]);

        return back()->with('status', __('Saved.'));
    }

    public function restore(Certificate $certificate)
    {
        // Revoked certificates are historical records. They are never revived with the old code.
        return back()->withErrors(['certificate' => __('A revoked certificate cannot be restored. The learner needs a new completion and certificate.')]);
    }
}
