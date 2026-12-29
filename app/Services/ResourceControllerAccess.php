<?php

namespace App\Services;

use App\Models\LearningResource;

/** Shared resource download authorization without controller coupling. */
class ResourceControllerAccess
{
    public function __construct(private EnrollmentService $enrollments) {}

    public function canDownload($user, LearningResource $resource): bool
    {
        if (! feature_enabled('resources')) {
            return false;
        }
        if ($resource->is_free) {
            return true;
        }
        if (! $user || ! $user->is_active) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (! $resource->course_id) {
            return false;
        }
        $course = $resource->course;

        return $course ? $this->enrollments->hasAccess($user, $course) : false;
    }
}
