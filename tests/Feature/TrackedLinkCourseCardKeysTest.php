<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 * Ключи кампаний, ведущие на карточку курса (/k/...) — семейство вынесено
 * из TrackedLinkTest (token-size-gate, H8469): m26/up26/san26-механика
 * остаётся в TrackedLinkTest, per-кампанные карточки живут здесь.
 */

class TrackedLinkCourseCardKeysTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function vas26_open_lesson_keys_route_to_the_vasishtha_course_card(): void
    {
        foreach ([
            'vas26-ors-c' => 'vas26_c',
            'vas26-ors-t' => 'vas26_t',
            'vas26-ors-h' => 'vas26_h',
            'vas26-ors-p' => 'vas26_p',
        ] as $token => $content) {
            $this->flushSession();
            $this->get('/ga/'.$token)->assertRedirect('/k/yoga-vasistha');

            $attribution = session(config('tracked_links.session_key'));
            $this->assertSame('telegram_samskrte', $attribution['utm_source'], "{$token} source");
            $this->assertSame('owned_channel', $attribution['utm_medium'], "{$token} medium");
            $this->assertSame('vasishtha_open_oct_2026', $attribution['utm_campaign'], "{$token} campaign");
            $this->assertSame($content, $attribution['utm_content'], "{$token} content");
            $this->assertSame('slow_reading', $attribution['utm_term'], "{$token} term");
        }
    }

    /** @test */
    public function vas26_recap_key_routes_to_the_open_lesson_recording_article(): void
    {
        $this->get('/ga/vas26-ors-r')
            ->assertRedirect('https://samskrtam.ru/kurs-joga-vasishtha/');

        $attribution = session(config('tracked_links.session_key'));
        $this->assertSame('telegram_samskrte', $attribution['utm_source'], 'source');
        $this->assertSame('owned_channel', $attribution['utm_medium'], 'medium');
        $this->assertSame('vasishtha_open_oct_2026', $attribution['utm_campaign'], 'campaign');
        $this->assertSame('vas26_r', $attribution['utm_content'], 'content');
        $this->assertSame('slow_reading', $attribution['utm_term'], 'term');
    }

    /** @test */
    public function syn26_open_lesson_keys_route_to_the_syntax_course_card(): void
    {
        foreach ([
            'syn26-ors-c' => 'syn26_c',
            'syn26-ors-t' => 'syn26_t',
            'syn26-ors-h' => 'syn26_h',
            'syn26-ors-p' => 'syn26_p',
        ] as $token => $content) {
            $this->flushSession();
            $this->get('/ga/'.$token)->assertRedirect('/k/sintaksis-sanskrita');

            $attribution = session(config('tracked_links.session_key'));
            $this->assertSame('telegram_samskrte', $attribution['utm_source'], "{$token} source");
            $this->assertSame('owned_channel', $attribution['utm_medium'], "{$token} medium");
            $this->assertSame('syntax_open_oct_2026', $attribution['utm_campaign'], "{$token} campaign");
            $this->assertSame($content, $attribution['utm_content'], "{$token} content");
            $this->assertSame('advanced', $attribution['utm_term'], "{$token} term");
        }
    }

    /** @test */
    public function kal26_waitlist_keys_route_to_the_calligraphy_course_card(): void
    {
        foreach ([
            'kal26-ors-c' => 'kal26_c',
            'kal26-ors-t' => 'kal26_t',
            'kal26-ors-v' => 'kal26_v',
        ] as $token => $content) {
            $this->flushSession();
            $this->get('/ga/'.$token)->assertRedirect('/k/kalligrafiia-devanagari-2026');

            $attribution = session(config('tracked_links.session_key'));
            $this->assertSame('telegram_samskrte', $attribution['utm_source'], "{$token} source");
            $this->assertSame('owned_channel', $attribution['utm_medium'], "{$token} medium");
            $this->assertSame('kalligrafia_devanagari_2026', $attribution['utm_campaign'], "{$token} campaign");
            $this->assertSame($content, $attribution['utm_content'], "{$token} content");
            $this->assertSame('devanagari', $attribution['utm_term'], "{$token} term");
        }
    }

    /** @test */
    public function ksh3_overview_lesson_keys_route_to_the_kashmir_shaivism_course_card(): void
    {
        foreach ([
            'ksh3-ors-c' => 'ksh3_c',
            'ksh3-ors-t' => 'ksh3_t',
            'ksh3-ors-h' => 'ksh3_h',
        ] as $token => $content) {
            $this->flushSession();
            $this->get('/ga/'.$token)->assertRedirect('/k/kasmirskii-sivaizm-3-potok-2026');

            $attribution = session(config('tracked_links.session_key'));
            $this->assertSame('telegram_samskrte', $attribution['utm_source'], "{$token} source");
            $this->assertSame('owned_channel', $attribution['utm_medium'], "{$token} medium");
            $this->assertSame('kashmir_shaivism_open_oct_2026', $attribution['utm_campaign'], "{$token} campaign");
            $this->assertSame($content, $attribution['utm_content'], "{$token} content");
            $this->assertSame('overview', $attribution['utm_term'], "{$token} term");
        }

        $this->get('/ga/ksh3-ors-p')->assertNotFound();
    }

    /** @test */
    public function sl25_inst_post_key_routes_to_the_sanskrit_literature_recorded_course(): void
    {
        $this->flushSession();
        $this->get('/ga/sl25-inst-p')->assertRedirect('/k/sanskritskaia-literatura-2025');

        $attribution = session(config('tracked_links.session_key'));
        $this->assertSame('telegram_institutsanskrita', $attribution['utm_source'], 'source');
        $this->assertSame('owned_channel', $attribution['utm_medium'], 'medium');
        $this->assertSame('sanskritskaia_literatura_recorded', $attribution['utm_campaign'], 'campaign');
        $this->assertSame('sl25_p', $attribution['utm_content'], 'content');
        $this->assertSame('literature', $attribution['utm_term'], 'term');

        // Немонтированные ключи той же кампании обязаны держать 404 (см. ksh3-ors-p).
        $this->get('/ga/sl25-inst-c')->assertNotFound();
        $this->get('/ga/sl25-ors-p')->assertNotFound();
    }

    /** @test */
    public function series_post_course_card_keys_route_each_channel_to_its_course_card(): void
    {
        foreach ([
            'vas26-inst-p' => ['/k/yoga-vasistha', 'telegram_institutsanskrita', 'owned_channel', 'vasishtha_open_oct_2026', 'vas26_p', 'slow_reading'],
            'vas26-samskrtam-p' => ['/k/yoga-vasistha', 'samskrtam', 'crosslink', 'vasishtha_open_oct_2026', 'vas26_p', 'slow_reading'],
            'syn26-inst-p' => ['/k/sintaksis-sanskrita', 'telegram_institutsanskrita', 'owned_channel', 'syntax_open_oct_2026', 'syn26_p', 'advanced'],
            'syn26-samskrtam-p' => ['/k/sintaksis-sanskrita', 'samskrtam', 'crosslink', 'syntax_open_oct_2026', 'syn26_p', 'advanced'],
            'san26-ors-p' => ['/k/filosofiia-sankhi', 'telegram_samskrte', 'owned_channel', 'sankhya_kurs_oct_2026', 'san26_p', 'philosophy'],
            'san26-inst-p' => ['/k/filosofiia-sankhi', 'telegram_institutsanskrita', 'owned_channel', 'sankhya_kurs_oct_2026', 'san26_p', 'philosophy'],
            'san26-samskrtam-p' => ['/k/filosofiia-sankhi', 'samskrtam', 'crosslink', 'sankhya_kurs_oct_2026', 'san26_p', 'philosophy'],
            'up26-inst-p' => ['/k/tolkovaniia-upanisad-2-potok-2026', 'telegram_institutsanskrita', 'owned_channel', 'upanishady_webinar_oct_2026', 'u26_p', 'philosophy'],
            'up26-samskrtam-p' => ['/k/tolkovaniia-upanisad-2-potok-2026', 'samskrtam', 'crosslink', 'upanishady_webinar_oct_2026', 'u26_p', 'philosophy'],
        ] as $token => [$redirect, $source, $medium, $campaign, $content, $term]) {
            $this->flushSession();
            $this->get('/ga/'.$token)->assertRedirect($redirect);

            $this->assertSame([
                'utm_source' => $source,
                'utm_medium' => $medium,
                'utm_campaign' => $campaign,
                'utm_content' => $content,
                'utm_term' => $term,
            ], session(config('tracked_links.session_key')), $token);
        }

        // Один креатив на курс: остальные держат 404 (см. ksh3-ors-p).
        $this->get('/ga/vas26-inst-c')->assertNotFound();
        $this->get('/ga/san26-samskrtam-t')->assertNotFound();
    }

    /** @test */
    public function zima27_group_card_and_reels_platform_keys_route_each_surface_to_its_page(): void
    {
        foreach ([
            'zima27-ors-p' => ['/k/grammatika-po-kocerginoi-gr65', 'telegram_samskrte', 'owned_channel', 'z27_p'],
            'zima27-mg-p' => ['/k/grammatika-po-kocerginoi-gr65', 'telegram_marcisgasuns', 'owned_channel', 'z27_p'],
            'zima27-inst-p' => ['/k/grammatika-po-kocerginoi-gr65', 'telegram_institutsanskrita', 'owned_channel', 'z27_p'],
            'zima27-yt-p' => ['/k/grammatika-po-kocerginoi-gr65', 'youtube_shorts', 'shorts_description', 'z27_p'],
            'zima27-rt-p' => ['/k/grammatika-po-kocerginoi-gr65', 'rutube', 'video_description', 'z27_p'],
            'zima27-vkv-p' => ['/k/grammatika-po-kocerginoi-gr65', 'vk_video', 'video_description', 'z27_p'],
            'zima27-yt-t' => ['/webinar-zima-2027', 'youtube_shorts', 'shorts_description', 'z27_t'],
            'zima27-rt-t' => ['/webinar-zima-2027', 'rutube', 'video_description', 'z27_t'],
            'zima27-vkv-t' => ['/webinar-zima-2027', 'vk_video', 'video_description', 'z27_t'],
        ] as $token => [$redirect, $source, $medium, $content]) {
            $this->flushSession();
            $this->get('/ga/'.$token)->assertRedirect($redirect);

            $this->assertSame([
                'utm_source' => $source,
                'utm_medium' => $medium,
                'utm_campaign' => 'sanskrit_zero_webinar_jan_2027',
                'utm_content' => $content,
                'utm_term' => 'beginner',
            ], session(config('tracked_links.session_key')), $token);
        }

        // Немонтированные комбинации держат 404 (см. ksh3-ors-p).
        $this->get('/ga/zima27-mg-t')->assertNotFound();
        $this->get('/ga/zima27-yt-c')->assertNotFound();
    }

    /** @test */
    public function ksh3_story_key_routes_to_the_course_card_with_story_attribution(): void
    {
        $this->get('/ga/ksh3-rs-st-v-20261029-01')
            ->assertRedirect('/k/kasmirskii-sivaizm-3-potok-2026');

        $this->assertSame([
            'utm_source' => 'telegram_rusamskrtam',
            'utm_medium' => 'story',
            'utm_campaign' => 'kashmir_shaivism_open_oct_2026',
            'utm_content' => 'v_story_20261029_01',
            'utm_term' => 'overview',
        ], session(config('tracked_links.session_key')));
    }

    /** @test */
    public function kula_membership_keys_route_each_owned_channel_to_login_checkout_and_klub(): void
    {
        $channels = [
            'ors' => ['telegram_samskrte', 'owned_channel'],
            'mg' => ['telegram_marcisgasuns', 'owned_channel'],
            'samskrtam' => ['samskrtam', 'crosslink'],
            'inst' => ['telegram_institutsanskrita', 'owned_channel'],
        ];

        $destinations = [
            '1' => '/login',
            '2' => '/checkout/5038',
            '2q' => '/checkout/5039',
            '2y' => '/checkout/5040',
            '3' => '/klub',
            '4' => '/klub',
        ];

        foreach ($channels as $channel => [$source, $medium]) {
            foreach ($destinations as $creative => $redirect) {
                $token = "kula-{$channel}-{$creative}";
                $this->flushSession();
                $this->get('/ga/'.$token)->assertRedirect($redirect);

                $this->assertSame([
                    'utm_source' => $source,
                    'utm_medium' => $medium,
                    'utm_campaign' => 'membership_dec_2026',
                    'utm_content' => "kula_{$creative}",
                    'utm_term' => 'membership',
                ], session(config('tracked_links.session_key')), $token);
            }
        }

        $this->get('/ga/kula-ors-5')->assertNotFound();
        $this->get('/ga/kula-vk-1')->assertNotFound();
    }
}
