<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class LessonPackListMarkersTest extends TestCase
{
    use RefreshDatabase;

    public function test_lesson_pack_restores_markers_for_both_markdown_list_types(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        $root = sys_get_temp_dir().'/lyw-list-markers-'.bin2hex(random_bytes(12));
        $directory = $root.'/zan1/base';
        File::makeDirectory($directory.'/views', 0755, true);

        try {
            File::put($directory.'/manifest.json', '{"schema":"lyw-pack-v1","zan":1}');
            File::put($directory.'/quizzes.json', '{"schema":"lyw-quiz-v1","items":[]}');
            File::put($directory.'/views/mindmap.mmd', "mindmap\n  root((Учебная фикстура))");
            File::put($directory.'/personalized_text.md', <<<'MD'
                Учебный пример со списками.

                1. प्रथमम्
                2. द्वितीयम्
                   → **Учебное пояснение**
                3. तृतीयम्
                4. चतुर्थम्
                5. पञ्चमम्

                - स्वरः
                - व्यञ्जनम्
                MD);
            config([
                'lyw.enabled' => true,
                'lyw.enabled_groups' => ['base' => true],
                'lyw.packs_path' => $root,
                'lyw.default_zan' => 1,
            ]);

            $course = Course::factory()->create(['title' => 'Учебный пример', 'slug' => 'fixture-lyw-list-markers']);
            $group = Group::query()->create(['name' => 'Учебная группа']);
            $course->groups()->attach($group->id);
            $user = User::factory()->create();
            $user->groups()->attach($group->id);
            $lesson = Lesson::factory()->for($course)->create([
                'title' => 'Учебный урок',
                'is_published' => true,
                'is_free' => true,
                'attachments' => [],
            ]);

            $url = route('student.lesson.lessonpack', [$course->slug, $lesson->id]);
            $response = $this->actingAs($user)->get($url)->assertOk();
            $pack = (new Crawler($response->getContent()))->filter('[data-testid="lyw-pack"]');
            $content = $pack->filter('.prose');
            $this->assertCount(1, $content);
            $this->assertCount(1, $content->filter('ol'));
            $rows = $content->filter('ol > li');
            $this->assertCount(5, $rows);
            $this->assertSame('प्रथमम्', $rows->eq(0)->text());
            $this->assertStringContainsString('द्वितीयम्', $rows->eq(1)->text());
            $this->assertSame('Учебное пояснение', $rows->eq(1)->filter('strong')->text());
            $this->assertSame(['तृतीयम्', 'चतुर्थम्', 'पञ्चमम्'], $rows->slice(2)->each(fn (Crawler $li): string => $li->text()));
            $this->assertSame(['स्वरः', 'व्यञ्जनम्'], $content->filter('ul > li')->each(fn (Crawler $li): string => $li->text()));
            $this->assertSame(route('student.lesson', [$course->slug, $lesson->id]), $pack->selectLink('К уроку')->attr('href'));

            $utilities = explode(' ', (string) $content->attr('class'));
            foreach (['[&_ol]:list-decimal', '[&_ol]:pl-6', '[&_ul]:list-disc', '[&_ul]:pl-6'] as $utility) {
                $this->assertContains($utility, $utilities);
            }
            Http::assertNothingSent();
            Mail::assertNothingSent();
            Notification::assertNothingSent();
            Queue::assertNothingPushed();
        } finally {
            File::deleteDirectory($root);
        }
    }
}
