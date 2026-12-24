<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use App\Models\CertificateMilestone;
use App\Models\Course;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * H3914: отчёт «невыданные дипломы/сертификаты» (категория F, «кому какие
 * дипломы не выданы») — только чтение, ни certificates, ни users не пишутся.
 *
 * Строка отчёта = (студент × веха × итерация), для которой документ ДОЛЖЕН был
 * быть выдан, но его нет: веха активна и автовыдаваема, триггер уже созрел
 * (блок закончился / занятия состоялись), студент проходит фильтр права
 * {@see MilestoneCertificateIssuer::eligibleUsers()} (активный состав группы,
 * оплата блоков, баллы «Санки», ручной итоговый сертификат), а строки
 * certificates с ключом (user_id, certificate_milestone_id, occurrence) ещё
 * нет — тот же ключ идемпотентности, что у {@see MilestoneCertificateIssuer}.
 *
 * Два НАМЕРЕННЫХ отличия от логики автовыдачи:
 *  - lookback-окно (certificate_auto_issue_lookback_days) игнорируется:
 *    куратору нужна полная картина «кому не выдано», а не только последние
 *    14 дней. Окно существует, чтобы включение тумблера не осыпало документами
 *    давно закончившиеся потоки; у отчёта такой риск отсутствует — он ничего
 *    не выдаёт;
 *  - глобальный тумблер certificate_auto_issue_enabled не проверяется: даже
 *    при выключенной автоматике документ числится положенным — выдача руками
 *    через веху/карточку курса остаётся зоной куратора.
 *
 * Пары вычисляются в PHP (логика права из Issuer) и передаются в SQL как
 * табличный набор. Поиск, сортировки и экспорт Filament работают поверх
 * Eloquent-запроса, без ограничения числа строк до фильтрации.
 */
class UnissuedCertificatesReport
{
    /**
     * Вычисленные строки отчёта. Ключ уникальности — «user:milestone:occurrence»:
     * студент, активный в двух группах одного курса, не должен дублироваться.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function tuples(): Collection
    {
        $issuer = app(MilestoneCertificateIssuer::class);
        $today = today();

        $seen = [];
        $rows = collect();

        foreach ($issuer->dueTargets($today, ignoreLookback: true) as $target) {
            $milestone = $target->milestone;
            $users = $issuer->eligibleUsers($milestone, $target->group, $target->occurrence);

            if ($users->isEmpty()) {
                continue;
            }

            $issuedUserIds = Certificate::query()
                ->where('certificate_milestone_id', $milestone->id)
                ->where('occurrence', $target->occurrence)
                ->whereIn('user_id', $users->pluck('id')->all())
                ->pluck('user_id')
                ->flip();

            $triggerDate = $this->triggerDate($issuer, $target, $today);
            $groupName = $target->group?->name;
            $groupId = $target->group?->id;

            foreach ($users as $user) {
                if ($issuedUserIds->has($user->id)) {
                    continue;
                }

                $key = $user->id.':'.$milestone->id.':'.$target->occurrence;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $rows->push([
                    'user_id' => (int) $user->id,
                    'milestone_id' => (int) $milestone->id,
                    'occurrence' => $target->occurrence,
                    'course_id' => (int) $milestone->course_id,
                    'document_type' => (string) $milestone->document_type,
                    'milestone_title' => (string) $milestone->title,
                    'group_id' => $groupId,
                    'group_name' => $groupName,
                    'trigger_date' => $triggerDate?->toDateString(),
                ]);
            }
        }

        return $rows;
    }

    /**
     * Eloquent-запрос строк отчёта: users, обогащённые колонками пары
     * d.* (milestone_id, occurrence, course_id, document_type,
     * milestone_title, group_id, group_name, trigger_date). Имён этих колонок
     * в выбранных полях users нет — коллизий не возникает.
     *
     * @param  Collection<int, array<string, mixed>>|null  $tuples
     */
    public function query(?Collection $tuples = null): Builder
    {
        $tuples ??= $this->tuples();

        [$sql, $bindings] = $this->tuplesSql($tuples);
        $sub = DB::query()->fromRaw('('.$sql.') AS d', $bindings);

        return User::query()
            ->joinSub($sub, 'd', 'd.user_id', '=', 'users.id')
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'users.phone',
                'users.telegram_id',
                'users.vk_id',
                'd.milestone_id',
                'd.occurrence',
                'd.course_id',
                'd.document_type',
                'd.milestone_title',
                'd.group_id',
                'd.group_name',
                'd.trigger_date',
            ])
            ->addSelect(['course_title' => Course::query()->select('title')->whereColumn('courses.id', 'd.course_id')]);
    }

    /**
     * Названия курсов строк отчёта — для фильтра Filament.
     *
     * @param  Collection<int, array<string, mixed>>|null  $tuples
     * @return array<int, string>
     */
    public function courseTitles(?Collection $tuples = null): array
    {
        $courseIds = ($tuples ?? $this->tuples())->pluck('course_id')->unique()->values()->all();

        if ($courseIds === []) {
            return [];
        }

        return Course::query()->whereIn('id', $courseIds)->pluck('title', 'id')->all();
    }

    /**
     * Дата созревания триггера: у block-вех — конец end_block, у lesson-триггеров —
     * lesson_date последнего занятия окна итерации.
     */
    private function triggerDate(
        MilestoneCertificateIssuer $issuer,
        MilestoneIssueTarget $target,
        CarbonInterface $today,
    ): ?CarbonInterface {
        if ($target->milestone->trigger_type === CertificateMilestone::TRIGGER_BLOCK) {
            return $target->milestone->endBlock()?->ends_at;
        }

        if ($target->group === null) {
            return null;
        }

        return $issuer->readyOccurrences($target->milestone, $target->group, $today)[$target->occurrence] ?? null;
    }

    /** @param Collection<int, array<string, mixed>> $tuples */
    private function tuplesSql(Collection $tuples): array
    {
        if ($tuples->isEmpty()) {
            // Preserve the report's filterable aliases even when there are no rows.
            return [<<<'SQL'
                SELECT NULL AS user_id, NULL AS milestone_id, NULL AS occurrence,
                    NULL AS course_id, NULL AS document_type, NULL AS milestone_title,
                    NULL AS group_id, NULL AS group_name, NULL AS trigger_date
                WHERE 1 = 0
                SQL, []];
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        // Omit null-valued keys: a missing path is SQL NULL, including on MySQL
        // versions that reject JSON null in JSON_TABLE.
        $json = fn (): string => json_encode(
            $tuples->map(fn (array $row): array => array_filter($row, fn ($value): bool => $value !== null))->values()->all(),
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        if ($driver === 'sqlite') {
            return [<<<'SQL'
                SELECT
                    CAST(json_extract(value, '$.user_id') AS INTEGER) AS user_id,
                    CAST(json_extract(value, '$.milestone_id') AS INTEGER) AS milestone_id,
                    CAST(json_extract(value, '$.occurrence') AS INTEGER) AS occurrence,
                    CAST(json_extract(value, '$.course_id') AS INTEGER) AS course_id,
                    CAST(json_extract(value, '$.document_type') AS TEXT) AS document_type,
                    CAST(json_extract(value, '$.milestone_title') AS TEXT) AS milestone_title,
                    CAST(json_extract(value, '$.group_id') AS INTEGER) AS group_id,
                    CAST(json_extract(value, '$.group_name') AS TEXT) AS group_name,
                    CAST(json_extract(value, '$.trigger_date') AS TEXT) AS trigger_date
                FROM json_each(?)
                SQL, [$json()]];
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $version = $connection->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
            $mariaDb = stripos($version, 'MariaDB') !== false;
            $version = preg_replace('/^5\.5\.5-/', '', $version);
            if (version_compare($version, $mariaDb ? '10.6.1' : '8.0.4', '>=')) {
                return [<<<'SQL'
                    SELECT report_rows.* FROM JSON_TABLE(?, '$[*]' COLUMNS (
                        user_id BIGINT PATH '$.user_id',
                        milestone_id BIGINT PATH '$.milestone_id',
                        occurrence INTEGER PATH '$.occurrence',
                        course_id BIGINT PATH '$.course_id',
                        document_type VARCHAR(255) PATH '$.document_type',
                        milestone_title VARCHAR(255) PATH '$.milestone_title',
                        group_id BIGINT PATH '$.group_id',
                        group_name VARCHAR(255) PATH '$.group_name',
                        trigger_date DATE PATH '$.trigger_date'
                    )) AS report_rows
                    SQL, [$json()]];
            }
        }

        return $this->buildTuplesInlineSql($tuples);
    }

    /**
     * Инлайн-SQL вычисленных пар — та же техника literal-SELECT'ов, что
     * DebtorsReport::buildReferenceInlineSql(): работает одинаково на sqlite
     * (тесты) и MySQL. Используется только при отсутствии JSON_TABLE.
     *
     * @param  Collection<int, array<string, mixed>>  $tuples
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildTuplesInlineSql(Collection $tuples): array
    {
        $parts = [];
        $bindings = [];
        $first = true;

        foreach ($tuples as $t) {
            $parts[] = $first
                ? 'SELECT ? AS user_id, ? AS milestone_id, ? AS occurrence, ? AS course_id, ? AS document_type, ? AS milestone_title, ? AS group_id, ? AS group_name, ? AS trigger_date'
                : 'SELECT ?, ?, ?, ?, ?, ?, ?, ?, ?';

            array_push(
                $bindings,
                (int) $t['user_id'],
                (int) $t['milestone_id'],
                (int) $t['occurrence'],
                (int) $t['course_id'],
                (string) $t['document_type'],
                (string) $t['milestone_title'],
                $t['group_id'],
                $t['group_name'],
                $t['trigger_date'],
            );

            $first = false;
        }

        return [implode(' UNION ALL ', $parts), $bindings];
    }
}
