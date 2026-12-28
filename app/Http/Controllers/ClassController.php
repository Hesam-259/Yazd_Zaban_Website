<?php

namespace App\Http\Controllers;

use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Services\Payment\PaymentManager;
use Illuminate\Http\Request;

class ClassController extends Controller
{
    public function index(Request $request)
    {
        if (! feature_enabled('classes')) {
            abort(404);
        }
        $query = ClassSlot::query()->where('is_published', true)->where('starts_at', '>=', now())
            ->with('teacher')
            ->withCount(['bookings as confirmed_count' => fn ($q) => $q->whereIn('status', ClassSlot::OCCUPYING_STATUSES)]);
        if (in_array($request->input('type'), ['private', 'group'], true)) {
            $query->where('type', $request->input('type'));
        }
        if (in_array($request->input('format'), ['online', 'in_person'], true)) {
            $query->where('format', $request->input('format'));
        }
        if (in_array($request->input('level'), config('yazd.levels'), true)) {
            $query->where('level', $request->input('level'));
        }

        $myBookings = $request->user()
            ? ClassBooking::query()->where('user_id', $request->user()->id)->whereNull('cancelled_at')->pluck('status', 'class_slot_id')->all()
            : [];

        return view('classes.index', [
            'slots' => $query->orderBy('starts_at')->paginate(9)->withQueryString(),
            'myBookings' => $myBookings,
            'paymentConfigured' => app(PaymentManager::class)->isConfigured(),
        ]);
    }
}
