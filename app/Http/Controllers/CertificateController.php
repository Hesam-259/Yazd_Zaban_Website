<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use App\Services\CertificateService;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function __construct(private CertificateService $certificates) {}

    public function verifyForm()
    {
        return view('certificates.verify');
    }

    public function verify(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $certificate = $this->certificates->findValid($data['code']);
        if (! $certificate) {
            return back()->withInput()->withErrors(['code' => __('Certificate not found or revoked.')]);
        }

        return redirect()->route('certificates.show', $certificate->code);
    }

    public function show(string $code)
    {
        $certificate = Certificate::query()->with(['user', 'course'])->where('code', strtoupper($code))->first();
        $valid = $certificate && $certificate->isValid();

        return view('certificates.verify', ['certificate' => $valid ? $certificate : null, 'code' => strtoupper($code)]);
    }

    public function print(string $code)
    {
        abort_unless(feature_enabled('certificates'), 404);
        $certificate = $this->certificates->findValid($code);
        abort_unless($certificate, 404);
        $isOwner = auth()->check() && (auth()->id() === $certificate->user_id || auth()->user()->isAdmin());
        abort_unless($isOwner, 403);

        return view('certificates.print', ['certificate' => $certificate]);
    }
}
