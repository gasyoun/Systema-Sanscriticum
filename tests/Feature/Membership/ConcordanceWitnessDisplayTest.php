<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\File;

final class ConcordanceWitnessDisplayTest extends MembershipTestCase
{
    private const CONCORDANCE = '/dvaram/concordance?lesson=XXXI';

    private const LESSON_FIRST = '/dvaram/lesson-first?lesson=XXXI';

    private const LEGACY_GRID = [
        'verdict' => 'F12 fixture baseline',
        'buhler' => 'F12 fixture Bühler',
        'whitney' => 'F12 fixture Whitney',
        'zalizniak-1978' => 'F12 fixture 1978',
        'kochergina' => 'F12 fixture Kochergina',
    ];

    private const APTE = 'F12 fixture Apte <em>text</em>';

    private const KONSPEKT = 'F12 fixture 2004';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    public function test_club_readers_keep_legacy_payload_without_empty_witnesses(): void
    {
        $this->asClubMember();

        $this->withFixture(self::LEGACY_GRID, function (): void {
            foreach ([self::CONCORDANCE, self::LESSON_FIRST] as $url) {
                $this->get($url)
                    ->assertOk()
                    ->assertSeeInOrder(array_values(self::LEGACY_GRID))
                    ->assertDontSee('Apte 1885 (синтаксис)')
                    ->assertDontSee('Зализняк, Конспект 2004');
            }
        });
    }

    public function test_club_readers_display_both_new_witnesses_separately_and_escape_text(): void
    {
        $this->asClubMember();

        $this->withFixture(self::LEGACY_GRID + [
            'apte' => self::APTE,
            'zalizniak-2004' => self::KONSPEKT,
            'zalizniak-1975' => 'F12 fixture unsupported witness',
        ], function (): void {
            foreach ([self::CONCORDANCE, self::LESSON_FIRST] as $url) {
                $this->get($url)
                    ->assertOk()
                    ->assertSeeInOrder([
                        ...array_values(self::LEGACY_GRID),
                        'Apte 1885 (синтаксис)',
                        self::APTE,
                        'Зализняк, Конспект 2004',
                        self::KONSPEKT,
                    ])
                    ->assertDontSee(self::APTE, false)
                    ->assertDontSee('F12 fixture unsupported witness');
            }
        });
    }

    public function test_guest_and_non_club_access_stays_unchanged(): void
    {
        $this->withFixture(self::LEGACY_GRID + [
            'apte' => self::APTE,
            'zalizniak-2004' => self::KONSPEKT,
        ], function (): void {
            $this->get(self::CONCORDANCE)->assertRedirect();
            $this->get(self::LESSON_FIRST)->assertRedirect();

            foreach ([null, MembershipTier::Basic] as $tier) {
                $user = User::factory()->create();
                if ($tier !== null) {
                    $this->payClub($user, 1, $tier);
                }

                $this->actingAs($user)->get(self::CONCORDANCE)
                    ->assertForbidden()
                    ->assertDontSee(self::KONSPEKT);

                $this->get(self::LESSON_FIRST)
                    ->assertOk()
                    ->assertSee('Подключить клуб')
                    ->assertDontSee(self::APTE)
                    ->assertDontSee(self::KONSPEKT);
            }
        });
    }

    private function asClubMember(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);
        $this->actingAs($club);
    }

    /**
     * Real routes and templates, using only synthetic data from a temporary resource directory.
     *
     * @param  array<string, string>  $exceptions
     */
    private function withFixture(array $exceptions, Closure $test): void
    {
        $app = $this->app;
        $base = $app->basePath();
        $public = $app->publicPath();
        $storage = $app->storagePath();
        $lang = $app->langPath();
        $bootstrap = $app->bootstrapPath();
        $fixture = sys_get_temp_dir().'/concordance-f12-'.bin2hex(random_bytes(8));
        $data = $fixture.'/resources/data';

        try {
            File::ensureDirectoryExists($data);
            File::put($data.'/lesson_first_guides.json', '{"lessons":{}}');
            File::put($data.'/grammar_concordance.json', json_encode([
                'lessons' => [[
                    'lesson' => 'XXXI',
                    'title' => 'F12 fixture lesson',
                    'topics' => [[
                        'key' => 'f12-fixture',
                        'title' => 'F12 fixture topic',
                        'buhler_locus' => 'F12 fixture locus',
                        'exceptions' => $exceptions,
                    ]],
                ]],
            ], JSON_THROW_ON_ERROR));

            $app->setBasePath($fixture);
            // Keep the existing layout's assets, translations and compiled view paths.
            $app->usePublicPath($public)->useStoragePath($storage);
            $app->useLangPath($lang)->useBootstrapPath($bootstrap);

            $test();
        } finally {
            $app->setBasePath($base);
            $app->usePublicPath($public)->useStoragePath($storage);
            $app->useLangPath($lang)->useBootstrapPath($bootstrap);
            File::deleteDirectory($fixture);
        }
    }
}
