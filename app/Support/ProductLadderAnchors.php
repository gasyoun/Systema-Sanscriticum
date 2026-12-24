<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Course;
use App\Models\Tariff;
use App\Services\Membership\PrivateArchiveEligibility;

/**
 * Якоря «лесенки продуктов» (H323/H387) — единственная точка правды для всех
 * страниц, включающих shop.partials.ladder («С чего начать», конец статьи,
 * хаб «Материалы») и лесенку цен витрины (H1293,
 * shop.partials.price-ladder-narrative). Цены «от N ₽» честно считаются из
 * активных тарифов видимых курсов; отсутствующая цена = null (партиал её
 * просто не показывает). Никогда не хардкодить эти числа в шаблонах/контроллерах.
 */
class ProductLadderAnchors
{
    /**
     * @return array{freeUrl: string, minRecordedPrice: mixed, minBlockPrice: mixed, minLiveBlockPrice: mixed, minLiveFullPrice: mixed, catalogUrl: string, freePreviewCourse: ?Course}
     */
    public static function resolve(): array
    {
        $catalogUrl = route('shop.index');

        // All three public price anchors share the same active, visible course scope.
        // The whole-block minimum excludes halves; recorded and live-full keep their existing predicates.
        $visibleCourses = PrivateArchiveEligibility::scopePublic(Course::query()->where('is_visible', true))
            ->select(['id', 'format']);
        // Extend the same scope for the live catalog benchmark, which only
        // describes courses with their own card in /online/format/live.
        $visibleCourses->addSelect('recording_of_course_id');
        $prices = Tariff::query()
            ->where('tariffs.is_active', true)
            ->joinSub($visibleCourses, 'visible_courses', fn ($join) => $join->on('tariffs.course_id', '=', 'visible_courses.id'))
            ->selectRaw('MIN(CASE WHEN tariffs.type = ? AND tariffs.block_half IS NULL THEN tariffs.price END) AS min_block_price', ['block'])
            ->selectRaw(
                'MIN(CASE WHEN visible_courses.format = ? AND visible_courses.recording_of_course_id IS NULL AND tariffs.type = ? AND tariffs.block_half IS NULL THEN tariffs.price END) AS min_live_block_price',
                ['live', 'block'],
            )
            ->selectRaw('MIN(CASE WHEN visible_courses.format = ? THEN tariffs.price END) AS min_recorded_price', ['recorded'])
            ->selectRaw('MIN(CASE WHEN visible_courses.format = ? AND tariffs.type = ? THEN tariffs.price END) AS min_live_full_price', ['live', 'full'])
            ->toBase()
            ->first();
        $minBlockPrice = $prices?->min_block_price;
        $minLiveBlockPrice = $prices?->min_live_block_price;
        $minRecordedPrice = $prices?->min_recorded_price;
        $minLiveFullPrice = $prices?->min_live_full_price;

        // Бесплатная ступень: публичный пример курса, иначе открытое занятие для новичков.
        $freePreviewCourse = PrivateArchiveEligibility::scopePublic(Course::query())
            ->where('is_visible', true)
            ->whereHas('previewLesson')
            ->orderBy('id')
            ->first();

        $freeUrl = $freePreviewCourse
            ? route('shop.course.preview', $freePreviewCourse->slug)
            : route('beginner-pilot.show');

        return compact('freeUrl', 'minRecordedPrice', 'minBlockPrice', 'minLiveBlockPrice', 'minLiveFullPrice', 'catalogUrl', 'freePreviewCourse');
    }
}
