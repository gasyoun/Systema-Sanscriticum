<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Lesson;
use Illuminate\Support\Str;

/**
 * Сводка покрытия уроков материалами для дашборда суперадмина.
 * «Есть материалы» = видео ИЛИ вложения ИЛИ транскрипт (см. Lesson::scopeWithCoreMaterials).
 * ДЗ и флешкарты считаются отдельно и в покрытие не входят.
 */
final class LessonMaterialsReport
{
    /** @return array{total:int,withMaterials:int,percent:int,video:int,attachments:int,transcript:int,homework:int,flashcards:int} */
    public static function overall(): array
    {
        $query = Lesson::query()->toBase()->selectRaw('COUNT(*) AS total');
        $grammar = $query->getGrammar();

        // Compile the existing scope conditions so list filters and these counts stay in sync.
        foreach ([
            'with_materials' => 'withCoreMaterials',
            'video' => 'withVideo',
            'attachments' => 'withAttachments',
            'transcript' => 'withTranscript',
            'homework' => 'withHomework',
            'flashcards' => 'withFlashcards',
        ] as $alias => $scope) {
            $scoped = Lesson::query()->{$scope}()->getQuery();
            $condition = Str::after($grammar->compileWheres($scoped), 'where ') ?: '1 = 1';
            $query->selectRaw("COUNT(CASE WHEN {$condition} THEN 1 END) AS ".$grammar->wrap($alias), $scoped->getRawBindings()['where']);
        }

        $counts = $query->first();
        $total = (int) $counts->total;
        $withMaterials = (int) $counts->with_materials;

        return [
            'total' => $total,
            'withMaterials' => $withMaterials,
            'percent' => $total > 0 ? (int) round($withMaterials / $total * 100) : 0,
            'video' => (int) $counts->video,
            'attachments' => (int) $counts->attachments,
            'transcript' => (int) $counts->transcript,
            'homework' => (int) $counts->homework,
            'flashcards' => (int) $counts->flashcards,
        ];
    }
}
