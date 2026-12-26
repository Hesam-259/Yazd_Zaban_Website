<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArticleComment;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Report;
use App\Models\Review;
use App\Models\Submission;
use App\Models\User;
use App\Services\Payment\PaymentManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $paidRevenue = (int) Order::query()->where('status', 'paid')->sum('total_amount');

        return view('admin.dashboard', [
            'stats' => [
                'students' => User::where('role', 'student')->count(),
                'teachers' => User::where('role', 'teacher')->count(),
                'admins' => User::where('role', 'admin')->count(),
                'inactive_users' => User::where('is_active', false)->count(),
                'courses' => Course::count(),
                'published_courses' => Course::where('status', 'published')->count(),
                'enrollments' => Enrollment::where('status', 'active')->count(),
                'upcoming_sessions' => DiscussionSession::upcoming()->count(),
                'pending_reviews' => Review::where('status', 'pending')->count(),
                'pending_comments' => ArticleComment::where('status', 'pending')->count(),
                'pending_submissions' => Submission::where('status', 'pending')->count(),
                'open_reports' => Report::where('status', 'open')->count(),
                'paid_orders' => Order::where('status', 'paid')->count(),
                'paid_revenue' => $paidRevenue,
                'certificates' => Certificate::count(),
            ],
            'recentUsers' => User::latest()->limit(6)->get(),
            'recentOrders' => Order::with('user')->latest()->limit(6)->get(),
            'pendingSubmissions' => Submission::with(['user', 'exercise'])->where('status', 'pending')->latest()->limit(5)->get(),
            'upcomingSessions' => DiscussionSession::query()->where('starts_at', '>=', now())->where('is_published', true)->with('teacher')->orderBy('starts_at')->limit(5)->get(),
            'recentLogs' => DB::table('audit_logs')->latest('created_at')->limit(8)->get(),
            'system' => [
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'timezone' => config('app.timezone'),
                'payment_gateway' => config('yazd.payment.gateway'),
                'payment_configured' => app(PaymentManager::class)->isConfigured() && config('yazd.payment.gateway') !== 'test',
                'sms_driver' => config('yazd.sms.driver'),
                'mail_mailer' => config('mail.default'),
                'queue' => config('queue.default'),
                'debug' => config('app.debug'),
            ],
        ]);
    }
}
