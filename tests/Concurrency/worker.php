<?php

/**
 * Separate-process worker for real database concurrency checks.
 * Usage: php tests/Concurrency/worker.php <action> '<json-args>' <barrier-file>
 */

use App\Models\Course;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\EnrollmentService;
use App\Services\ExerciseService;
use App\Services\PaymentService;
use Illuminate\Contracts\Console\Kernel;

foreach (['APP_ENV' => 'testing', 'PAYMENT_GATEWAY' => 'test'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['yazd.payment.gateway' => 'test']);

$action = $argv[1] ?? '';
$args = json_decode($argv[2] ?? '{}', true) ?: [];
$barrier = $argv[3] ?? '';

if ($barrier !== '') {
    file_put_contents($barrier.'.ready', getmypid()."\n", FILE_APPEND | LOCK_EX);
    $until = microtime(true) + 15;
    while (! file_exists($barrier) && microtime(true) < $until) {
        usleep(2000);
    }
}

try {
    $result = match ($action) {
        'payment_callback' => (function () use ($args) {
            $outcome = app(PaymentService::class)->handleCallback('test', [
                'Authority' => (string) $args['authority'],
                'Status' => 'OK',
            ]);

            return ['state' => $outcome->state, 'order_status' => $outcome->order->fresh()->status];
        })(),
        'cert_issue' => (function () use ($args) {
            $certificate = app(CertificateService::class)->issueIfEligible(
                User::query()->findOrFail((int) $args['user_id']),
                Course::query()->findOrFail((int) $args['course_id']),
            );

            return ['certificate_id' => $certificate?->id];
        })(),
        'refund_request' => (function () use ($args) {
            $refund = app(PaymentService::class)->requestRefund(
                Order::query()->findOrFail((int) $args['order_id']),
                (int) $args['amount'],
                'Concurrent refund test',
            );

            return ['refund_id' => $refund->id];
        })(),
        'refund_process' => (function () use ($args) {
            $refund = app(PaymentService::class)->updateRefund(
                Refund::query()->findOrFail((int) $args['refund_id']),
                'processed',
                null,
                (string) $args['reference'],
            );

            return ['refund_id' => $refund->id, 'status' => $refund->status];
        })(),
        'progress' => (function () use ($args) {
            $progress = app(EnrollmentService::class)->recordProgress(
                User::query()->findOrFail((int) $args['user_id']),
                Course::query()->findOrFail((int) $args['course_id']),
                Lesson::query()->findOrFail((int) $args['lesson_id']),
                (int) $args['watched_seconds'],
                (int) $args['watched_seconds'],
                false,
            );

            return ['watched_seconds' => (int) $progress->watched_seconds];
        })(),
        'exercise_submit' => (function () use ($args) {
            $outcome = app(ExerciseService::class)->submit(
                User::query()->findOrFail((int) $args['user_id']),
                Exercise::query()->findOrFail((int) $args['exercise_id']),
                $args['answers'] ?? [],
                (int) $args['attempt_id'],
            );

            return ['status' => $outcome['attempt']->status, 'already' => (bool) ($outcome['already'] ?? false)];
        })(),
        default => throw new RuntimeException('Unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e), 'message' => $e->getMessage()]);
}
