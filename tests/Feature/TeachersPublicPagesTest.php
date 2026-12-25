<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\CourseWaitlistItem;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * Публичные страницы преподавателей ОРС: список /prepodavately и анкета
 * /prepodavately/{slug}. Наружу уходит только включённое в Filament
 * (page_enabled + page_slug), контент проходит SanitizedHtml.
 */
class TeachersPublicPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_only_enabled_teacher_pages(): void
    {
        Teacher::factory()->create([
            'name' => 'Иван Толчельников',
            'page_enabled' => true,
            'page_slug' => 'ivan-tolchelnikov',
            'page_role' => 'Преподаватель санскритской грамматики и индийской философии',
            'page_excerpt' => 'Ведёт грамматику и философию с 2000-х.',
        ]);

        Teacher::factory()->create([
            'name' => 'Скрытый Преподаватель',
            'page_enabled' => false,
            'page_slug' => 'skrytyy-prepodavatel',
        ]);

        $this->get('/prepodavately')
            ->assertOk()
            ->assertSee('Иван Толчельников')
            ->assertSee('Преподаватель санскритской грамматики и индийской философии')
            ->assertSee('/prepodavately/ivan-tolchelnikov', false)
            ->assertDontSee('Скрытый Преподаватель');
    }

    public function test_index_is_200_without_any_enabled_pages(): void
    {
        $this->get('/prepodavately')->assertOk();
    }

    public function test_show_renders_role_content_facts_and_socials(): void
    {
        Teacher::factory()->create([
            'name' => 'Иван Толчельников',
            'page_enabled' => true,
            'page_slug' => 'ivan-tolchelnikov',
            'page_role' => 'Преподаватель санскритской грамматики',
            'page_excerpt' => 'Короткий анонс.',
            'page_html' => '<h3>Образование и академический путь</h3><p>Мехмат МГУ.</p>',
            'page_facts' => [
                ['label' => 'Дата рождения', 'value' => '1978'],
                ['label' => 'Альма-матер', 'value' => 'МГУ'],
            ],
            'youtube_url' => 'https://www.youtube.com/@samskrtamru',
        ]);

        $this->get('/prepodavately/ivan-tolchelnikov')
            ->assertOk()
            ->assertSee('Преподаватель санскритской грамматики')
            ->assertSee('Образование и академический путь')
            ->assertSee('Мехмат МГУ.')
            ->assertSee('Дата рождения')
            ->assertSee('Альма-матер')
            ->assertSee('https://www.youtube.com/@samskrtamru', false)
            ->assertSee('/prepodavately/ivan-tolchelnikov', false);
    }

    public function test_show_is_404_for_disabled_or_unknown_slug(): void
    {
        Teacher::factory()->create([
            'page_enabled' => false,
            'page_slug' => 'skrytyy-prepodavatel',
        ]);

        $this->get('/prepodavately/skrytyy-prepodavatel')->assertNotFound();
        $this->get('/prepodavately/net-takogo')->assertNotFound();
    }

    public function test_page_html_is_sanitized_on_render(): void
    {
        Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'xss-check',
            'page_html' => '<p>Безопасно</p><script>window.alert(1)</script>',
        ]);

        $this->get('/prepodavately/xss-check')
            ->assertOk()
            ->assertSee('Безопасно')
            // В ответе есть легитимные <script> лейаута — проверяем, что именно
            // инжектированный код не дошёл до рендера (SanitizedHtml срезал тег):
            // ни в теле страницы, ни в <meta description>, собираемом из контента.
            ->assertDontSee('window.alert(1)', false);
    }

    public function test_minimal_profile_has_a_meta_description_and_leaves_no_output_buffer_open(): void
    {
        Teacher::factory()->create([
            'name' => 'Иван Толчельников',
            'page_enabled' => true,
            'page_slug' => 'minimal-profile',
            'page_excerpt' => null,
            'page_html' => null,
            'page_role' => null,
        ]);

        $level = ob_get_level();
        $page = $this->get('/prepodavately/minimal-profile')->assertOk();

        $this->assertSame($level, ob_get_level());
        $page->assertSee('name="description" content="Иван Толчельников — преподаватель Общества ревнителей санскрита."', false);
    }

    public function test_show_lists_only_visible_courses_of_teacher(): void
    {
        $teacher = Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'ivan-tolchelnikov',
        ]);

        $visible = Course::factory()->create([
            'title' => 'Санскрит с нуля',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);

        Course::factory()->create([
            'title' => 'Скрытый курс без витрины',
            'teacher_id' => $teacher->id,
            'is_visible' => false,
        ]);

        $this->get('/prepodavately/ivan-tolchelnikov')
            ->assertOk()
            ->assertSee('Санскрит с нуля')
            ->assertSee('/k/'.$visible->slug, false)
            ->assertDontSee('Скрытый курс без витрины');
    }

    public function test_teacher_cards_show_public_live_dates_without_giving_recordings_a_cadence(): void
    {
        $this->travelTo(now()->setDate(2030, 2, 13)->startOfDay());
        $teacher = Teacher::factory()->create(['page_enabled' => true, 'page_slug' => 'calendar-teacher']);
        $courses = [];
        foreach ([
            'live' => '14:30',
            'enrolling' => '16:45',
            'recorded' => '19:00',
        ] as $format => $time) {
            $course = Course::factory()->create([
                'teacher_id' => $teacher->id,
                'title' => 'Синтетический курс '.$format,
                'format' => $format,
                'is_active' => true,
                'is_visible' => true,
                'recording_of_course_id' => null,
            ]);
            $courses[$format] = $course;
            [$hour, $minute] = array_map('intval', explode(':', $time));
            if ($format === 'live') {
                Schedule::create([
                    'title' => 'Синтетическое прошедшее занятие',
                    'course_id' => $course->id,
                    'start' => now()->subWeek()->setTime($hour, $minute),
                ]);
            }
            Schedule::create([
                'title' => 'Синтетическое будущее занятие',
                'course_id' => $course->id,
                'start' => now()->addWeek()->setTime($hour, $minute),
            ]);
        }
        Course::factory()->live()->create([
            'teacher_id' => $teacher->id,
            'title' => 'Синтетический курс без календаря',
            'is_active' => true,
            'is_visible' => true,
            'recording_of_course_id' => null,
        ]);

        $response = $this->get(route('teachers.show', $teacher->page_slug))
            ->assertOk()
            ->assertSeeText($courses['recorded']->title)
            ->assertSeeText('Синтетический курс без календаря');
        $rows = (new Crawler($response->getContent()))->filter('#teacher-courses [data-testid="course-card-cadence"]');

        $this->assertCount(2, $rows);
        $text = implode(' ', $rows->each(fn (Crawler $row) => $row->text()));
        $this->assertStringContainsString('14:30', $text);
        $this->assertStringContainsString('16:45', $text);
        $this->assertStringContainsString('осталось 1 занятие из 2', $text);
        $this->assertStringNotContainsString('19:00', $text);
    }

    public function test_teacher_course_cards_load_only_catalog_badges_in_one_query(): void
    {
        Storage::fake('public');
        $teacher = Teacher::factory()->create(['page_enabled' => true, 'page_slug' => 'badge-fixture']);
        $courses = [];
        $expected = [];
        foreach (range(1, 8) as $i) {
            $course = Course::factory()->create([
                'teacher_id' => $teacher->id,
                'title' => 'Синтетический курс '.$i,
                'format' => 'recorded',
                'image_path' => "covers/fixture-{$i}.jpg",
                'is_active' => true, 'is_visible' => true,
            ]);
            $courses[] = $course;
            CourseDesignAsset::create([
                'course_id' => $course->id, 'format' => '16:9', 'disk' => 'public',
                'path' => "course-design/wide-{$i}.jpg",
            ]);
            if ($i % 2 === 0) {
                CourseDesignAsset::create([
                    'course_id' => $course->id, 'format' => '4:3', 'disk' => 'public',
                    'path' => "course-design/badge-{$i}.jpg",
                ]);
                $expected[] = Storage::disk('public')->url("course-design/badge-{$i}.jpg");
            } else {
                $expected[] = Storage::url("covers/fixture-{$i}.jpg");
            }
            if (! in_array($i, [2, 8], true)) {
                continue;
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get(route('teachers.show', $teacher->page_slug))->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            $assets = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'course_design_assets'));
            $this->assertCount(1, $assets);
            $this->assertContains('4:3', array_values($assets)[0]['bindings']);
            $list = (new Crawler($response->getContent()))->filter('#teacher-courses');
            foreach ($courses as $idx => $item) {
                $image = $list->filter('a[href="'.route('shop.course.show', $item->slug).'"] img');
                $this->assertCount(1, $image);
                $this->assertSame($expected[$idx], $image->attr('src'));
            }
            $this->assertStringNotContainsString('course-design/wide-', $list->html());
        }
    }

    public function test_course_picker_keeps_the_visitor_on_the_selected_teachers_courses(): void
    {
        $teacher = Teacher::factory()->create(['page_enabled' => true, 'page_slug' => 'current-teacher']);
        $course = Course::factory()->live()->create(['teacher_id' => $teacher->id]);
        $other = Course::factory()->live()->create();

        $html = $this->get(route('teachers.show', $teacher->page_slug))->assertOk()->getContent();
        $page = new Crawler($html);
        $cta = $this->publicCoursePicker($page);
        $this->assertSame('#teacher-courses', $cta->attr('href'));
        $this->assertSame('К курсам преподавателя', $cta->text());

        $list = $page->filter($cta->attr('href'));
        $this->assertCount(1, $list);
        $this->assertStringContainsString('Курсы преподавателя', $list->text());
        $coursePath = route('shop.course.show', $course->slug);
        $this->assertGreaterThan(0, $list->filter('a[href="'.$coursePath.'"]')->count());
        $this->assertStringNotContainsString($other->title, $list->text());
        $this->get($coursePath)->assertOk()->assertSee($course->title);
    }

    public function test_course_picker_keeps_an_archive_only_list_without_promising_live_groups(): void
    {
        $teacher = Teacher::factory()->create(['page_enabled' => true, 'page_slug' => 'recordings-teacher']);
        Course::factory()->create(['teacher_id' => $teacher->id, 'format' => 'recorded']);

        $html = $this->get(route('teachers.show', $teacher->page_slug))->assertOk()->getContent();
        $page = new Crawler($html);
        $cta = $this->publicCoursePicker($page);
        $this->assertSame('#teacher-courses', $cta->attr('href'));
        $this->assertStringContainsString('В записи', $page->filter($cta->attr('href'))->text());
        $this->assertStringNotContainsString('живые группы', $cta->ancestors()->eq(1)->text());
    }

    public function test_course_picker_uses_an_explicit_full_catalog_link_when_the_list_is_empty(): void
    {
        $teacher = Teacher::factory()->create(['page_enabled' => true, 'page_slug' => 'no-public-courses']);
        Course::factory()->hidden()->create(['teacher_id' => $teacher->id]);
        Course::factory()->create(['teacher_id' => $teacher->id, 'is_active' => false]);

        $html = $this->get(route('teachers.show', $teacher->page_slug))->assertOk()->getContent();
        $page = new Crawler($html);
        $cta = $this->publicCoursePicker($page);
        $this->assertCount(0, $page->filter('#teacher-courses'));
        $this->assertSame(route('shop.index'), $cta->attr('href'));
        $this->assertSame('Все курсы', $cta->text());
        $this->get($cta->attr('href'))->assertOk();
    }

    private function publicCoursePicker(Crawler $page): Crawler
    {
        return $page->filterXPath('//main//a[normalize-space(.) = "Не знаете, с чего начать?"]/preceding-sibling::a[1]');
    }

    public function test_public_page_url_is_null_while_disabled(): void
    {
        $teacher = Teacher::factory()->create([
            'page_enabled' => false,
            'page_slug' => 'ivan-tolchelnikov',
        ]);

        $this->assertNull($teacher->publicPageUrl());

        $teacher->update(['page_enabled' => true]);

        $this->assertSame(url('/prepodavately/ivan-tolchelnikov'), $teacher->publicPageUrl());
    }

    public function test_sitemap_includes_only_enabled_teacher_pages(): void
    {
        Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'ivan-tolchelnikov',
        ]);

        Teacher::factory()->create([
            'page_enabled' => false,
            'page_slug' => 'skrytyy-prepodavatel',
        ]);

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('/prepodavately/ivan-tolchelnikov', false)
            ->assertDontSee('skrytyy-prepodavatel', false);
    }

    /**
     * SEO-разметка обязана уходить сырым JSON ({!! !!}), а не через экранирующий
     * {{ }}: иначе браузер получает {&quot;@context&quot;...} и поисковики не
     * парсят схему. HEX-флаги json_encode кодируют <, >, &, ' и " в значениях,
     * поэтому имя с кавычками, деванагари и даже </script> остаётся валидным
     * JSON и не рвёт тег скрипта.
     */
    public function test_json_ld_is_raw_parseable_and_safe_for_names_with_quotes_and_devanagari(): void
    {
        Teacher::factory()->create([
            'name' => 'Панини "Аштадхьяйи" व्याकरण </script>',
            'page_enabled' => true,
            'page_slug' => 'panini-jsonld-check',
            'page_role' => 'Ведёт санскрит',
        ]);

        $index = $this->get('/prepodavately');
        $index->assertOk()
            // Сырой, не &quot;-экранированный payload:
            ->assertSee('"@context"', false);

        $itemList = $this->findSchema(
            $this->decodeLdJson($this->ldJsonBlocks($index->getContent())),
            'ItemList'
        );
        $this->assertNotNull($itemList);
        $this->assertSame(
            'Панини "Аштадхьяйи" व्याकरण </script>',
            $itemList['itemListElement'][0]['item']['name']
        );

        $show = $this->get('/prepodavately/panini-jsonld-check');
        $show->assertOk()
            ->assertSee('"@context"', false);

        $showSchemas = $this->decodeLdJson($this->ldJsonBlocks($show->getContent()));

        $person = $this->findSchema($showSchemas, 'Person');
        $this->assertNotNull($person);
        $this->assertSame('Панини "Аштадхьяйи" व्याकरण </script>', $person['name']);

        $breadcrumbs = $this->findSchema($showSchemas, 'BreadcrumbList');
        $this->assertNotNull($breadcrumbs);
        $this->assertSame(
            'Панини "Аштадхьяйи" व्याकरण </script>',
            $breadcrumbs['itemListElement'][2]['name']
        );
    }

    // ================= ждун на карточке курса преподавателя =================

    /**
     * Курс без тарифов, привязанный к строке списка ожидания, на странице
     * преподавателя не тупик «Набор закрыт»: статус ждуна, прогресс голосов
     * и кнопка «Намерен участвовать» — как на карточке каталога (прод-кейс
     * «Философия санкхьи» Леонова).
     */
    public function test_course_card_on_teacher_page_shows_waitlist_vote_instead_of_lock(): void
    {
        config(['features.waitlist_voting' => true]);

        $teacher = Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'leonov',
        ]);
        $course = Course::factory()->create([
            'title' => 'Философия санкхьи',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        $item = CourseWaitlistItem::create([
            'slug' => 'sankhya-zhdun',
            'course_id' => $course->id,
            'course_title' => 'Философия санкхьи',
            'teacher_name' => 'Леонов Максим Владимирович',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => CourseWaitlistItem::STATUS_COLLECTING,
            'earliest_start_at' => '2026-11-01',
        ]);
        foreach (User::factory()->count(3)->create() as $voter) {
            $item->votes()->create(['user_id' => $voter->id]);
        }

        $this->get('/prepodavately/leonov')
            ->assertOk()
            ->assertSee('Сбор голосов')
            ->assertSee('3 из 8')
            ->assertSee('Старт не раньше 01.11.2026')
            ->assertSee('data-testid="waitlist-vote-form"', false)
            ->assertSee('Намерен участвовать')
            ->assertDontSee('Набор закрыт');
    }

    public function test_voted_course_card_on_teacher_page_shows_vote_taken(): void
    {
        config(['features.waitlist_voting' => true]);

        $teacher = Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'leonov',
        ]);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        $item = CourseWaitlistItem::create([
            'slug' => 'sankhya-zhdun',
            'course_id' => $course->id,
            'course_title' => 'Философия санкхьи',
            'teacher_name' => 'Леонов Максим Владимирович',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => CourseWaitlistItem::STATUS_COLLECTING,
        ]);
        $voter = User::factory()->create();
        $item->votes()->create(['user_id' => $voter->id]);

        $this->actingAs($voter)
            ->get('/prepodavately/leonov')
            ->assertOk()
            ->assertSee('Голос учтен')
            ->assertSee('data-testid="waitlist-unvote"', false)
            ->assertDontSee('data-testid="waitlist-vote-form"', false);
    }

    /**
     * Не витринная ждун-строка (closed) ничего не меняет: замок остаётся —
     * тот же скоуп, что в каталоге и на /online/zhdun.
     */
    public function test_closed_waitlist_item_keeps_lock_on_teacher_page(): void
    {
        config(['features.waitlist_voting' => true]);

        $teacher = Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'leonov',
        ]);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        CourseWaitlistItem::create([
            'slug' => 'sankhya-closed',
            'course_id' => $course->id,
            'course_title' => 'Философия санкхьи',
            'teacher_name' => 'Леонов Максим Владимирович',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => CourseWaitlistItem::STATUS_CLOSED,
        ]);

        $this->get('/prepodavately/leonov')
            ->assertOk()
            ->assertSee('Набор закрыт')
            ->assertDontSee('data-testid="waitlist-vote-form"', false);
    }

    public function test_waitlist_voting_flag_off_keeps_lock_on_teacher_page(): void
    {
        config(['features.waitlist_voting' => false]);

        $teacher = Teacher::factory()->create([
            'page_enabled' => true,
            'page_slug' => 'leonov',
        ]);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        CourseWaitlistItem::create([
            'slug' => 'sankhya-zhdun',
            'course_id' => $course->id,
            'course_title' => 'Философия санкхьи',
            'teacher_name' => 'Леонов Максим Владимирович',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => CourseWaitlistItem::STATUS_COLLECTING,
        ]);

        $this->get('/prepodavately/leonov')
            ->assertOk()
            ->assertSee('Набор закрыт')
            ->assertDontSee('data-testid="waitlist-vote-form"', false);
    }

    /**
     * @return list<string> содержимое всех ld+json блоков ответа
     */
    private function ldJsonBlocks(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);

        return $matches[1];
    }

    /**
     * Каждый ld+json блок обязан декодироваться — это заодно и проверка,
     * что экранированные значения не порвали структуру payload.
     *
     * @param  list<string>  $blocks
     * @return list<array<string, mixed>>
     */
    private function decodeLdJson(array $blocks): array
    {
        $decoded = [];
        foreach ($blocks as $block) {
            $payload = json_decode(trim($block), true);
            $this->assertIsArray($payload, 'ld+json не парсится: '.substr($block, 0, 200));
            $decoded[] = $payload;
        }

        return $decoded;
    }

    /**
     * @param  list<array<string, mixed>>  $schemas
     */
    private function findSchema(array $schemas, string $type): ?array
    {
        foreach ($schemas as $schema) {
            if (($schema['@type'] ?? null) === $type) {
                return $schema;
            }
        }

        return null;
    }
}
