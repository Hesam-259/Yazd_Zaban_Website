<?php

/**
 * Real multi-process concurrency checks. Intended only for the MySQL CI test database.
 * Run: DB_CONNECTION=mysql ... php tests/Concurrency/run.php
 */

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentCycle;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Question;
use App\Models\Refund;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\ExerciseService;
use App\Services\PaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

foreach (['APP_ENV' => 'testing', 'PAYMENT_GATEWAY' => 'test'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDriverName() !== 'mysql') {
    fwrite(STDERR, 'Concurrency checks require MySQL. Skipping on '.DB::connection()->getDriverName().".\n");
    exit(0);
}
if (! str_contains((string) config('database.connections.mysql.database'), 'test')) {
    fwrite(STDERR, "Refusing to run destructive concurrency checks outside a test database.\n");
    exit(2);
}

Storage::fake('local');
Storage::fake('public');
Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);
config(['yazd.payment.gateway' => 'test']);

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function runWorkers(string $action, array $argsA, array $argsB): array
{
    $barrier = sys_get_temp_dir().'/yz-concurrency-'.bin2hex(random_bytes(6));
    $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'PAYMENT_GATEWAY' => 'test']);
    $procs = [];
    $pipes = [];
    foreach ([$argsA, $argsB] as $i => $args) {
        $cmd = [PHP_BINARY, __DIR__.'/worker.php', $action, json_encode($args), $barrier];
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], dirname(__DIR__, 2), $env);
        check(is_resource($procs[$i]), 'Could not start worker');
    }
    $until = microtime(true) + 10;
    while (microtime(true) < $until) {
        $ready = @file($barrier.'.ready') ?: [];
        if (count($ready) >= 2) {
            break;
        }
        usleep(20000);
    }
    touch($barrier);
    $outputs = [];
    foreach ($procs as $i => $proc) {
        $out = stream_get_contents($pipes[$i][1]);
        $err = stream_get_contents($pipes[$i][2]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        $code = proc_close($proc);
        $parsed = json_decode(trim($out), true);
        if (! is_array($parsed)) {
            throw new RuntimeException("Worker $i returned invalid output (exit $code): $out $err");
        }
        $outputs[] = $parsed;
    }
    @unlink($barrier);
    @unlink($barrier.'.ready');

    return $outputs;
}

$failures = [];

// 1. Two simultaneous payment callbacks must create one fulfillment.
try {
    $student = User::where('phone', '09120000002')->firstOrFail();
    $course = Course::where('slug', 'b2-fluency')->firstOrFail();
    $payments = app(PaymentService::class);
    $order = $payments->createOrder($student, $course);
    $payments->startPayment($order);
    $authority = (string) $order->fresh()->authority;
    $out = runWorkers('payment_callback', ['authority' => $authority], ['authority' => $authority]);
    check(($out[0]['ok'] ?? false) && ($out[1]['ok'] ?? false), 'Payment callback workers failed: '.json_encode($out));
    check($order->fresh()->status === 'paid', 'Order was not paid.');
    check(Payment::where('order_id', $order->id)->where('status', 'verified')->count() === 1, 'Payment not verified exactly once.');
    check(Enrollment::where('user_id', $student->id)->where('course_id', $course->id)->where('status', 'active')->count() === 1, 'Enrollment duplicated.');
    echo "PASS payment callback race\n";
} catch (Throwable $e) {
    $failures[] = 'payment callback race: '.$e->getMessage();
}

// 2. Two refund requests must not reserve more than the paid amount.
try {
    $student = User::where('phone', '09120000002')->firstOrFail();
    $course = Course::where('slug', 'c1-advanced')->firstOrFail();
    $payments = app(PaymentService::class);
    $order = $payments->createOrder($student, $course);
    $payments->startPayment($order);
    $payments->handleCallback('test', ['Authority' => $order->fresh()->authority, 'Status' => 'OK']);
    $order->refresh();
    $amount = intdiv((int) $order->total_amount * 2, 3);
    $out = runWorkers('refund_request', ['order_id' => $order->id, 'amount' => $amount], ['order_id' => $order->id, 'amount' => $amount]);
    $okCount = count(array_filter($out, fn ($r) => $r['ok'] ?? false));
    check($okCount === 1, 'Expected exactly one refund request to succeed: '.json_encode($out));
    check((int) Refund::where('order_id', $order->id)->sum('amount') <= (int) $order->total_amount, 'Refunds over-allocated.');
    echo "PASS refund race\n";
} catch (Throwable $e) {
    $failures[] = 'refund race: '.$e->getMessage();
}

// 2b. Two refunds cannot both be marked processed above the paid amount.
try {
    $student = User::where('phone', '09120000002')->firstOrFail();
    $course = Course::where('slug', 'b2-fluency')->firstOrFail();
    $order = Order::where('user_id', $student->id)->where('orderable_type', Course::class)->where('orderable_id', $course->id)->where('status', 'paid')->firstOrFail();
    $amount = intdiv((int) $order->total_amount * 2, 3);
    $first = Refund::create(['order_id' => $order->id, 'requested_by' => $student->id, 'amount' => $amount, 'reason' => 'Concurrency process A', 'status' => 'processing']);
    $second = Refund::create(['order_id' => $order->id, 'requested_by' => $student->id, 'amount' => $amount, 'reason' => 'Concurrency process B', 'status' => 'processing']);
    $out = runWorkers(
        'refund_process',
        ['refund_id' => $first->id, 'reference' => 'REF-A'],
        ['refund_id' => $second->id, 'reference' => 'REF-B'],
    );
    $okCount = count(array_filter($out, fn ($r) => $r['ok'] ?? false));
    check($okCount === 1, 'Expected exactly one processed refund to succeed: '.json_encode($out));
    $processed = Refund::where('order_id', $order->id)->where('status', 'processed')->orderBy('id')->pluck('amount')->sum();
    check($processed <= (int) $order->total_amount, 'Processed refunds over-allocated.');
    echo "PASS refund processing race\n";
} catch (Throwable $e) {
    $failures[] = 'refund processing race: '.$e->getMessage();
}

// 3. Two concurrent progress reports must not multiply credited time.
try {
    $student = User::where('phone', '09120000002')->firstOrFail();
    $course = Course::where('slug', 'b1-foundation')->firstOrFail();
    app(EnrollmentService::class)->enroll($student, $course);
    $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
    $out = runWorkers(
        'progress',
        ['user_id' => $student->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id, 'watched_seconds' => 9999],
        ['user_id' => $student->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id, 'watched_seconds' => 9999],
    );
    check(($out[0]['ok'] ?? false) && ($out[1]['ok'] ?? false), 'Progress workers failed: '.json_encode($out));
    $watched = (int) LessonProgress::where('user_id', $student->id)->where('lesson_id', $lesson->id)->whereNotNull('cycle_id')->value('watched_seconds');
    check($watched <= 10, "Concurrent progress added too much time: $watched");
    echo "PASS progress race\n";
} catch (Throwable $e) {
    $failures[] = 'progress race: '.$e->getMessage();
}

// 4. Two concurrent submissions of one attempt must finalize it once.
try {
    $student = User::where('phone', '09120000002')->firstOrFail();
    $exercise = Exercise::create([
        'title' => 'Concurrency objective', 'slug' => 'concurrency-objective-'.uniqid(),
        'type' => 'grammar', 'level' => 'B1', 'difficulty' => 'easy', 'is_published' => true,
    ]);
    $question = Question::create([
        'exercise_id' => $exercise->id, 'type' => 'true_false', 'question' => 'True?',
        'options' => ['True', 'False'], 'correct_answer' => 'true', 'points' => 1, 'position' => 1,
    ]);
    $attempt = app(ExerciseService::class)->startAttempt($student, $exercise);
    $args = ['user_id' => $student->id, 'exercise_id' => $exercise->id, 'attempt_id' => $attempt->id, 'answers' => [$question->id => 'true']];
    $out = runWorkers('exercise_submit', $args, $args);
    check(($out[0]['ok'] ?? false) && ($out[1]['ok'] ?? false), 'Submit workers failed: '.json_encode($out));
    $attempt->refresh();
    check($attempt->status === 'graded' && (float) $attempt->score === 1.0, 'Attempt was not graded exactly once.');
    check(ExerciseAttempt::where('exercise_id', $exercise->id)->where('user_id', $student->id)->count() === 1, 'Attempt duplicated.');
    echo "PASS exercise submit race\n";
} catch (Throwable $e) {
    $failures[] = 'exercise submit race: '.$e->getMessage();
}

// 5. Two simultaneous certificate issuance calls must create one certificate.
try {
    $student = User::where('phone', '09120000002')->firstOrFail();
    $course = Course::create([
        'title' => 'Concurrency cert', 'slug' => 'concurrency-cert-'.uniqid(), 'description' => 'Course',
        'level' => 'B1', 'price' => 0, 'status' => 'published', 'completion_min_watch_percent' => 80,
        'completion_require_exercises' => false, 'certificate_enabled' => true,
    ]);
    $lesson = Lesson::create([
        'course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'cert-lesson-'.uniqid(),
        'type' => 'text', 'content' => 'Read', 'duration_minutes' => 1, 'position' => 1,
    ]);
    $now = now();
    $enrollment = Enrollment::create([
        'user_id' => $student->id, 'course_id' => $course->id, 'source' => 'free',
        'status' => 'active', 'enrolled_at' => $now, 'completed_at' => $now,
    ]);
    $cycle = EnrollmentCycle::create([
        'enrollment_id' => $enrollment->id, 'user_id' => $student->id, 'course_id' => $course->id,
        'source' => 'free', 'status' => 'completed', 'started_at' => $now, 'completed_at' => $now,
        'curriculum_version' => 'v1', 'required_lesson_ids' => [$lesson->id], 'required_exercise_ids' => [],
        'completion_policy' => [
            'completion_min_watch_percent' => 80, 'completion_require_exercises' => false,
            'certificate_enabled' => true, 'lesson_durations' => [(string) $lesson->id => 60],
        ],
        'completion_min_watch_percent' => 80, 'completion_require_exercises' => false,
    ]);
    $enrollment->update(['current_cycle_id' => $cycle->id]);
    LessonProgress::create([
        'user_id' => $student->id, 'lesson_id' => $lesson->id, 'course_id' => $course->id,
        'cycle_id' => $cycle->id, 'watched_seconds' => 60, 'last_position_seconds' => 60,
        'completed_at' => $now, 'last_activity_at' => $now,
    ]);
    $out = runWorkers('cert_issue', ['user_id' => $student->id, 'course_id' => $course->id], ['user_id' => $student->id, 'course_id' => $course->id]);
    check(($out[0]['ok'] ?? false) && ($out[1]['ok'] ?? false), 'Certificate workers failed: '.json_encode($out));
    check(Certificate::where('user_id', $student->id)->where('course_id', $course->id)->where('cycle_id', $cycle->id)->count() === 1, 'Certificate duplicated.');
    echo "PASS certificate issuance race\n";
} catch (Throwable $e) {
    $failures[] = 'certificate issuance race: '.$e->getMessage();
}

if ($failures) {
    fwrite(STDERR, "Concurrency failures:\n- ".implode("\n- ", $failures)."\n");
    exit(1);
}
echo "All concurrency checks passed.\n";
