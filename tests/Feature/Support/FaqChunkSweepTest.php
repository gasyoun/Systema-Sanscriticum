<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use Tests\TestCase;

/**
 * H8957 — фичевый гейт faq:chunk-sweep.
 *
 * Замеряет на МИНИ-корпусе (2 × ##, 4 × ###) с мини-фикстурой (4 graded
 * + 1 refusal): структурные инварианты вариантов (h2-merge схлопывается
 * в 2 чанка; para-дробит длинный раздел с повторами chunk_id), метрики в
 * допустимых диапазонах, knee назван, temp-файлы убраны.
 *
 * Ранжирование — тот же Bm25FaqRetriever, его качество гейтится отдельно
 * (FaqRagEvalTest); здесь гейтится только механика свипа.
 */
class FaqChunkSweepTest extends TestCase
{
    public function test_chunk_sweep_runs_and_measures_all_variants(): void
    {
        $dir = storage_path('framework/faq-chunk-sweep-test');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $corpusPath = $dir.'/corpus.md';
        $fixturePath = $dir.'/fixture.json';
        $outPath = $dir.'/sweep.json';

        // Длинные абзацы < 400 символов, чтобы para-400 гарантированно
        // упаковывал пакет в ≤ 400 символов (жадная упаковка не режет абзац).
        $mat = [];
        for ($i = 0; $i < 6; $i++) {
            $mat[] = str_repeat('Материалы курса — конспекты и записи уроков блока '.($i + 1).' доступны в личном кабинете после оплаты. ', 4);
        }
        $tariff = str_repeat('Оплата курса возможна блоками или целиком. Тариф включает уроки и поддержку куратора. ', 10);
        $refund = str_repeat('Возврат оформляется по письму в поддержку; курс ставится на паузу. ', 6);
        $support = str_repeat('Если не работает вход, пишет техподдержка: проверьте доступ и пароль. ', 5);

        file_put_contents($corpusPath, <<<MD
        # FAQ

        <!-- export marker -->

        ## Политика и поддержка

        ### Тарифы и оплата

        {$tariff}

        ### Возврат и пауза

        {$refund}

        ## Материалы и доступ

        ### Техподдержка и вход

        {$support}

        ### Материалы курса

        {$mat[0]}

        {$mat[1]}

        {$mat[2]}

        {$mat[3]}

        {$mat[4]}

        {$mat[5]}
        MD);

        $fixture = [
            'items' => [
                ['id' => 't1', 'category' => 'D', 'question' => 'Как оплатить курс: тариф блоками?', 'expected_chunk_ids' => ['политика-и-поддержка/тарифы-и-оплата'], 'source' => 'synthetic'],
                ['id' => 't2', 'category' => 'D', 'question' => 'Как оформить возврат и паузу курса?', 'expected_chunk_ids' => ['политика-и-поддержка/возврат-и-пауза'], 'source' => 'synthetic'],
                ['id' => 't3', 'category' => 'F', 'question' => 'Где найти материалы курса, конспекты и записи уроков?', 'expected_chunk_ids' => ['материалы-и-доступ/материалы-курса'], 'source' => 'synthetic'],
                ['id' => 't4', 'category' => 'A', 'question' => 'Не работает вход, техподдержка и доступ?', 'expected_chunk_ids' => ['материалы-и-доступ/техподдержка-и-вход'], 'source' => 'synthetic'],
                ['id' => 'r1', 'category' => 'F', 'question' => 'Какая завтра погода на Марсе?', 'expected_chunk_ids' => [], 'must_refuse' => true, 'source' => 'synthetic'],
            ],
        ];
        file_put_contents($fixturePath, json_encode($fixture, JSON_UNESCAPED_UNICODE));

        try {
            $this->artisan('faq:chunk-sweep', [
                '--fixture' => $fixturePath,
                '--corpus' => $corpusPath,
                '--depth' => '20',
                '--out' => $outPath,
            ])->assertExitCode(0);

            $this->assertFileExists($outPath);
            /** @var array<string, mixed> $report */
            $report = json_decode((string) file_get_contents($outPath), true, 512, JSON_THROW_ON_ERROR);

            $variants = $report['variants'];
            $byName = [];
            foreach ($variants as $v) {
                $byName[$v['name']] = $v;
            }
            foreach (['h3', 'h2-merge', 'para-400', 'para-800', 'para-1600'] as $name) {
                $this->assertArrayHasKey($name, $byName, "variant {$name} missing");
            }

            // Знаменатель: 4 graded, refusal-карточка r1 исключена.
            $this->assertSame(5, $report['fixture']['items']);
            $this->assertSame(4, $report['fixture']['graded']);
            $this->assertSame(1, $report['fixture']['refusal']);

            // h3: по чанку на ###-раздел.
            $this->assertSame(4, $byName['h3']['chunks']);
            // h2-merge: ### выброшены → по чанку на ##-раздел (негативный класс H8957).
            $this->assertSame(2, $byName['h2-merge']['chunks']);
            // para-400: длинный раздел «Материалы курса» дробится на пакеты,
            // чанков больше, чем разделов (same-section дубликаты в выдаче).
            $this->assertGreaterThan(4, $byName['para-400']['chunks']);

            foreach ($byName as $name => $v) {
                $m = $v['metrics'];
                $this->assertSame(4, $m['graded'], "graded denominator wrong for {$name}");
                foreach (['top1', 'top3', 'top5', 'recall5', 'mrr'] as $metric) {
                    $this->assertGreaterThanOrEqual(0.0, $m[$metric], "{$name}: {$metric} below 0");
                    $this->assertLessThanOrEqual(1.0, $m[$metric], "{$name}: {$metric} above 1");
                }
                // Floors считаются для обеих категорий запроса --floor-categories.
                foreach (['D', 'F'] as $category) {
                    $this->assertArrayHasKey($category, $m['floors'], "{$name}: floor {$category} missing");
                }
                // Синтетический корпус (< depth=20 чанков) сатурирован целиком —
                // все варианты обязаны нести флаг, knee уходит в fallback.
                $this->assertArrayHasKey('saturated', $v, "{$name}: saturation flag missing");
                $this->assertTrue($v['saturated'], "{$name}: chunks < depth must be flagged saturated");
            }

            // Негативный класс — ИЗМЕРЕН, не предполагается: h2-merge не может
            // превзойти h3 по top1 на синтетике (3 гигантских → здесь 2 чанка).
            $this->assertLessThanOrEqual(
                $byName['h3']['metrics']['top1'],
                $byName['h2-merge']['metrics']['top1'],
            );

            // Цена промпта: K=6 поверх гигантских h3-чанков дороже, чем шесть
            // пакетов para-400 (каждый пакет ≤ 400 символов по построению).
            $this->assertGreaterThan(
                $byName['para-400']['metrics']['prompt_bytes'][6],
                $byName['h3']['metrics']['prompt_bytes'][6],
            );

            // knee назван и указывает на вариант из лестницы.
            $this->assertArrayHasKey('knee', $report);
            $this->assertContains($report['knee']['variant'], array_keys($byName));

            // Temp-файлы вариантов убраны после прогона (--keep не передан).
            $leftovers = glob(storage_path('framework/faq-sweep').'/*.md') ?: [];
            $this->assertSame([], $leftovers, 'temp variant files must be cleaned up');
        } finally {
            @unlink($corpusPath);
            @unlink($fixturePath);
            @unlink($outPath);
            @rmdir($dir);
        }
    }
}
