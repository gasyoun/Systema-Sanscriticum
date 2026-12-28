<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Support\MicShadowClassifier;
use Illuminate\Support\Facades\File;
use MessageClassifier\Classifier;
use MessageClassifier\Loader;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * H3529: vendored копия пакета message-intent-classifier жива и её PHP-движок
 * проходит golden-vectors так же, как upstream parity_run.php. Требует
 * symfony/yaml — в проде он не ставится (dev-only dep), поэтому вне
 * dev-окружения тест честно пропускается; CI всегда прогоняет его.
 */
class VendoredMessageClassifierParityTest extends TestCase
{
    public function test_vendored_php_engine_passes_golden_vectors(): void
    {
        if (! class_exists(Yaml::class)) {
            $this->markTestSkipped('symfony/yaml not installed (no-dev environment) — covered by CI');
        }

        $packageRoot = base_path('tools/message-intent-classifier');
        $this->assertFileExists($packageRoot.'/PINNED_SHA', 'vendored snapshot metadata missing');

        $goldenPath = $packageRoot.'/vectors/golden.json';
        $this->assertFileExists($goldenPath);

        $doc = json_decode((string) file_get_contents($goldenPath), true);
        $vectors = $doc['vectors'] ?? [];
        $this->assertGreaterThanOrEqual(60, count($vectors), 'golden vector pack looks truncated');

        $this->assertVendoredGoldenVectors($packageRoot, $vectors);
    }

    /**
     * Копия пути должна грузиться первой в чистом процессе: иначе обычный
     * golden-тест уже подключил исходный Loader, и старый require_once тоже
     * прошёл бы, не поймав повторное объявление.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_golden_vectors_survive_a_loader_already_required_from_a_copied_path(): void
    {
        if (! class_exists(Yaml::class)) {
            $this->markTestSkipped('symfony/yaml not installed (no-dev environment) — covered by CI');
        }

        $this->assertFalse(class_exists(Loader::class, false));
        $this->assertFalse(class_exists(Classifier::class, false));

        $source = base_path('tools/message-intent-classifier');
        $root = storage_path('framework/testing/mic-parity-order-'.getmypid());

        try {
            $copiedLoader = $this->copyClassifierPackage($source, $root);

            MicShadowClassifier::fromPackageRoot($root);

            $loaded = (new ReflectionClass(Loader::class))->getFileName();
            $this->assertNotFalse($loaded);
            $this->assertSame(realpath($copiedLoader), realpath((string) $loaded));

            $this->assertVendoredGoldenVectors($source, $this->goldenVectors($source));
        } finally {
            File::deleteDirectory($root);
        }
    }

    /**
     * Обратный порядок: исходный Loader уже загружен, копия пути его не
     * объявляет второй раз, golden-векторы остаются на исходном классе.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_golden_vectors_survive_when_the_original_loader_was_required_first(): void
    {
        if (! class_exists(Yaml::class)) {
            $this->markTestSkipped('symfony/yaml not installed (no-dev environment) — covered by CI');
        }

        $this->assertFalse(class_exists(Loader::class, false));

        $source = base_path('tools/message-intent-classifier');
        $this->assertVendoredGoldenVectors($source, $this->goldenVectors($source));

        $original = (new ReflectionClass(Loader::class))->getFileName();
        $this->assertNotFalse($original);
        $this->assertSame(realpath($source.'/php/MessageClassifier/Loader.php'), realpath((string) $original));

        $root = storage_path('framework/testing/mic-parity-original-'.getmypid());

        try {
            $this->copyClassifierPackage($source, $root);
            MicShadowClassifier::fromPackageRoot($root);

            $loaded = (new ReflectionClass(Loader::class))->getFileName();
            $this->assertNotFalse($loaded);
            $this->assertSame(realpath($source.'/php/MessageClassifier/Loader.php'), realpath((string) $loaded));

            $this->assertVendoredGoldenVectors($source, $this->goldenVectors($source));
        } finally {
            File::deleteDirectory($root);
        }
    }

    #[RequiresPhpunit('11')]
    public function test_generated_json_twins_match_vendored_yaml_rule_counts(): void
    {
        $rulesDir = base_path('tools/message-intent-classifier/rules/v1');

        $yamlFiles = File::glob($rulesDir.'/*.yaml');
        $jsonFiles = File::glob($rulesDir.'/*.json');

        $this->assertNotEmpty($yamlFiles);
        $this->assertCount(count($yamlFiles), $jsonFiles, 'every rules/v1/*.yaml must ship a generated .json twin');

        if (! class_exists(Yaml::class)) {
            $this->markTestSkipped('symfony/yaml not installed (no-dev environment) — covered by CI');
        }

        foreach ($yamlFiles as $yamlPath) {
            $jsonPath = substr($yamlPath, 0, -5).'.json';
            $this->assertFileExists($jsonPath);

            $yamlDoc = Yaml::parseFile($yamlPath);
            $jsonDoc = json_decode((string) file_get_contents($jsonPath), true);

            $this->assertSame(
                count($yamlDoc['rules']),
                count($jsonDoc['rules']),
                basename($yamlPath).': rule count drift between YAML and generated JSON',
            );

            foreach ($yamlDoc['rules'] as $i => $entry) {
                $this->assertSame($entry['category'], $jsonDoc['rules'][$i]['category']);
                $this->assertSame($entry['patterns'], array_values($jsonDoc['rules'][$i]['patterns']));
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function goldenVectors(string $packageRoot): array
    {
        $goldenPath = $packageRoot.'/vectors/golden.json';
        $this->assertFileExists($goldenPath);

        $doc = json_decode((string) file_get_contents($goldenPath), true);
        $vectors = $doc['vectors'] ?? [];
        $this->assertGreaterThanOrEqual(60, count($vectors), 'golden vector pack looks truncated');

        return $vectors;
    }

    /**
     * @param  list<array<string, mixed>>  $vectors
     */
    private function assertVendoredGoldenVectors(string $packageRoot, array $vectors): void
    {
        // require_once помнит путь, а не имя класса. Теневой тест копирует
        // Loader.php в другой каталог и грузит его первым: повторный require
        // исходного файла тогда объявляет MessageClassifier\Loader второй раз.
        if (! class_exists(Loader::class, false)) {
            require_once $packageRoot.'/php/MessageClassifier/Loader.php';
        }
        if (! class_exists(Classifier::class, false)) {
            require_once $packageRoot.'/php/MessageClassifier/Classifier.php';
        }

        $loader = new Loader($packageRoot);
        $classifier = new Classifier($loader);

        $failures = [];

        foreach ($vectors as $vector) {
            $got = $classifier->classifyAll((string) $vector['text']);

            foreach (Loader::PLANES as $plane) {
                $want = $vector['expect'][$plane] ?? null;
                $have = $got[$plane];

                $wantCategory = is_array($want) ? ($want['category'] ?? null) : $want;

                if ($wantCategory === null && $have !== null) {
                    $failures[] = "{$vector['id']}: plane={$plane} expected null, got {$have['category']}";

                    continue;
                }

                if ($wantCategory !== null
                    && (($have['category'] ?? null) !== $wantCategory)) {
                    $failures[] = "{$vector['id']}: plane={$plane} want {$wantCategory}, got ".($have['category'] ?? 'null');
                }
            }
        }

        $this->assertSame([], $failures, "vendored engine diverges from golden vectors:\n".implode("\n", $failures));
    }

    private function copyClassifierPackage(string $source, string $root): string
    {
        File::ensureDirectoryExists($root.'/rules/v1');
        File::ensureDirectoryExists($root.'/php/MessageClassifier');
        $copiedLoader = $root.'/php/MessageClassifier/Loader.php';
        File::copy($source.'/php/MessageClassifier/Loader.php', $copiedLoader);
        foreach (File::glob($source.'/rules/v1/*.json') as $json) {
            File::copy($json, $root.'/rules/v1/'.basename($json));
        }

        return $copiedLoader;
    }
}
