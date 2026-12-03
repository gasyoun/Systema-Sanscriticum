<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Recall\RecallPilotReport;
use Illuminate\Console\Command;

/**
 * H8792 — print the pilot's baseline report for one cohort course.
 *
 * Read-only and deliberately dumb: every number comes from
 * App\Services\Recall\RecallPilotReport, the same service the teacher review page
 * renders. A zero denominator prints «—», never a made-up 0%.
 *
 *     php artisan recall-pilot:report nala-reading
 */
class RecallPilotReportCommand extends Command
{
    protected $signature = 'recall-pilot:report
        {course : cohort_courses key, e.g. nala-reading}';

    protected $description = 'H8792: baseline (saving / return / recall in context) for the one-week recall pilot';

    public function handle(RecallPilotReport $report): int
    {
        $course = (string) $this->argument('course');
        $data = $report->forCourse($course);

        $this->info('Recall pilot — '.$course);

        $rows = [];
        foreach ($data['measures'] as $measure) {
            $rows[] = [
                $measure['label'],
                $measure['numerator'],
                $measure['denominator'],
                $measure['percent'] === null ? '—' : number_format($measure['percent'], 1, '.', ' ').'%',
            ];
        }

        $this->table(['Measure', 'Numerator', 'Denominator', 'Share'], $rows);

        $this->line('Prompts: '.$data['prompts']);
        $this->line('Answered: '.$data['answered']);
        $this->line('Scored: '.$data['scored']);
        $this->line('Unanswered due prompts: '.$data['unanswered']);
        $this->line('Generated: '.$data['generated_at']);

        return self::SUCCESS;
    }
}
