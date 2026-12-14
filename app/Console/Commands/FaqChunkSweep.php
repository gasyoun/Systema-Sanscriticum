<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Support\Faq\Bm25FaqRetriever;
use App\Services\Support\Faq\FaqCorpusParser;
use App\Services\Support\Faq\HybridRetriever;
use Illuminate\Console\Command;

/**
 * H8957 — chunk-size sweep over the committed 100Q fixture: измерить, как
 * гранулярность чанков корпусa faq.md влияет на retrieval-качество и на
 * байты промпта.
 *
 * Варианты гранулярности:
 *   - h3        — боевой корпус как есть (один чанк на ###-раздел);
 *   - h2-merge  - ###-строки выброшены из временного faq.md → один гигантский
 *                 чанк на ##-раздел (негативный класс: ожидается коллапс);
 *   - para-N    - абзацы (разделенные пустой строкой) жадно упаковываются в
 *                 пакеты по N символов; заголовки ##/### повторяются перед
 *                 каждым пакетом, поэтому chunk_id пакета совпадает с
 *                 боевым id раздела — один и тот же id может занять
 *                 несколько слотов top-K (тот самый waste дубликатов).
 *
 * Реюз, не дублирование: ранжирование — тот же Bm25FaqRetriever (verbatim),
 * парсинг — тот же FaqCorpusParser (verbatim) с переопределением пути;
 * пороги категорий D/F — алгоритм faq:score-floor (FaqRagScoreFloor, R3:
 * точность top-1 ≥ 95 % при покрытии ≥ 30 %). Производственный корпус и
 * флаги не трогаются: варианты — временные файлы, retriever получает
 * ?path поверх стандартного контракта H2448.
 *
 * Measurement-only (goal-exempt H8957): команда пишет JSON + таблицу и
 * ничего не переключает.
 */
class FaqChunkSweep extends Command
{
    /** @var list<string> */
    private const VARIANT_ORDER = ['h3', 'h2-merge', 'para-400', 'para-800', 'para-1600'];

    protected $signature = 'faq:chunk-sweep
        {--fixture=tests/fixtures/faq_rag_eval.json : золотой набор с expected_chunk_ids}
        {--corpus=resources/knowledge/faq.md : исходный корпус}
        {--depth=20 : глубина ранжирования для метрик hit/recall/MRR}
        {--prompt-k=20,6 : значения K для замера байтов промпта}
        {--para-sizes=400,800,1600 : размеры para-пакетов в символах}
        {--floor-categories=D,F : категории для порогов скора (алгоритм faq:score-floor)}
        {--floor-precision=0.95 : требуемая точность top-1 на пороге (R3)}
        {--floor-min-coverage=0.30 : минимальное покрытие категории на пороге}
        {--knee-tolerance=0.02 : допуск к лучшему top5 при выборе knee-варианта}
        {--out=docs/faq_chunk_sweep/sweep.json : куда записать JSON-артефакт}
        {--keep : не удалять временные файлы вариантов}';

    protected $description = 'H8957: chunk-size sweep (h3 / h2-merge / para-N) — hit rate vs prompt bytes over the committed fixture';

    public function handle(Bm25FaqRetriever $retriever, FaqCorpusParser $parser): int
    {
        $fixturePath = $this->resolvePath((string) $this->option('fixture'));
        $corpusPath = $this->resolvePath((string) $this->option('corpus'));
        if (! is_file($fixturePath)) {
            $this->error("no fixture at {$fixturePath}");

            return self::FAILURE;
        }
        if (! is_file($corpusPath)) {
            $this->error("no corpus at {$corpusPath}");

            return self::FAILURE;
        }

        $depth = max(1, (int) $this->option('depth'));
        $promptKs = array_values(array_filter(
            array_map(intval(...), explode(',', (string) $this->option('prompt-k'))),
            static fn (int $k): bool => $k >= 1,
        ));
        if ($promptKs === []) {
            $promptKs = [20, 6];
        }
        $paraSizes = array_values(array_filter(
            array_map(intval(...), explode(',', (string) $this->option('para-sizes'))),
            static fn (int $n): bool => $n >= 50,
        ));
        if ($paraSizes === []) {
            $paraSizes = [400, 800, 1600];
        }
        $floorCategories = array_values(array_filter(array_map(
            static fn (string $s): string => trim($s),
            explode(',', (string) $this->option('floor-categories')),
        )));
        $floorPrecision = (float) $this->option('floor-precision');
        $floorMinCoverage = (float) $this->option('floor-min-coverage');
        $kneeTolerance = (float) $this->option('knee-tolerance');

        /** @var array{items: list<array<string, mixed>>} $fixture */
        $fixture = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
        $items = $fixture['items'] ?? [];
        if ($items === []) {
            $this->error('fixture has no items');

            return self::FAILURE;
        }

        // 0YS: отказные карточки (пустой expected + must_refuse) — не знаменатель
        // hit/recall/MRR; их измеряет refusal accuracy живой F-полосы (FaqRagEvalTest).
        $isRefusalCard = static fn (array $i): bool => ! empty($i['must_refuse']) && ($i['expected_chunk_ids'] ?? []) === [];
        $graded = array_values(array_filter($items, static fn (array $i): bool => ! $isRefusalCard($i)));
        $refusalCount = count($items) - count($graded);

        $tempDir = storage_path('framework/faq-sweep');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $corpusBytes = filesize($corpusPath);
        $this->info(sprintf(
            'H8957 chunk sweep: fixture=%s (items=%d graded=%d refusal=%d) corpus=%s (%s bytes) depth=%d prompt_k=%s',
            basename($fixturePath),
            count($items),
            count($graded),
            $refusalCount,
            basename($corpusPath),
            number_format((float) $corpusBytes, 0, ',', ' '),
            $depth,
            implode('/', $promptKs),
        ));

        $variants = [];
        $tempFiles = [];

        try {
            foreach ($this->variantFiles($corpusPath, $tempDir, $paraSizes) as $variant) {
                if ($variant['temp']) {
                    file_put_contents($variant['path'], $variant['content']);
                    $tempFiles[] = $variant['path'];
                }

                $chunks = $parser->chunks($variant['path']);
                $metrics = $this->measure($retriever, $graded, $variant['path'], $depth, $promptKs, $floorCategories, $floorPrecision, $floorMinCoverage);

                $this->line(sprintf(
                    '  %-10s chunks=%-3d top1=%.3f top3=%.3f top5=%.3f recall5=%.3f MRR=%.3f bytesK%d=%s bytesK%d=%s',
                    $variant['name'],
                    count($chunks),
                    $metrics['top1'],
                    $metrics['top3'],
                    $metrics['top5'],
                    $metrics['recall5'],
                    $metrics['mrr'],
                    $promptKs[0],
                    number_format($metrics['prompt_bytes'][$promptKs[0]], 1, ',', ' '),
                    $promptKs[1] ?? $promptKs[0],
                    number_format($metrics['prompt_bytes'][$promptKs[1] ?? $promptKs[0]], 1, ',', ' '),
                ));

                $variants[] = [
                    'name' => $variant['name'],
                    'path' => $variant['temp'] ? basename($variant['path']) : $this->relativeToBase($variant['path']),
                    'temp' => $variant['temp'],
                    'chunks' => count($chunks),
                    'bytes' => is_file($variant['path']) ? (int) filesize($variant['path']) : 0,
                    // Чанков меньше, чем depth: top-K забирает весь корпус,
                    // hit-метрики тривиально 1.0 и ранжирование не измеряется.
                    'saturated' => count($chunks) < $depth,
                    'metrics' => $metrics,
                ];
            }

            $knee = $this->pickKnee($variants, $promptKs, $kneeTolerance);
        } finally {
            if (! (bool) $this->option('keep')) {
                foreach ($tempFiles as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        }

        $kneeName = $knee['variant'];
        $this->table(
            array_merge(
                ['variant', 'chunks', 'graded', 'top1', 'top3', 'top5', 'recall@5', 'MRR'],
                array_map(static fn (int $k): string => "bytes@K={$k}", $promptKs),
                ['knee'],
            ),
            array_map(static fn (array $v): array => array_merge(
                [
                    $v['name'],
                    (string) $v['chunks'],
                    (string) ($v['metrics']['graded'] ?? 0),
                    sprintf('%.3f', $v['metrics']['top1']),
                    sprintf('%.3f', $v['metrics']['top3']),
                    sprintf('%.3f', $v['metrics']['top5']),
                    sprintf('%.3f', $v['metrics']['recall5']),
                    sprintf('%.3f', $v['metrics']['mrr']),
                ],
                array_map(
                    static fn (int $k): string => number_format($v['metrics']['prompt_bytes'][$k], 0, ',', ' '),
                    $promptKs,
                ),
                [$v['name'] === $kneeName ? '★ knee' : ''],
            ), $variants),
        );

        foreach ($variants as $v) {
            foreach ($v['metrics']['floors'] as $category => $floor) {
                $this->line(sprintf(
                    '  floor %-10s cat %s: %s (precision %.3f, coverage %.3f, base top1 %.3f)',
                    $v['name'],
                    $category,
                    $floor['reached'] ? sprintf('threshold >= %.1f', $floor['threshold']) : 'недостижимо',
                    $floor['precision'],
                    $floor['coverage'],
                    $floor['base_top1'],
                ));
            }
        }

        $saturatedNames = array_values(array_map(
            static fn (array $v): string => $v['name'],
            array_filter($variants, static fn (array $v): bool => ! empty($v['saturated'])),
        ));
        if ($saturatedNames !== []) {
            $this->warn(sprintf(
                'saturated variants (chunks < depth=%d → top-N trivially 1.0, ranking not measured, excluded from knee): %s',
                $depth,
                implode(', ', $saturatedNames),
            ));
        }

        $this->info(sprintf(
            'knee variant: %s (rule: lowest prompt bytes @K=%d within %.0fpp of the best top5; tie-break: bytes @K=%d)',
            $kneeName,
            $promptKs[1] ?? $promptKs[0],
            $kneeTolerance * 100,
            $promptKs[0],
        ));

        $report = [
            'handoff' => 'H8957',
            'generated_at' => date('c'),
            'fixture' => [
                'path' => $this->relativeToBase($fixturePath),
                'items' => count($items),
                'graded' => count($graded),
                'refusal' => $refusalCount,
            ],
            'corpus_path' => $this->relativeToBase($corpusPath),
            'params' => [
                'depth' => $depth,
                'prompt_k' => $promptKs,
                'para_sizes' => $paraSizes,
                'floor_categories' => $floorCategories,
                'floor_precision' => $floorPrecision,
                'floor_min_coverage' => $floorMinCoverage,
                'knee_tolerance' => $kneeTolerance,
                'heading_weight' => max(1, (int) config('support.faq_rag.heading_weight', 5)),
                'bm25' => ['k1' => 1.5, 'b' => 0.75],
            ],
            'knee' => $knee,
            'variants' => $variants,
        ];

        $outPath = $this->resolvePath((string) $this->option('out'));
        $outDir = dirname($outPath);
        if (! is_dir($outDir)) {
            mkdir($outDir, 0775, true);
        }
        file_put_contents(
            $outPath,
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        $this->info("sweep JSON written: {$outPath}");

        return self::SUCCESS;
    }

    /**
     * Файлы вариантов: h3 — боевой корпус без изменений (не temp);
     * h2-merge — ### выброшены; para-N — пакеты абзацев с повторенными
     * заголовками (chunk_id пакета = боевому id раздела).
     *
     * @return list<array{name: string, path: string, content: string, temp: bool}>
     */
    private function variantFiles(string $corpusPath, string $tempDir, array $paraSizes): array
    {
        $variants = [[
            'name' => 'h3',
            'path' => $corpusPath,
            'content' => '',
            'temp' => false,
        ]];

        $lines = preg_split("/\r\n|\n|\r/", (string) file_get_contents($corpusPath)) ?: [];

        $h2Merge = [];
        foreach ($lines as $line) {
            if (preg_match('/^###/u', $line) === 1) {
                continue;
            }
            $h2Merge[] = $line;
        }
        $variants[] = [
            'name' => 'h2-merge',
            'path' => $tempDir.'/h2-merge.md',
            'content' => implode("\n", $h2Merge),
            'temp' => true,
        ];

        foreach ($paraSizes as $size) {
            $variants[] = [
                'name' => 'para-'.$size,
                'path' => $tempDir.'/para-'.$size.'.md',
                'content' => $this->packParagraphs($lines, $size),
                'temp' => true,
            ];
        }

        return $variants;
    }

    /**
     * Жадная упаковка абзацев в пакеты по N символов (mb_strlen тела пакета,
     * без заголовков). Заголовки ##/### повторяются перед каждым пакетом,
     * поэтому все пакеты одного раздела несут один chunk_id — retriever
     * видит same-section дубликаты, и их цену (слоты top-K + байты промпта)
     * замеряет именно эта команда.
     */
    private function packParagraphs(array $lines, int $size): string
    {
        $out = [];
        $h2 = null;
        $h3 = null;
        $packet = [];      // list<string> абзацев текущего пакета
        $packetLen = 0;
        $para = [];        // list<string> строк текущего абзаца

        $flushPara = function () use (&$para, &$packet, &$packetLen, $size, &$out, &$h2, &$h3): void {
            $text = trim(implode("\n", $para));
            $para = [];
            if ($text === '') {
                return;
            }
            $len = mb_strlen($text, 'UTF-8');
            // Жадно: пакет добирает абзацы, пока не превысит N. Слишком
            // большой абзац идет один в новый пакет и не выбрасывается.
            if ($packet !== [] && $packetLen + 2 + $len > $size) {
                $this->emitPacket($out, $h2, $h3, $packet);
                $packet = [];
                $packetLen = 0;
            }
            $packet[] = $text;
            $packetLen += ($packetLen > 0 ? 2 : 0) + $len;
        };
        $flushPacket = function () use (&$packet, &$packetLen, &$flushPara, &$out, &$h2, &$h3): void {
            $flushPara();
            if ($packet !== []) {
                $this->emitPacket($out, $h2, $h3, $packet);
                $packet = [];
                $packetLen = 0;
            }
        };

        foreach ($lines as $line) {
            if (preg_match('/^###\s+(.+)$/u', $line, $m) === 1) {
                $flushPacket();
                $h3 = trim($m[1]);

                continue;
            }
            if (preg_match('/^##\s+(.+)$/u', $line, $m) === 1) {
                $flushPacket();
                $h2 = trim($m[1]);
                $h3 = null;

                continue;
            }
            if (preg_match('/^#\s+/u', $line) === 1) {
                continue; // документный H1 — не граница чанка
            }
            if (str_starts_with(trim($line), '<!--')) {
                continue;
            }
            if (trim($line) === '') {
                $flushPara();

                continue;
            }
            $para[] = $line;
        }
        $flushPacket();

        return implode("\n", $out);
    }

    /**
     * @param  list<string>  $out
     * @param  list<string>  $packet
     */
    private function emitPacket(array &$out, ?string $h2, ?string $h3, array $packet): void
    {
        if ($h2 !== null && $h2 !== '') {
            $out[] = '## '.$h2;
        }
        if ($h3 !== null && $h3 !== '') {
            $out[] = '### '.$h3;
        }
        $out[] = '';
        foreach ($packet as $i => $para) {
            $out[] = $para;
            if ($i < count($packet) - 1) {
                $out[] = '';
            }
        }
        $out[] = '';
    }

    /**
     * Метрики одного варианта по graded-набору.
     *
     * @param  list<array<string, mixed>>  $graded
     * @param  list<int>  $promptKs
     * @param  list<string>  $floorCategories
     * @return array{graded: int, top1: float, top3: float, top5: float, recall5: float, mrr: float, prompt_bytes: array<int, float>, floors: array<string, array{reached: bool, threshold: float, precision: float, coverage: float, base_top1: float}>}
     */
    private function measure(
        Bm25FaqRetriever $retriever,
        array $graded,
        string $path,
        int $depth,
        array $promptKs,
        array $floorCategories,
        float $floorPrecision,
        float $floorMinCoverage,
    ): array {
        $hits1 = 0;
        $hits3 = 0;
        $hits5 = 0;
        $rrSum = 0.0;
        $bytesSum = array_fill_keys($promptKs, 0);
        $byCategory = [];

        $n = 0;
        foreach ($graded as $item) {
            $expected = array_values(array_map('strval', $item['expected_chunk_ids'] ?? []));
            if ($expected === []) {
                continue;
            }
            $n++;

            $ranked = $retriever->retrieveChunks((string) $item['question'], $depth, $path);

            // unique-section: дубликаты id (para-варианты) считаются один раз.
            $ids = [];
            foreach ($ranked as $hit) {
                $cid = $hit['chunk']->chunkId;
                if (! in_array($cid, $ids, true)) {
                    $ids[] = $cid;
                }
            }

            $rank = $this->firstRelevantRank($ids, $expected);
            if ($rank !== null) {
                if ($rank <= 1) {
                    $hits1++;
                }
                if ($rank <= 3) {
                    $hits3++;
                }
                if ($rank <= 5) {
                    $hits5++;
                }
                $rrSum += 1.0 / $rank;
            }

            foreach ($promptKs as $k) {
                $bytes = 0;
                foreach (array_slice($ranked, 0, $k) as $hit) {
                    $bytes += strlen($hit['chunk']->body);
                }
                $bytesSum[$k] += $bytes;
            }

            $category = (string) ($item['category'] ?? '-');
            if (in_array($category, $floorCategories, true) && $ranked !== []) {
                $byCategory[$category][] = [
                    'score' => (float) $ranked[0]['score'],
                    'correct' => $rank !== null && $rank <= 1,
                ];
            }
        }

        $denom = max(1, $n);
        $floors = [];
        foreach ($floorCategories as $category) {
            $rows = $byCategory[$category] ?? [];
            $floors[$category] = $rows === []
                ? ['reached' => false, 'threshold' => 0.0, 'precision' => 0.0, 'coverage' => 0.0, 'base_top1' => 0.0]
                : $this->bestThreshold($rows, $floorPrecision, $floorMinCoverage);
        }

        $promptBytes = [];
        foreach ($promptKs as $k) {
            $promptBytes[$k] = $bytesSum[$k] / $denom;
        }

        return [
            'graded' => $n,
            'top1' => $hits1 / $denom,
            'top3' => $hits3 / $denom,
            'top5' => $hits5 / $denom,
            'recall5' => $hits5 / $denom,
            'mrr' => $rrSum / $denom,
            'prompt_bytes' => $promptBytes,
            'floors' => $floors,
        ];
    }

    /**
     * Ранг (с 1) первого ожидаемого раздела в выдаче или null.
     *
     * h2-вариант: id чанка — только слаг h2, а expected — h2/h3; попадание
     * засчитывается по совпадению секции-префикса (в обе стороны: expected
     * может быть и крупнее, и мельче найденного id). Для h3/para работает
     * точное совпадение.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $expected
     */
    private function firstRelevantRank(array $ids, array $expected): ?int
    {
        foreach ($ids as $i => $cid) {
            foreach ($expected as $exp) {
                if ($cid === $exp || str_ends_with($cid, '/'.$exp) || str_starts_with($exp, $cid.'/') || str_starts_with($cid, $exp.'/')) {
                    return $i + 1;
                }
            }
        }

        return null;
    }

    /**
     * Алгоритм faq:score-floor (FaqRagScoreFloor, H3766 B5 / R3) verbatim:
     * минимальный порог скора top-1, при котором точность ≥ требуемой при
     * покрытии ≥ минимального; там, где полосы скоров верных и неверных
     * пересекаются — честное «недостижимо» и лучший достижимый.
     *
     * @param  list<array{score: float, correct: bool}>  $rows
     * @return array{reached: bool, threshold: float, precision: float, coverage: float, base_top1: float}
     */
    private function bestThreshold(array $rows, float $wantPrecision, float $minCoverage): array
    {
        $candidates = array_values(array_unique(array_map(static fn (array $r): float => $r['score'], $rows)));
        sort($candidates);

        $total = count($rows);
        $baseTop1 = count(array_filter($rows, static fn (array $r): bool => $r['correct'])) / $total;
        $fallback = ['reached' => false, 'threshold' => 0.0, 'precision' => 0.0, 'coverage' => 0.0];

        foreach ($candidates as $threshold) {
            $kept = array_values(array_filter($rows, static fn (array $r): bool => $r['score'] >= $threshold));
            $coverage = count($kept) / $total;
            if ($coverage < $minCoverage) {
                break;
            }
            $precision = count(array_filter($kept, static fn (array $r): bool => $r['correct'])) / count($kept);

            if ($precision >= $wantPrecision) {
                return ['reached' => true, 'threshold' => $threshold, 'precision' => $precision, 'coverage' => $coverage, 'base_top1' => $baseTop1];
            }
            if ($precision > $fallback['precision']) {
                $fallback = ['reached' => false, 'threshold' => $threshold, 'precision' => $precision, 'coverage' => $coverage];
            }
        }

        $fallback['base_top1'] = $baseTop1;

        return $fallback;
    }

    /**
     * Knee = вариант с наименьшими байтами промпта @K2 среди НЕ-сатурированных
     * вариантов, чей top5 отстает от лучшего не более чем на допуск. Ничья —
     * по байтам @K1, затем по порядку VARIANT_ORDER.
     *
     * Сатурированный вариант (chunks < depth) не измеряет ранжирование —
     * top-K забирает весь корпус и hit-метрики тривиально 1.0 (случай
     * h2-merge на прод-корпусе: 3 чанка, top5 = 1.000, байты ×7.5). Из
     * knee-кандидатуры такие исключаются; если сатурированы все — fallback
     * на полный список.
     *
     * @param  list<array{name: string, saturated: bool, metrics: array{top5: float, prompt_bytes: array<int, float>}, ...}>  $variants
     * @param  list<int>  $promptKs
     * @return array{variant: string, rule: string, top5: float, best_top5: float}
     */
    private function pickKnee(array $variants, array $promptKs, float $tolerance): array
    {
        $kSmall = $promptKs[1] ?? $promptKs[0];
        $ranked = array_values(array_filter($variants, static fn (array $v): bool => empty($v['saturated'])));
        if ($ranked === []) {
            $ranked = $variants;
        }

        $bestTop5 = max(array_map(static fn (array $v): float => $v['metrics']['top5'], $ranked));

        $candidates = [];
        foreach ($ranked as $v) {
            if ($v['metrics']['top5'] >= $bestTop5 - $tolerance) {
                $candidates[] = [
                    'name' => $v['name'],
                    'top5' => $v['metrics']['top5'],
                    'bytes_small' => $v['metrics']['prompt_bytes'][$kSmall],
                    'bytes_full' => $v['metrics']['prompt_bytes'][$promptKs[0]],
                ];
            }
        }

        usort($candidates, static fn (array $a, array $b): int => [$a['bytes_small'], $a['bytes_full']] <=> [$b['bytes_small'], $b['bytes_full']]);
        $pick = $candidates[0];

        return [
            'variant' => $pick['name'],
            'rule' => sprintf(
                'lowest prompt_bytes @K=%d among non-saturated variants with top5 within %.0fpp of best (%.3f); variants with chunks < depth are saturated (top-N trivially 1.0) and excluded; tie-break bytes @K=%d',
                $kSmall,
                $tolerance * 100,
                $bestTop5,
                $promptKs[0],
            ),
            'top5' => $pick['top5'],
            'best_top5' => $bestTop5,
        ];
    }

    private function resolvePath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }

    private function relativeToBase(string $path): string
    {
        $base = base_path('/');
        if (str_starts_with($path, $base)) {
            return substr($path, strlen($base));
        }

        return $path;
    }
}
