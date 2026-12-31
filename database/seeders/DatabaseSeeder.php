<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\Category;
use App\Models\ClassSlot;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\Exercise;
use App\Models\Faq;
use App\Models\HomepageSection;
use App\Models\LearningResource;
use App\Models\Lesson;
use App\Models\Page;
use App\Models\PlacementQuestion;
use App\Models\Question;
use App\Models\Review;
use App\Models\Setting;
use App\Models\User;
use App\Models\VocabularyDeck;
use App\Models\VocabularyWord;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Demo content for local development and testing.
 * Every public text item below is sample content. Replace it before launch.
 * The seeder is idempotent: run it again without duplicates.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedSettings();

        // Production only receives default settings. Demo accounts and sample content are
        // never created in production; use `php artisan admin:create` to bootstrap an admin.
        if (app()->isProduction()) {
            $this->command?->warn('Production environment: demo users and sample content were skipped.');

            return;
        }

        $users = $this->seedUsers();
        $admin = $users['admin'];
        $teacher = $users['teacher'];
        $student = $users['student'];

        $this->seedContent($admin, $teacher, $student);
    }

    private function seedSettings(): void
    {
        foreach (config('yazd.public_defaults') as $key => $value) {
            $group = str_starts_with($key, 'feature_') || in_array($key, ['registration_open', 'maintenance_mode', 'booking_waitlist_enabled', 'referral_enabled'], true) ? 'feature' : 'general';
            Setting::query()->firstOrCreate(['key' => $key], ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'group' => $group]);
        }
    }

    /** @return array{admin:User, teacher:User, student:User} */
    private function seedUsers(): array
    {
        $make = function (string $phone, string $name, string $role, string $email, ?string $level = null) {
            $user = User::query()->updateOrCreate(
                ['phone' => $phone],
                [
                    'name' => $name,
                    'email' => $email,
                    'role' => $role,
                    'locale' => 'fa',
                    'theme' => 'system',
                    'cefr_level' => $level,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ],
            );
            if (empty($user->referral_code)) {
                $user->update(['referral_code' => strtoupper(Str::random(8))]);
            }

            return $user;
        };

        // Demo accounts. Login is by OTP; no password is stored.
        $admin = $make('09120000000', 'مدیر نمایشی', 'admin', 'admin@yazdzaban.example');
        $teacher = $make('09120000001', 'استاد نمایشی', 'teacher', 'teacher@yazdzaban.example', 'C2');
        $student = $make('09120000002', 'زبان‌آموز نمایشی', 'student', 'student@yazdzaban.example', 'B1');

        $teacher->update(['headline' => 'مدرس نمایشی زبان انگلیسی', 'bio' => 'این یک پروفایل نمایشی برای توسعه و آزمایش است.']);

        return compact('admin', 'teacher', 'student');
    }

    private function seedContent(User $admin, User $teacher, User $student): void
    {
        $courseCat = Category::query()->updateOrCreate(['slug' => 'general-english'], ['type' => 'course', 'name_fa' => 'انگلیسی عمومی', 'name_en' => 'General English']);
        $skillsCat = Category::query()->updateOrCreate(['slug' => 'skills'], ['type' => 'course', 'name_fa' => 'مهارت‌ها', 'name_en' => 'Skills']);
        $blogCat = Category::query()->updateOrCreate(['slug' => 'learning-tips'], ['type' => 'blog', 'name_fa' => 'نکات یادگیری', 'name_en' => 'Learning tips']);

        $courses = [];
        $defs = [
            ['B1', 'انگلیسی پایه B1 (نمایشی)', 'b1-foundation', 'شروع مسیر یادگیری با ساختارهای پایه', 0, null, $courseCat],
            ['B2', 'انگلیسی میانی B2 (نمایشی)', 'b2-fluency', 'تقویت روانی و دقت در گفتار و نوشتار', 1500000, 1200000, $skillsCat],
            ['C1', 'انگلیسی پیشرفته C1 (نمایشی)', 'c1-advanced', 'زبان آکادمیک و حرفه‌ای', 2400000, null, $skillsCat],
            ['C2', 'انگلیسی تسلط C2 (نمایشی)', 'c2-mastery', 'تسلط نزدیک به زبان مادری', 3200000, null, $skillsCat],
        ];
        foreach ($defs as [$level, $title, $slug, $subtitle, $price, $sale, $cat]) {
            $course = Course::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'category_id' => $cat->id,
                    'teacher_id' => $teacher->id,
                    'created_by' => $admin->id,
                    'title' => $title,
                    'subtitle' => $subtitle,
                    'description' => "دوره نمایشی سطح {$level}.\n\nاین متن نمونه برای توسعه و آزمایش است و باید با محتوای واقعی جایگزین شود.",
                    'level' => $level,
                    'price' => $price,
                    'sale_price' => $sale,
                    'objectives' => ['تقویت مهارت‌های چهارگانه', 'واژگان کاربردی سطح '.$level, 'تمرین گرامر با بازخورد'],
                    'prerequisites' => $level === 'B1' ? null : 'گذراندن سطح پیشین',
                    'duration_minutes' => 120,
                    'is_featured' => in_array($level, ['B1', 'B2'], true),
                    'status' => 'published',
                    'completion_min_watch_percent' => 80,
                    'completion_require_exercises' => false,
                    'certificate_enabled' => true,
                ],
            );
            $courses[$level] = $course;

            $chapter = $course->chapters()->updateOrCreate(['title' => 'فصل اول: شروع (نمایشی)'], ['position' => 1]);
            $lessons = [
                ['درس متنی: معرفی و اهداف (نمایشی)', 'text', "این یک درس متنی نمایشی است.\n\nپس از مطالعه، دکمه «تکمیل درس» را بزنید."],
                ['درس شنیداری: مکالمه کوتاه (نمایشی)', 'audio', 'فایل صوتی نمایشی پیوست نشده است. این درس برای آزمایش مسیر صوتی است.'],
                ['درس ویدیویی: مرور (نمایشی)', 'video', 'ویدیوی نمایشی پیوست نشده است. این درس برای آزمایش مسیر ویدیویی است.'],
            ];
            foreach ($lessons as $i => [$lTitle, $type, $content]) {
                Lesson::query()->updateOrCreate(
                    ['course_id' => $course->id, 'slug' => $slug.'-lesson-'.($i + 1)],
                    [
                        'chapter_id' => $chapter->id,
                        'title' => $lTitle,
                        'type' => $type,
                        'content' => $content,
                        'media_url' => null,
                        'duration_minutes' => 10,
                        'position' => $i + 1,
                        'is_free_preview' => $i === 0,
                        'downloadable' => false,
                        'objectives' => 'آشنایی با ساختار درس',
                    ],
                );
            }
            $course->update(['duration_minutes' => (int) $course->lessons()->sum('duration_minutes')]);
        }

        // Exercises: one auto-graded grammar exercise and one writing exercise (human review).
        $grammar = Exercise::query()->updateOrCreate(
            ['slug' => 'b1-present-simple-demo'],
            [
                'course_id' => $courses['B1']->id,
                'created_by' => $teacher->id,
                'title' => 'گرامر B1: حال ساده (نمایشی)',
                'type' => 'grammar',
                'level' => 'B1',
                'difficulty' => 'easy',
                'instructions' => 'گزینه درست را انتخاب کنید. این تمرین نمایشی است.',
                'time_limit_minutes' => null,
                'randomized' => false,
                'is_published' => true,
            ],
        );
        $questions = [
            ['She ___ to work every day.', ['go', 'goes', 'going', 'gone'], 'goes', 'با فاعل سوم‌شخص مفرد، فعل s می‌گیرد.'],
            ['They ___ football on Fridays.', ['play', 'plays', 'playing', 'played'], 'play', 'با فاعل جمع، فعل ساده می‌آید.'],
            ['I ___ coffee in the morning.', ['drinks', 'drinking', 'drink', 'drank'], 'drink', 'فعل حال ساده برای I ساده است.'],
        ];
        foreach ($questions as $i => [$q, $opts, $ans, $exp]) {
            Question::query()->updateOrCreate(
                ['exercise_id' => $grammar->id, 'position' => $i + 1],
                ['type' => 'multiple_choice', 'question' => $q, 'options' => $opts, 'correct_answer' => $ans, 'explanation' => $exp, 'points' => 1],
            );
        }

        Exercise::query()->updateOrCreate(
            ['slug' => 'b2-writing-self-intro-demo'],
            [
                'course_id' => $courses['B2']->id,
                'created_by' => $teacher->id,
                'title' => 'Writing B2: Self introduction (demo)',
                'type' => 'writing',
                'level' => 'B2',
                'difficulty' => 'medium',
                'instructions' => 'Write a short paragraph (80-120 words) about yourself. Your answer is reviewed by an instructor.',
                'passage' => 'Write about your studies, work and why you are learning English.',
                'randomized' => false,
                'is_published' => true,
            ],
        );

        // Vocabulary deck with sample words.
        $deck = VocabularyDeck::query()->updateOrCreate(
            ['slug' => 'b2-academic-words-demo'],
            ['created_by' => $admin->id, 'title' => 'واژگان B2: کلمات پرکاربرد (نمایشی)', 'description' => 'مجموعه نمایشی برای آزمایش مرور فاصله‌دار.', 'level' => 'B2', 'category' => 'general', 'is_public' => true],
        );
        $words = [
            ['achieve', 'əˈtʃiːv', 'به دست آوردن', 'to succeed in doing something', 'She worked hard to achieve her goal.', 'reach, accomplish', 'fail'],
            ['benefit', 'ˈbenɪfɪt', 'مزیت', 'an advantage or profit', 'Exercise has many health benefits.', 'advantage', 'drawback'],
            ['challenge', 'ˈtʃælɪndʒ', 'چالش', 'something difficult that tests ability', 'Learning a language is a challenge.', 'difficulty', 'ease'],
            ['efficient', 'ɪˈfɪʃənt', 'کارآمد', 'working well without wasting time', 'This is an efficient method.', 'effective', 'wasteful'],
            ['fluent', 'ˈfluːənt', 'روان', 'able to speak easily and well', 'She is fluent in English.', 'smooth', 'hesitant'],
            ['opportunity', 'ˌɒpəˈtjuːnəti', 'فرصت', 'a chance to do something', 'This is a good opportunity to practise.', 'chance', '—'],
        ];
        foreach ($words as $i => [$w, $ph, $fa, $en, $ex, $syn, $ant]) {
            VocabularyWord::query()->updateOrCreate(
                ['deck_id' => $deck->id, 'word' => $w],
                ['phonetic' => $ph, 'meaning_fa' => $fa, 'definition_en' => $en, 'example_en' => $ex, 'synonyms' => $syn, 'antonyms' => $ant, 'position' => $i + 1],
            );
        }

        // Placement questions (sample).
        $placement = [
            ['B1', 'I ___ a student.', ['am', 'is', 'are', 'be'], 'am'],
            ['B1', 'She ___ tea every morning.', ['drink', 'drinks', 'drinking', 'drank'], 'drinks'],
            ['B2', 'If I ___ more time, I would travel.', ['have', 'had', 'has', 'having'], 'had'],
            ['B2', 'The report ___ by the team last week.', ['wrote', 'was written', 'is writing', 'writes'], 'was written'],
            ['C1', 'Hardly ___ when the phone rang.', ['I had sat down', 'had I sat down', 'I sat down', 'did I sat down'], 'had I sat down'],
            ['C1', 'The proposal is ___ to approval by the board.', ['subject', 'object', 'reject', 'inject'], 'subject'],
            ['C2', 'His argument was ___; nobody could refute it.', ['tenuous', 'compelling', 'redundant', 'ambiguous'], 'compelling'],
            ['C2', 'She spoke with such ___ that everyone listened.', ['eloquence', 'eloquent', 'elocution', 'equivalence'], 'eloquence'],
        ];
        foreach ($placement as $i => [$level, $q, $opts, $ans]) {
            PlacementQuestion::query()->updateOrCreate(
                ['position' => $i + 1],
                ['level' => $level, 'type' => 'multiple_choice', 'question' => $q, 'options' => $opts, 'correct_answer' => $ans, 'explanation' => null, 'points' => 1, 'is_active' => true],
            );
        }

        // Discussion sessions and class slots (future dates, demo).
        $sessions = [
            ['Free Discussion: Everyday English (demo)', 'free-discussion-everyday-english-demo', 'B1', 'online', 0, 8, 2],
            ['Free Discussion: Travel Talk (demo)', 'free-discussion-travel-talk-demo', 'B2', 'in_person', 250000, 6, 4],
            ['Free Discussion: Debate Club (demo)', 'free-discussion-debate-club-demo', 'C1', 'online', 0, 10, 6],
        ];
        foreach ($sessions as [$title, $slug, $level, $format, $price, $capacity, $days]) {
            DiscussionSession::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'teacher_id' => $teacher->id,
                    'created_by' => $admin->id,
                    'title' => $title,
                    'description' => 'جلسه گفت‌وگوی آزاد نمایشی. این رویداد نمونه برای آزمایش است.',
                    'topic' => 'General English',
                    'topic_category' => 'conversation',
                    'level' => $level,
                    'starts_at' => now()->addDays($days)->setTime(18, 0),
                    'ends_at' => now()->addDays($days)->setTime(19, 30),
                    'format' => $format,
                    'meeting_url' => $format === 'online' ? 'https://example.com/demo-meeting' : null,
                    'location' => $format === 'in_person' ? 'یزد، مرکز آموزشی نمایشی' : null,
                    'capacity' => $capacity,
                    'price' => $price,
                    'registration_deadline' => now()->addDays($days)->subHours(2),
                    'cancellation_hours' => 24,
                    'status' => 'scheduled',
                    'is_published' => true,
                ],
            );
        }

        $slots = [
            ['کلاس خصوصی B1 (نمایشی)', 'private', 'B1', 'online', 500000, 1, 3],
            ['کلاس گروهی مکالمه B2 (نمایشی)', 'group', 'B2', 'in_person', 0, 6, 5],
        ];
        foreach ($slots as [$title, $type, $level, $format, $price, $capacity, $days]) {
            ClassSlot::query()->updateOrCreate(
                ['teacher_id' => $teacher->id, 'title' => $title],
                [
                    'type' => $type,
                    'level' => $level,
                    'format' => $format,
                    'starts_at' => now()->addDays($days)->setTime(17, 0),
                    'ends_at' => now()->addDays($days)->setTime(18, 0),
                    'capacity' => $capacity,
                    'price' => $price,
                    'location' => $format === 'in_person' ? 'یزد، مرکز آموزشی نمایشی' : null,
                    'meeting_url' => $format === 'online' ? 'https://example.com/demo-class' : null,
                    'is_published' => true,
                ],
            );
        }

        // Articles.
        Article::query()->updateOrCreate(
            ['slug' => 'how-to-practise-english-daily-demo'],
            [
                'author_id' => $teacher->id,
                'category_id' => $blogCat->id,
                'title' => 'چگونه هر روز انگلیسی تمرین کنیم؟ (نمایشی)',
                'excerpt' => 'راهکارهای ساده برای تمرین روزانه. این مقاله نمایشی است.',
                'body' => "تمرین کوتاه و روزانه از تمرین طولانی و هفتگی بهتر است.\n\n۱. هر روز ده دقیقه بشنوید.\n۲. واژگان جدید را در جمله بنویسید.\n۳. با یک هم‌صحبت گفت‌وگو کنید.\n\nاین متن نمونه برای توسعه و آزمایش است.",
                'status' => 'published',
                'published_at' => now()->subDays(3),
                'is_featured' => true,
                'reading_minutes' => 3,
            ],
        );
        Article::query()->updateOrCreate(
            ['slug' => 'common-grammar-mistakes-demo'],
            [
                'author_id' => $teacher->id,
                'category_id' => $blogCat->id,
                'title' => 'اشتباهات رایج گرامری (نمایشی)',
                'excerpt' => 'چند اشتباه رایج فارسی‌زبانان. این مقاله نمایشی است.',
                'body' => 'این مقاله نمایشی است و برای آزمایش بخش وبلاگ استفاده می‌شود.',
                'status' => 'published',
                'published_at' => now()->subDays(1),
                'is_featured' => false,
                'reading_minutes' => 2,
            ],
        );

        // Learning resources.
        $resources = [
            ['راهنمای تلفظ (نمایشی)', 'pronunciation-guide-demo', 'guide', 'B1', 'راهنمای نمایشی تلفظ.'],
            ['کاربرگ واژگان B2 (نمایشی)', 'b2-vocabulary-worksheet-demo', 'worksheet', 'B2', 'کاربرگ نمایشی واژگان.'],
            ['فهرست پادکست‌ها (نمایشی)', 'podcast-list-demo', 'podcast', 'C1', 'فهرست نمایشی پادکست‌ها.'],
        ];
        foreach ($resources as [$title, $slug, $type, $level, $summary]) {
            LearningResource::query()->updateOrCreate(
                ['slug' => $slug],
                ['category_id' => null, 'title' => $title, 'type' => $type, 'level' => $level, 'summary' => $summary, 'body' => $summary.' این محتوا نمایشی است.', 'is_free' => true, 'is_published' => true],
            );
        }

        // Pages shown in the footer.
        $pages = [
            ['about', 'درباره یزد زبان', 'یزد زبان یک پلتفرم نمایشی برای یادگیری انگلیسی است. این متن باید پیش از انتشار با محتوای واقعی جایگزین شود.', 1],
            ['privacy-policy', 'سیاست حفظ حریم خصوصی', 'شماره تلفن فقط برای ورود با کد یک‌بارمصرف استفاده می‌شود. اطلاعات پرداخت در درگاه پرداخت پردازش می‌شود و در سرور ما ذخیره نمی‌شود. این متن نمونه است.', 2],
            ['terms', 'قوانین استفاده', 'با ثبت‌نام، قوانین استفاده از پلتفرم را می‌پذیرید. این متن نمونه است.', 3],
            ['refund-policy', 'قوانین بازگشت وجه', 'درخواست بازگشت وجه از طریق پشتیبانی ثبت می‌شود و مدیر آن را بررسی می‌کند. بازگشت واقعی وجه در پنل درگاه انجام می‌شود. این متن نمونه است.', 4],
            ['educational-policy', 'سیاست آموزشی', 'محتوا و گواهی‌های این پلتفرم داخلی هستند و اعتبار رسمی IELTS یا TOEFL ندارند. این متن نمونه است.', 5],
        ];
        foreach ($pages as [$slug, $title, $body, $position]) {
            Page::query()->updateOrCreate(
                ['slug' => $slug],
                ['title' => $title, 'body' => $body, 'meta_title' => $title, 'is_published' => true, 'show_in_footer' => true, 'position' => $position],
            );
        }

        // FAQs.
        $faqs = [
            ['ورود به سایت چگونه است؟', 'ورود با شماره موبایل و کد یک‌بارمصرف انجام می‌شود. در محیط توسعه، کد در فایل لاگ نوشته می‌شود.'],
            ['آیا گواهی پایان دوره رسمی است؟', 'گواهی‌ها داخلی هستند و اعتبار رسمی IELTS یا TOEFL ندارند.'],
            ['پرداخت آنلاین چگونه فعال می‌شود؟', 'پس از پیکربندی درگاه زرین‌پال در فایل تنظیمات، پرداخت فعال می‌شود.'],
            ['جلسات گفت‌وگوی آزاد رایگان هستند؟', 'برخی جلسات رایگان و برخی پرداختی هستند.'],
            ['لغو رزرو تا چه زمانی ممکن است؟', 'لغو تا ۲۴ ساعت پیش از شروع جلسه ممکن است.'],
        ];
        foreach ($faqs as $i => [$q, $a]) {
            Faq::query()->updateOrCreate(['question' => $q], ['answer' => $a, 'category' => 'general', 'position' => $i + 1, 'is_published' => true]);
        }

        // Homepage sections.
        $sections = [
            ['hero', 'انگلیسی را جدی‌تر یاد بگیرید', 'دوره‌های B1 تا C2، تمرین تعاملی، لغت و مکالمه آزاد', 'محتوای نمایشی برای توسعه و آزمایش.', 1],
            ['paths', 'مسیرهای یادگیری', 'از B1 تا C2', null, 2],
            ['discussion', 'گفت‌وگوی آزاد', 'با هم‌زبانان و مدرسان صحبت کنید', null, 3],
            ['method', 'روش یادگیری', 'تمرین، بازخورد انسانی و مرور منظم', null, 4],
            ['classes', 'کلاس‌های خصوصی و گروهی', 'زمان دلخواه خود را رزرو کنید', null, 5],
            ['resources', 'منابع رایگان', 'راهنماها و کاربرگ‌ها', null, 6],
            ['articles', 'مجله یادگیری', 'نکته‌ها و مقاله‌های آموزشی', null, 7],
            ['faq', 'پرسش‌های پرتکرار', null, null, 8],
            ['newsletter', 'خبرنامه', 'از دوره‌ها و رویدادها باخبر شوید', null, 9],
        ];
        foreach ($sections as [$key, $title, $subtitle, $body, $position]) {
            HomepageSection::query()->updateOrCreate(
                ['key' => $key],
                ['title' => $title, 'subtitle' => $subtitle, 'body' => $body, 'position' => $position, 'is_visible' => true],
            );
        }

        // Demo coupon.
        Coupon::query()->updateOrCreate(
            ['code' => 'DEMO10'],
            ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'max_uses' => 100, 'used_count' => 0, 'starts_at' => null, 'expires_at' => now()->addYear(), 'is_active' => true],
        );

        // One approved demo review, clearly labelled.
        Review::query()->updateOrCreate(
            ['course_id' => $courses['B1']->id, 'user_id' => $student->id],
            ['rating' => 5, 'comment' => 'نظر نمایشی: این متن نمونه برای آزمایش است.', 'status' => 'approved'],
        );
    }
}
