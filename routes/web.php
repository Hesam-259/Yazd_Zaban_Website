<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\BlogInteractionController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\DiscussionController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PlacementController;
use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\ProtectedMediaController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\Student;
use App\Http\Controllers\Teacher;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public website
|--------------------------------------------------------------------------
*/
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/courses', [CourseController::class, 'index'])->name('courses.index');
Route::get('/courses/{slug}', [CourseController::class, 'show'])->name('courses.show');

Route::get('/resources', [ResourceController::class, 'index'])->name('resources.index');
Route::get('/resources/{slug}', [ResourceController::class, 'show'])->name('resources.show');
Route::get('/resources/{slug}/download', [ResourceController::class, 'download'])->name('resources.download');

Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

Route::get('/free-discussion', [DiscussionController::class, 'index'])->name('discussion.index');
Route::get('/free-discussion/{slug}', [DiscussionController::class, 'show'])->name('discussion.show');

Route::get('/classes', [ClassController::class, 'index'])->name('classes.index');

Route::get('/placement', [PlacementController::class, 'index'])->name('placement.index');
Route::post('/placement', [PlacementController::class, 'submit'])->middleware('throttle:20,1,placement-submit')->name('placement.submit');
Route::get('/placement/result', [PlacementController::class, 'result'])->name('placement.result');

Route::get('/community', [CommunityController::class, 'index'])->name('community.index');
Route::get('/community/{slug}', [CommunityController::class, 'show'])->name('community.show');

Route::get('/about', [PageController::class, 'about'])->name('about');
Route::get('/contact', [PageController::class, 'contact'])->name('contact');
Route::post('/contact', [PageController::class, 'contactStore'])->middleware('throttle:10,1,contact-store')->name('contact.store');
Route::get('/faq', [PageController::class, 'faq'])->name('faq');
Route::get('/p/{slug}', [PageController::class, 'show'])->name('pages.show');

Route::get('/certificates/verify', [CertificateController::class, 'verifyForm'])->name('certificates.verify');
Route::post('/certificates/verify', [CertificateController::class, 'verify'])->middleware('throttle:20,1,certificates-verify-submit')->name('certificates.verify.submit');
Route::get('/certificates/{code}', [CertificateController::class, 'show'])->name('certificates.show');
Route::get('/certificates/{code}/print', [CertificateController::class, 'print'])->middleware('auth')->name('certificates.print');

Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])->middleware('throttle:10,1,newsletter-subscribe')->name('newsletter.subscribe');
Route::get('/newsletter/unsubscribe/{token}', [NewsletterController::class, 'unsubscribeConfirm'])->name('newsletter.unsubscribe');
Route::post('/newsletter/unsubscribe/{token}', [NewsletterController::class, 'unsubscribe'])->middleware('throttle:20,1,newsletter-unsubscribe-confirm')->name('newsletter.unsubscribe.confirm');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::view('/offline', 'offline')->name('offline');
Route::post('/theme', [PreferenceController::class, 'theme'])->name('theme.update');
Route::get('/locale/{locale}', [PreferenceController::class, 'locale'])->name('locale.update');

Route::get('/payments/callback/{gateway}', [PaymentController::class, 'callback'])->name('payments.callback');

// Protected media: authorization is checked inside the controller for each request.
Route::get('/media/protected/{type}/{id}/{field}', [ProtectedMediaController::class, 'show'])
    ->whereNumber('id')->whereIn('type', ['lesson', 'exercise', 'question', 'resource'])->name('media.protected');
Route::middleware(['auth', 'active'])->get('/media/attempt/{attempt}/{question}/{field}', [ProtectedMediaController::class, 'attempt'])
    ->whereNumber('attempt')->whereNumber('question')->whereIn('field', ['image_path', 'audio_url', 'media_url'])->name('media.attempt');

/*
|--------------------------------------------------------------------------
| Authentication (mobile number + OTP)
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    Route::get('/login', [OtpController::class, 'showLogin'])->name('login');
    Route::post('/auth/otp/send', [OtpController::class, 'send'])->middleware('throttle:10,1,auth-send')->name('auth.send');
    Route::get('/auth/verify', [OtpController::class, 'showVerify'])->name('auth.verify');
    Route::post('/auth/verify', [OtpController::class, 'verify'])->middleware('throttle:20,1,auth-verify-submit')->name('auth.verify.submit');
});
Route::post('/logout', [OtpController::class, 'logout'])->middleware('auth')->name('logout');

/*
|--------------------------------------------------------------------------
| Authenticated learner area
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/dashboard', [Student\DashboardController::class, 'index'])->name('dashboard');

    // Learning
    Route::get('/learn/{course:slug}', [Student\LearningController::class, 'course'])->name('learn.course');
    Route::get('/learn/{course:slug}/lessons/{lesson}', [Student\LearningController::class, 'lesson'])->name('learn.lesson');
    Route::post('/learn/{course:slug}/lessons/{lesson}/progress', [Student\LearningController::class, 'progress'])->middleware('throttle:lesson-progress')->name('learn.progress');
    Route::get('/learn/{course:slug}/lessons/{lesson}/attachment', [Student\LearningController::class, 'attachment'])->name('learn.attachment');
    Route::post('/courses/{course:slug}/enroll', [Student\EnrollmentController::class, 'store'])->name('courses.enroll');
    Route::post('/courses/{course:slug}/reviews', [ReviewController::class, 'store'])->name('reviews.store');

    // Exercises
    Route::get('/exercises', [Student\ExerciseController::class, 'index'])->name('exercises.index');
    Route::get('/exercises/attempts/{attempt}', [Student\ExerciseController::class, 'result'])->name('exercises.result');
    Route::get('/exercises/{exercise:slug}', [Student\ExerciseController::class, 'show'])->name('exercises.show');
    Route::post('/exercises/{exercise:slug}/start', [Student\ExerciseController::class, 'start'])->middleware('throttle:20,1,exercises-start')->name('exercises.start');
    Route::post('/exercises/{exercise:slug}/submit', [Student\ExerciseController::class, 'submit'])->middleware('throttle:exercise-submit')->name('exercises.submit');

    // Writing and speaking submissions
    Route::get('/submissions', [Student\SubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/create', [Student\SubmissionController::class, 'create'])->name('submissions.create');
    Route::post('/submissions', [Student\SubmissionController::class, 'store'])->middleware('throttle:10,1,submissions-store')->name('submissions.store');
    Route::get('/submissions/{submission}', [Student\SubmissionController::class, 'show'])->name('submissions.show');
    Route::get('/submissions/{submission}/audio', [Student\SubmissionController::class, 'audio'])->name('submissions.audio');

    // Vocabulary
    Route::get('/vocabulary', [Student\VocabularyController::class, 'index'])->name('vocabulary.index');
    Route::get('/vocabulary/my-words', [Student\VocabularyController::class, 'myWords'])->name('vocabulary.mine');
    Route::get('/vocabulary/study', [Student\VocabularyController::class, 'study'])->name('vocabulary.study');
    Route::post('/vocabulary/review', [Student\VocabularyController::class, 'review'])->name('vocabulary.review');
    Route::get('/vocabulary/decks/{deck:slug}', [Student\VocabularyController::class, 'deck'])->name('vocabulary.deck');
    Route::post('/vocabulary/words/{word}/add', [Student\VocabularyController::class, 'addWord'])->name('vocabulary.add-word');

    // Bookings
    Route::get('/bookings', [Student\BookingController::class, 'index'])->name('bookings.index');
    Route::post('/free-discussion/{session:slug}/book', [Student\BookingController::class, 'bookDiscussion'])->name('bookings.discussion.store');
    Route::post('/bookings/discussion/{registration}/cancel', [Student\BookingController::class, 'cancelDiscussion'])->name('bookings.discussion.cancel');
    Route::post('/classes/{slot}/book', [Student\BookingController::class, 'bookClass'])->name('bookings.class.store');
    Route::post('/bookings/class/{booking}/cancel', [Student\BookingController::class, 'cancelClass'])->name('bookings.class.cancel');

    // Orders and payments
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/pay', [PaymentController::class, 'payOrder'])->name('orders.pay');

    // Profile, notifications, messages
    Route::get('/profile', [Student\ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [Student\ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/phone/request', [Student\ProfileController::class, 'requestPhoneChange'])->middleware('throttle:5,1,profile-phone-request')->name('profile.phone.request');
    Route::post('/profile/phone/verify', [Student\ProfileController::class, 'verifyPhoneChange'])->middleware('throttle:10,1,profile-phone-verify')->name('profile.phone.verify');
    Route::get('/notifications', [Student\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [Student\NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{id}', [Student\NotificationController::class, 'read'])->name('notifications.read');

    Route::get('/messages', [Student\MessageController::class, 'index'])->name('messages.index');
    Route::post('/messages/start', [Student\MessageController::class, 'start'])->middleware('throttle:10,1,messages-start')->name('messages.start');
    Route::get('/messages/{conversation}', [Student\MessageController::class, 'show'])->name('messages.show');
    Route::post('/messages/{conversation}', [Student\MessageController::class, 'store'])->middleware('throttle:30,1,messages-store')->name('messages.store');

    // Certificates
    Route::get('/my/certificates', [Student\ReviewListController::class, 'certificates'])->name('certificates.mine');
    Route::get('/my/certificates/{certificate}', [Student\ReviewListController::class, 'certificate'])->name('certificates.mine.show');

    // Community participation
    Route::post('/community', [CommunityController::class, 'store'])->name('community.store')->middleware('throttle:20,1,community-store');
    Route::post('/community/{slug}/reply', [CommunityController::class, 'reply'])->name('community.reply')->middleware('throttle:30,1,community-reply');
    Route::post('/community/{slug}/replies/{reply}/answer', [CommunityController::class, 'markAnswer'])->middleware('throttle:20,1,community-answer')->name('community.answer');
    Route::post('/report', [CommunityController::class, 'report'])->middleware('throttle:10,1,report-store')->name('report.store');
    Route::post('/blog/{slug}/comments', [BlogInteractionController::class, 'comment'])->name('blog.comment')->middleware('throttle:10,1,blog-comment');
});

/*
|--------------------------------------------------------------------------
| Teacher area
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'role:teacher,admin'])->prefix('teacher')->name('teacher.')->group(function () {
    Route::get('/', [Teacher\DashboardController::class, 'index'])->name('dashboard');
    Route::get('/courses', [Teacher\CourseController::class, 'index'])->name('courses');
    Route::get('/courses/{course}', [Teacher\CourseController::class, 'show'])->name('course');
    Route::get('/courses/{course}/lessons/{lesson}/edit', [Teacher\LessonController::class, 'edit'])->name('lesson.edit');
    Route::put('/courses/{course}/lessons/{lesson}', [Teacher\LessonController::class, 'update'])->name('lesson.update');
    Route::get('/sessions', [Teacher\SessionController::class, 'index'])->name('sessions');
    Route::get('/sessions/{session}', [Teacher\SessionController::class, 'show'])->name('session');
    Route::post('/sessions/{session}/records', [Teacher\SessionController::class, 'updateRecord'])->name('session.record');
    Route::get('/submissions', [Teacher\SubmissionController::class, 'index'])->name('submissions');
    Route::get('/submissions/{submission}', [Teacher\SubmissionController::class, 'show'])->name('submission');
    Route::post('/submissions/{submission}/grade', [Teacher\SubmissionController::class, 'grade'])->name('submission.grade');
    Route::get('/exercise-attempts', [Teacher\ExerciseAttemptController::class, 'index'])->name('exercise-attempts.index');
    Route::post('/exercise-attempts/{attempt}/grade', [Teacher\ExerciseAttemptController::class, 'grade'])->name('exercise-attempts.grade');
    Route::get('/schedule', [Teacher\ScheduleController::class, 'index'])->name('schedule');
    Route::post('/availability', [Teacher\ScheduleController::class, 'storeAvailability'])->name('availability.store');
    Route::delete('/availability/{availability}', [Teacher\ScheduleController::class, 'destroyAvailability'])->name('availability.destroy');
    Route::post('/slots', [Teacher\ScheduleController::class, 'storeSlot'])->name('slot.store');
    Route::delete('/slots/{slot}', [Teacher\ScheduleController::class, 'destroySlot'])->name('slot.destroy');
});

/*
|--------------------------------------------------------------------------
| Administrator panel
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [Admin\DashboardController::class, 'index'])->name('dashboard');

    // Courses and curriculum (custom controller)
    Route::get('/courses', [Admin\CourseController::class, 'index'])->name('courses.index');
    Route::get('/courses/create', [Admin\CourseController::class, 'create'])->name('courses.create');
    Route::post('/courses', [Admin\CourseController::class, 'store'])->name('courses.store');
    Route::get('/courses/{course}/edit', [Admin\CourseController::class, 'edit'])->name('courses.edit');
    Route::put('/courses/{course}', [Admin\CourseController::class, 'update'])->name('courses.update');
    Route::delete('/courses/{course}', [Admin\CourseController::class, 'destroy'])->name('courses.destroy');
    Route::get('/courses/{course}/content', [Admin\CourseController::class, 'content'])->name('courses.content');
    Route::post('/courses/{course}/chapters', [Admin\CourseController::class, 'storeChapter'])->name('courses.chapters.store');
    Route::put('/courses/{course}/chapters/{chapter}', [Admin\CourseController::class, 'updateChapter'])->name('courses.chapters.update');
    Route::delete('/courses/{course}/chapters/{chapter}', [Admin\CourseController::class, 'destroyChapter'])->name('courses.chapters.destroy');
    Route::post('/courses/{course}/chapters/{chapter}/move/{direction}', [Admin\CourseController::class, 'moveChapter'])->name('courses.chapters.move');
    Route::post('/courses/{course}/lessons', [Admin\CourseController::class, 'storeLesson'])->name('courses.lessons.store');
    Route::get('/courses/{course}/lessons/{lesson}/edit', [Admin\CourseController::class, 'editLesson'])->name('courses.lessons.edit');
    Route::put('/courses/{course}/lessons/{lesson}', [Admin\CourseController::class, 'updateLesson'])->name('courses.lessons.update');
    Route::delete('/courses/{course}/lessons/{lesson}', [Admin\CourseController::class, 'destroyLesson'])->name('courses.lessons.destroy');
    Route::post('/courses/{course}/lessons/{lesson}/move/{direction}', [Admin\CourseController::class, 'moveLesson'])->name('courses.lessons.move');

    // Generic CRUD resources
    Route::resource('users', Admin\UserController::class)->except(['show']);
    Route::resource('categories', Admin\CategoryController::class)->except(['show']);
    Route::resource('articles', Admin\ArticleController::class)->except(['show']);
    Route::resource('pages', Admin\PageController::class)->except(['show']);
    Route::resource('faqs', Admin\FaqController::class)->except(['show']);
    Route::resource('homepage-sections', Admin\HomepageSectionController::class)->except(['show']);
    Route::resource('resources', Admin\LearningResourceController::class)->except(['show']);
    Route::resource('coupons', Admin\CouponController::class)->except(['show']);
    Route::resource('discussion-sessions', Admin\DiscussionSessionController::class)->except(['show']);
    Route::resource('class-slots', Admin\ClassSlotController::class)->except(['show']);
    Route::resource('exercises', Admin\ExerciseController::class)->except(['show']);
    Route::resource('questions', Admin\QuestionController::class)->except(['show']);
    Route::resource('vocabulary-decks', Admin\VocabularyDeckController::class)->except(['show']);
    Route::resource('vocabulary-words', Admin\VocabularyWordController::class)->except(['show']);
    Route::resource('placement-questions', Admin\PlacementQuestionController::class)->except(['show']);

    // Settings
    Route::get('/settings', [Admin\SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [Admin\SettingsController::class, 'update'])->name('settings.update');

    // Media library
    Route::get('/media', [Admin\MediaController::class, 'index'])->name('media.index');
    Route::post('/media', [Admin\MediaController::class, 'store'])->name('media.store');
    Route::delete('/media/{asset}', [Admin\MediaController::class, 'destroy'])->name('media.destroy');

    // Moderation
    Route::get('/moderation/reviews', [Admin\ModerationController::class, 'reviews'])->name('moderation.reviews');
    Route::post('/moderation/reviews/{review}', [Admin\ModerationController::class, 'updateReview'])->name('moderation.reviews.update');
    Route::get('/moderation/comments', [Admin\ModerationController::class, 'comments'])->name('moderation.comments');
    Route::post('/moderation/comments/{comment}', [Admin\ModerationController::class, 'updateComment'])->name('moderation.comments.update');
    Route::get('/moderation/reports', [Admin\ModerationController::class, 'reports'])->name('moderation.reports');
    Route::post('/moderation/reports/{report}', [Admin\ModerationController::class, 'resolveReport'])->name('moderation.reports.update');
    Route::get('/moderation/community', [Admin\ModerationController::class, 'community'])->name('moderation.community');
    Route::post('/moderation/posts/{post}', [Admin\ModerationController::class, 'updatePost'])->name('moderation.posts.update');
    Route::post('/moderation/replies/{reply}', [Admin\ModerationController::class, 'updateReply'])->name('moderation.replies.update');

    // Orders and refunds
    Route::get('/orders', [Admin\OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{order}', [Admin\OrderController::class, 'show'])->name('orders.show');
    Route::post('/orders/{order}/refund', [Admin\OrderController::class, 'refund'])->name('orders.refund');
    Route::post('/orders/{order}/payments/{payment}/reconcile', [Admin\OrderController::class, 'reconcile'])->name('orders.reconcile');
    Route::get('/refunds', [Admin\OrderController::class, 'refunds'])->name('refunds.index');
    Route::post('/refunds/{refund}', [Admin\OrderController::class, 'updateRefund'])->name('refunds.update');

    // Newsletter, audit logs, certificates, contact messages
    Route::get('/newsletter', [Admin\NewsletterController::class, 'index'])->name('newsletter.index');
    Route::get('/newsletter/export', [Admin\NewsletterController::class, 'export'])->name('newsletter.export');
    Route::get('/logs', [Admin\AuditLogController::class, 'index'])->name('logs.index');
    Route::get('/certificates', [Admin\CertificateController::class, 'index'])->name('certificates.index');
    Route::post('/certificates/{certificate}/revoke', [Admin\CertificateController::class, 'revoke'])->name('certificates.revoke');
    Route::post('/certificates/{certificate}/restore', [Admin\CertificateController::class, 'restore'])->name('certificates.restore');
    Route::get('/contact-messages', [Admin\ContactMessageController::class, 'index'])->name('contact-messages.index');
    Route::post('/contact-messages/{message}/read', [Admin\ContactMessageController::class, 'read'])->name('contact-messages.read');
});
