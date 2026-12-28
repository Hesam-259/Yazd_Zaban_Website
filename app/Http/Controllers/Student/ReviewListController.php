<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use Illuminate\Http\Request;

class ReviewListController extends Controller
{
    public function certificates(Request $request)
    {
        abort_unless(feature_enabled('certificates'), 404);

        return view('student.certificates', [
            'certificates' => Certificate::query()->where('user_id', $request->user()->id)->with('course')->latest('issued_at')->get(),
        ]);
    }

    public function certificate(Request $request, Certificate $certificate)
    {
        abort_unless(feature_enabled('certificates'), 404);
        abort_unless($certificate->user_id === $request->user()->id || $request->user()->isAdmin(), 403);

        return view('student.certificate', ['certificate' => $certificate->load(['user', 'course'])]);
    }
}
