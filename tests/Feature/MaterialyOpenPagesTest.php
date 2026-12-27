<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H8210 — открытые страницы материалов и наборов к этапам курса Кочергиной.
 *
 * Публично без auth (решение MG 13-11-2026). Acceptance: каждый набор имеет
 * постоянный URL, разделы «сделать сейчас / для справки / по желанию», порядок
 * работы и признак готовности; каждый материал переиспользуется без
 * дублирования; заблокированные исходники НЕ отдаются мёртвыми ссылками;
 * файлы в реестре имеют версию и формат; сырые стенограммы не публикуются.
 */
class MaterialyOpenPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_is_public_and_lists_all_bundles(): void
    {
        $response = $this->get('/materialy');

        $response->assertOk();
        foreach ($this->bundleSlugs() as $slug) {
            $response->assertSee('/materialy/'.$slug, false);
        }
    }

    public function test_each_bundle_renders_three_sections_and_readiness(): void
    {
        foreach ($this->bundleSlugs() as $slug) {
            $response = $this->get('/materialy/'.$slug);

            $response->assertOk();
            $response->assertSee('Сделать сейчас');
            $response->assertSee('Для справки');
            $response->assertSee('По желанию');
            $response->assertSee('Признак готовности идти дальше');
            $response->assertSee('Главная');
        }
    }

    public function test_unknown_bundle_is_404(): void
    {
        $this->get('/materialy/net-takogo-nabora')->assertNotFound();
    }

    public function test_registry_files_exist_on_disk_with_version_and_format(): void
    {
        $registry = $this->registry();

        foreach ($registry['materials'] as $id => $material) {
            foreach ($material['files'] ?? [] as $file) {
                self::assertFileExists(
                    public_path($file['path']),
                    "материал {$id}: файл {$file['path']} отсутствует"
                );
                self::assertNotEmpty($file['format'] ?? '', "материал {$id}: нет формата");
                self::assertNotEmpty($file['version'] ?? '', "материал {$id}: нет версии");
            }
        }
    }

    public function test_blocked_and_pending_materials_render_no_links(): void
    {
        $registry = $this->registry();

        foreach ($registry['bundles'] as $bundle) {
            foreach (['now', 'reference', 'optional'] as $section) {
                foreach ($bundle[$section] ?? [] as $ref) {
                    $material = $registry['materials'][$ref['material']] ?? null;
                    self::assertNotNull($material, "набор {$bundle['slug']}: неизвестный материал {$ref['material']}");

                    if (in_array($material['status'], ['blocked', 'pending'], true)) {
                        self::assertArrayNotHasKey(
                            'files', $material,
                            "заблокированный материал {$ref['material']} не должен иметь файлов"
                        );
                        self::assertArrayNotHasKey(
                            'url', $material,
                            "заблокированный материал {$ref['material']} не должен иметь ссылок"
                        );
                    }
                }
            }
        }
    }

    public function test_zalizniak_reader_has_toc_anchors_and_downloads(): void
    {
        $response = $this->get('/materialy/zalizniak');

        $response->assertOk();
        $toc = json_decode(
            (string) file_get_contents(resource_path('data/materialy/zalizniak-reader-toc.json')),
            true
        );
        self::assertNotEmpty($toc['sections']);

        // Прямые ссылки на разделы (43 якоря реестра ANCHORS.tsv).
        foreach ($toc['sections'] as $entry) {
            $response->assertSee('href="#'.$entry['anchor'].'"', false);
            $response->assertSee('id="'.$entry['anchor'].'"', false);
        }

        // Загрузки всех форматов (PDF проверен отдельно: 22 стр., кириллица).
        $response->assertSee('konspekt-2015-11.pdf', false);
        $response->assertSee('konspekt-2015-11.docx', false);
        self::assertFileExists(public_path('materialy-assets/zalizniak/konspekt-2015-11.pdf'));

        // Текст реально присутствует (веб-версия = сам консспект).
        $response->assertSee('конспект грамматических сведений');
    }

    public function test_reader_fragment_contains_root_sign_sections(): void
    {
        $html = (string) file_get_contents(resource_path('data/materialy/zalizniak-reader.html'));

        self::assertStringContainsString('Морфонология', $html);
        self::assertStringContainsString('Склонение', $html);
        self::assertStringContainsString('Спряжение', $html);
        self::assertStringContainsString('Внешние сандхи', $html);
        self::assertStringContainsString('id="za-sandhi-vneshnie"', $html);
        self::assertStringContainsString('id="za-sandhi-vnutrennie"', $html);
    }

    public function test_no_raw_transcript_content_leaks_to_public_pages(): void
    {
        // Canary: имена/реплики из исходного корпуса не должны попадать на
        // публичные страницы (в реестре — только обобщённые свидетельства).
        $routes = ['/materialy', '/materialy/zalizniak'];
        foreach ($this->bundleSlugs() as $slug) {
            $routes[] = '/materialy/'.$slug;
        }

        foreach ($routes as $route) {
            $body = (string) $this->get($route)->getContent();
            foreach (['Юля Шелест', 'Денис, ты у меня', 'мемрайз', 'Ирина, прошу'] as $canary) {
                self::assertStringNotContainsString($canary, $body, "canary {$canary} на {$route}");
            }
        }
    }

    public function test_builder_check_gate_is_green(): void
    {
        // pandoc есть на машинах сборки (Mac/MSI), но не на GitHub-раннере —
        // там гейт пропускается, derive-don't-store проверяется локально.
        $pandoc = trim((string) shell_exec('command -v pandoc 2>/dev/null'));
        if ($pandoc === '') {
            $this->markTestSkipped('pandoc недоступен на этом раннере — parity-гейт билдера проверяется на машинах сборки.');
        }

        $exit = -1;
        $output = '';
        exec(
            'python3 '.escapeshellarg(base_path('scripts/build_materialy_zalizniak.py')).' --check 2>&1',
            $outputLines,
            $exit
        );
        $output = implode("\n", $outputLines);

        self::assertSame(0, $exit, "derive-don't-store drift:\n{$output}");
    }

    /**
     * @return list<string>
     */
    private function bundleSlugs(): array
    {
        return array_map(
            static fn (array $bundle): string => $bundle['slug'],
            $this->registry()['bundles']
        );
    }

    /**
     * @return array{materials: array<string, mixed>, bundles: list<array<string, mixed>>}
     */
    private function registry(): array
    {
        $payload = json_decode(
            (string) file_get_contents(resource_path('data/materialy.json')),
            true
        );
        self::assertIsArray($payload);

        /** @var array{materials: array<string, mixed>, bundles: list<array<string, mixed>>} $payload */
        return $payload;
    }
}
