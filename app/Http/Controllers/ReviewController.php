<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Review;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function store(Request $request, Course $course)
    {
        abort_unless(feature_enabled('courses'), 404);
        abort_unless($course->isPublished(), 404);
        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        $enrolled = $course->enrollments()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        if (! $enrolled) {
            return back()->withErrors(['rating' => __('Only enrolled students can review this course.')]);
        }
        Review::query()->updateOrCreate(
            ['course_id' => $course->id, 'user_id' => $request->user()->id],
            ['rating' => $data['rating'], 'comment' => $data['comment'] ?? null, 'status' => 'pending'],
        );

        return back()->with('status', __('Your review is waiting for approval.'));
    }
}
