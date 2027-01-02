<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Course;
use App\Models\Dictionary;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\SrsDeck;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * H9303 — read-budget probe for admin list pages.
 *
 * Measures ONE HTTP GET and returns SQL count, repeats per SQL template and the
 * volume of Eloquent model attributes hydrated from the database. It is a query
 * and model-volume measurement — NOT a speed benchmark and NOT HTTP traffic.
 *
 * Model volume = sum over every fired `eloquent.retrieved` event of
 * strlen(json_encode($model->getAttributes())). A model hydrated twice counts
 * twice (that is the point: redundant loading is visible).
 */
final class AdminQueryBudget
{
    /** Fixed synthetic payload for free-text columns, ~4.6 KB, identical for every row and size. */
    public const PAYLOAD = 'SYNTHETIC-H9303 ';

    public const PAYLOAD_REPEAT = 100;

    public const PAYLOAD_UNIT = 'Neque porro quisquam est qui dolorem ipsum quia dolor sit amet. ';

    /** Required `*_id` columns resolved to one shared parent row ("fixed relations"). */
    private const FIXED_FK = [
        'user_id' => 'userId',
        'submitted_by_user_id' => 'userId',
        'course_id' => 'courseId',
        'lesson_id' => 'lessonId',
        'schedule_id' => 'scheduleId',
        'dictionary_id' => 'dictionaryId',
        'deck_id' => 'deckId',
    ];

    /** @var array<string, int> */
    private static array $fixed = [];

    /** @var array<string, array<string, \stdClass>> */
    private static array $columns = [];

    public static function resetFixtures(): void
    {
        self::$fixed = [];
    }

    /**
     * @param  array|null  $log  optional out-param: the raw query log (query + bindings), for callers that inspect bindings
     * @return array{status:int, queries:int, selects:int, templates:int, max_repeat:int, top_templates:array<string,int>, models:int, model_distinct:int, model_bytes:int, model_bytes_by_class:array<string,array{int,int}>, rows:int}
     */
    public static function measure(callable $request, ?array &$log = null): array
    {
        $bag = ['instances' => 0, 'bytes' => 0, 'distinct' => [], 'by_class' => []];
        $listener = function (string $name, array $payload) use (&$bag): void {
            $model = $payload[0] ?? null;
            if (! $model instanceof Model) {
                return;
            }
            $json = (string) json_encode($model->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $class = $model::class;
            $bag['instances']++;
            $bag['bytes'] += strlen($json);
            $bag['by_class'][$class] ??= [0, 0];
            $bag['by_class'][$class][0]++;
            $bag['by_class'][$class][1] += strlen($json);
            $bag['distinct'][$class.':'.var_export($model->getKey(), true).':'.crc32($json)] = true;
        };
        Event::listen('eloquent.retrieved:*', $listener);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $log = [];
        try {
            $response = $request();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            self::forgetWildcardListener($listener);
        }

        $sql = array_map(static fn ($row): string => (string) (is_array($row) ? $row['query'] : $row->query), $log);
        $templates = [];
        foreach ($sql as $statement) {
            $templates[self::template($statement)] = ($templates[self::template($statement)] ?? 0) + 1;
        }
        arsort($templates);
        arsort($bag['by_class']);

        return [
            'status' => $response->getStatusCode(),
            'queries' => count($sql),
            'selects' => count(array_filter($sql, static fn (string $s): bool => str_starts_with(strtolower($s), 'select'))),
            'templates' => count($templates),
            'max_repeat' => $templates ? max($templates) : 0,
            'top_templates' => array_slice($templates, 0, 3, true),
            'models' => $bag['instances'],
            'model_distinct' => count($bag['distinct']),
            'model_bytes' => $bag['bytes'],
            'model_bytes_by_class' => array_slice($bag['by_class'], 0, 3, true),
            'rows' => substr_count((string) $response->getContent(), 'fi-ta-row'),
        ];
    }

    /**
     * SQL template: literals, numbers and IN(...) lists collapse to `?`, so one
     * template = one query shape regardless of how many bindings it carries.
     */
    public static function template(string $sql): string
    {
        $s = preg_replace('/\'(?:\'\'|[^\'])*\'/', '?', $sql) ?? $sql;
        $s = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $s) ?? $s;
        $s = preg_replace('/(\?\s*,\s*)+\?/', '?', $s) ?? $s;

        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /**
     * Insert N synthetic rows of the page's own model. Only columns that are
     * NOT NULL without a default get a value; everything else keeps its default.
     *
     * @param  array|callable(int): array  $overrides
     * @return int[] inserted ids
     */
    public static function seed(string $modelClass, int $n, array|callable $overrides = []): array
    {
        $columns = self::columns($modelClass);
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $row = [];
            foreach ($columns as $name => $column) {
                $required = (int) $column->notnull === 1 && $column->dflt_value === null && (int) $column->pk === 0;
                // An optional FK also points at the fixed parent: a NULL foreign key
                // never triggers a lazy load and would silently hide an N+1.
                $optionalFk = isset(self::FIXED_FK[$name]) && $column->dflt_value === null;
                if ($required || $optionalFk) {
                    $row[$name] = self::dummy($name, (string) $column->type, $i);
                }
            }
            if (isset($columns['created_at'])) {
                $row['created_at'] = '2026-12-20 12:00:00';
            }
            if (isset($columns['updated_at'])) {
                $row['updated_at'] = '2026-12-20 12:00:00';
            }
            $extra = is_callable($overrides) ? $overrides($i) : $overrides;
            $ids[] = (int) $modelClass::query()->insertGetId(array_merge($row, $extra));
        }

        return $ids;
    }

    public static function forgetSeeded(string $modelClass, array $ids): void
    {
        if ($ids !== []) {
            $modelClass::query()->whereKey($ids)->delete();
        }
    }

    /** @return array<string, \stdClass> column name => PRAGMA table_info row */
    private static function columns(string $modelClass): array
    {
        if (! isset(self::$columns[$modelClass])) {
            $table = (new $modelClass)->getTable();
            self::$columns[$modelClass] = collect(DB::select('PRAGMA table_info("'.$table.'")'))->keyBy('name')->all();
        }

        return self::$columns[$modelClass];
    }

    private static function dummy(string $name, string $type, int $i): mixed
    {
        if (isset(self::FIXED_FK[$name])) {
            return self::{self::FIXED_FK[$name]}();
        }
        if ($name === 'slug') {
            return "h9303-{$i}";
        }
        $labels = [
            'title', 'name', 'label', 'code', 'number', 'subject', 'intent', 'kind', 'mode', 'action', 'task',
            'category', 'type', 'audience', 'author_name', 'recipient_name', 'name_display', 'contact', 'translation',
        ];
        if (in_array($name, $labels, true)) {
            return "H9303 Sample {$i}";
        }
        if (str_starts_with($type, 'date')) {
            return '2026-12-20';
        }
        if (str_ends_with($name, '_id')) {
            return $i;
        }
        if (in_array(strtolower($type), ['integer', 'int', 'numeric', 'real', 'float', 'decimal', 'bigint'], true)) {
            return 100;
        }

        return self::PAYLOAD.str_repeat(self::PAYLOAD_UNIT, self::PAYLOAD_REPEAT);
    }

    private static function userId(): int
    {
        return self::$fixed['user'] ??= User::factory()->create()->id;
    }

    private static function courseId(): int
    {
        return self::$fixed['course'] ??= (int) Course::query()->insertGetId(['title' => 'H9303 Fixed Course', 'slug' => 'h9303-fixed-course']);
    }

    private static function lessonId(): int
    {
        return self::$fixed['lesson'] ??= (int) Lesson::query()->insertGetId([
            'course_id' => self::courseId(), 'title' => 'H9303 Fixed Lesson', 'lesson_date' => '2026-12-20',
        ]);
    }

    private static function scheduleId(): int
    {
        return self::$fixed['schedule'] ??= (int) Schedule::query()->insertGetId([
            'title' => 'H9303 Fixed Schedule', 'start' => '2026-12-20 12:00:00',
        ]);
    }

    private static function dictionaryId(): int
    {
        return self::$fixed['dictionary'] ??= (int) Dictionary::query()->insertGetId(['name' => 'H9303 Fixed Dictionary']);
    }

    private static function deckId(): int
    {
        return self::$fixed['deck'] ??= (int) SrsDeck::query()->insertGetId(['name' => 'H9303 Fixed Deck', 'note_type_id' => 1]);
    }

    /** Remove only our own wildcard listener; framework listeners stay in place. */
    private static function forgetWildcardListener(\Closure $listener): void
    {
        $dispatcher = Event::getFacadeRoot();
        $property = new \ReflectionProperty($dispatcher, 'wildcards');
        $property->setAccessible(true);
        $wildcards = (array) $property->getValue($dispatcher);
        $key = 'eloquent.retrieved:*';
        if (isset($wildcards[$key])) {
            $wildcards[$key] = array_values(array_filter(
                (array) $wildcards[$key],
                static fn ($registered): bool => $registered !== $listener,
            ));
            if ($wildcards[$key] === []) {
                unset($wildcards[$key]);
            }
            $property->setValue($dispatcher, $wildcards);
        }

        $cache = new \ReflectionProperty($dispatcher, 'wildcardsCache');
        $cache->setAccessible(true);
        $cached = array_filter(
            (array) $cache->getValue($dispatcher),
            static fn ($value, string $event): bool => ! str_starts_with($event, 'eloquent.retrieved'),
            ARRAY_FILTER_USE_BOTH,
        );
        $cache->setValue($dispatcher, $cached);
    }
}
