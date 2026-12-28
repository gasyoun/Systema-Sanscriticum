<?php

declare(strict_types=1);

namespace App\Listeners\Backup;

use App\Support\Backup\DeferredYandexUpload;
use App\Support\Backup\OffsiteArchiveEncryptionGate;
use App\Support\Backup\SplitGroupMath;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use RuntimeException;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\BackupWasSuccessful;
use Throwable;

/**
 * Off-site нога бэкапа: Yandex Disk режет один WebDAV-PUT больше ~1 ГБ по
 * HTTP 413, поэтому полный архив туда напрямую не попадал НИКОГДА (на диске
 * жили только обрезки по 11 МиБ). Здесь архив с local делится на части,
 * влезающие в лимит, и льётся по частям на диск split_upload.disk.
 *
 * Имена частей: `<Y-m-d-H-i-s>.part-NN-of-NN.zip` — расширение .zip оставлено,
 * чтобы spatie BackupCollection (а значит guards/backup-fresh и backup:monitor)
 * считал части полноценными архивами: свежесть меряется по новейшей части.
 *
 * Части льются В ОБРАТНОМ порядке (от последней к первой): последняя часть
 * может быть короче лимита, а guards проверяют размер именно новейшего файла —
 * реверс гарантирует, что новейшей окажется гарантированно полная часть.
 *
 * КАЖДЫЙ PUT верифицируется свежим процессом (backup:verify-yandex-part):
 * сабра держит один curl-хендл на процесс и после PUT с телом врёт/падает на
 * обратных запросах, а Яндекс изредка отвечал 2xx ничего не сохранив (прод
 * 22–23-08-2026). Часть, не подтверждённая после ретрая, не валит группу —
 * см. абзац про H3371 ниже; недостающие части добивает докатка.
 *
 * H3371 (прод 23-08-2026): Яндекс WebDAV отвечает на PROPFIND с ЗАДЕРЖКОЙ
 * до часов — часть part-38-of-39 дважды «не найдена» сразу после PUT и
 * обнаружилась позже ровно в ожидаемом размере. Поэтому проверка части
 * после PUT идёт окном проб VERIFY_PROBE_DELAYS, а не одним мгновенным
 * вопросом; часть, не видимая после всего окна, помечается ожидающей —
 * прерывать из-за неё группу бессмысленно (повторный PUT тех же байт
 * репликацию не ускоряет), недостающие части добивает
 * backup:resume-yandex-parts / следующий прогон.
 *
 * H3802 (прод 31-08-2026): именно потому, что H3371 сам называет лаг «до
 * часов», а не минут, длинные паузы окна почти никогда не успевают —
 * задержки после первой пробы стабильно сгорали впустую (≈2/3 бюджета
 * TimeoutStartSec каждого часового прогона), группа из 115 частей грузилась
 * ~2 части/час вместо возможных ~4+ и юнит гарантированно ловил systemd
 * kill каждый час. Настоящая повторная проверка живёт не здесь, а в
 * resumePendingGroups(): она листит off-site ЗАНОВО на следующем прогоне,
 * так что часть, ставшая видимой позже, никогда не перезаливается вторым
 * разом — окно проб сокращено до одной мгновенной пробы (ловит честные
 * пропажи 2xx-без-сохранения), а докатка лага консистентности отдана
 * следующему часовому листингу, где она и так уже происходила бесплатно.
 *
 * ДОКАТКА: прогон начинается с добора незавершённых групп прошлых запусков
 * (обрыв связи посреди группы, лаг консистентности) — при условии, что
 * локальный архив ствола ещё жив и раскладка частей не изменилась с момента
 * обрыва (иначе группа считается мусором и доживает до retention-чистки,
 * как и прежде). Свежесть off-site при этом меряется только ПОЛНЫМИ
 * группами — см. ShellSystemInspector и SplitGroupMath.
 *
 * Листинг off-site — ОДИН shallow-запрос: он же отдаёт размеры уже лежащих
 * частей, поэтому сверка раскладки не спрашивает size() на каждую часть
 * (PROPFIND на WebDAV дорог и лагает — H3371/H3802). Отдельный size()
 * остаётся только там, где размер в листинге отсутствует или непригоден
 * (0/null).
 *
 * H6556 (прод 12-10-2026): докатку стал блокировать не Яндекс, а флапающий
 * sabre-листинг приложения (backup:list OK 17:03/18:22 UTC, stall
 * 19:00–19:20; raw curl PROPFIND 207 x3 стабильно в тот же час). Листинг
 * off-site в докатке (resumePendingGroups — общий код докатки и выгрузки)
 * идёт СВЕЖИМ subprocess'ом backup:list-yandex-parts (по образцу
 * backup:verify-yandex-part): один короткий процесс — один свежий
 * curl-хендл — один Depth-1 PROPFIND; сабра в докатке остаются только
 * записи (PUT/удаление частей).
 *
 * По умолчанию после выгрузки удаляются группы старше keep_parts_days.
 * При defer_upload слушатель только записывает заявку на local. Часовая
 * докатка в этом режиме не удаляет файлы на WebDAV и не запускает ротацию.
 *
 * Восстановление: собрать одну полную группу по числовым индексам, не по
 * алфавиту (part-100 иначе предшествует part-11). Проверка и сборка:
 * ops/backup/ARCHIVE_ENCRYPTION_H6306_RUNBOOK_2026-10.md.
 *
 * Любой сбой здесь НЕ должен портить уже успешный local-бэкап: логируем и
 * выходим — за свежестью off-site следят guards независимо.
 */
class SplitUploadToYandex
{
    /** Секунды на один свежепроцессный PROPFIND части. */
    private const VERIFY_TIMEOUT_SECONDS = 120;

    /**
     * Секунды на свежепроцессный листинг off-site докатки (один Depth-1
     * PROPFIND по каталогу с сотнями частей). Зависание дольше этого — уже
     * не «медленный Яндекс», а стоп-сигнал: докатка откладывается, а не
     * висит (негативный контроль H6556 — кривые креды/мёртвая сеть обязаны
     * выйти, а не зависнуть).
     */
    private const LISTING_TIMEOUT_SECONDS = 300;

    /**
     * Худший случай одной части: PUT под CURLOPT_TIMEOUT=300
     * (AppServiceProvider::boot() — единственное место, где этот потолок задан)
     * плюс свежепроцессный verify. Столько времени докатка обязана иметь В
     * ЗАПАСЕ, прежде чем начинать следующую часть: начатая часть, которой не
     * хватило бюджета, не докатывается, а убивается systemd'ом посреди PUT и
     * красит юнит в failed (issue #2411).
     */
    private const PART_SLOT_SECONDS = 300 + self::VERIFY_TIMEOUT_SECONDS;

    /**
     * Проба сразу после PUT: Яндекс WebDAV отвечает листингом с задержкой ДО
     * ЧАСОВ (H3371) — паузы в секундах/минутах статистически не успевают
     * догнать этот лаг и только сжигают бюджет TimeoutStartSec часового
     * прогона (H3802: ≈2/3 времени на доказанно-бесполезное ожидание,
     * из-за чего 115-частная группа грузилась ~2 части/час вместо ~4+).
     * Одна мгновенная проба ловит честные пропажи (Яндекс 2xx без записи);
     * докатку лага консистентности берёт на себя resumePendingGroups() на
     * СЛЕДУЮЩЕМ часовом прогоне — она и так листит off-site заново.
     */
    private const VERIFY_PROBE_DELAYS = [0];

    /** @var bool Гейт верификации (тесты выключают — subprocess не видит fake-диски). */
    private bool $verifyEnabled = true;

    /** @var bool Гейт свежепроцессного листинга докатки (тесты выключают — subprocess не видит fake-диски). */
    private bool $freshListEnabled = true;

    /** @var int|null Сколько групп после resumePendingGroups() остались неполными (H3410, для громкой строки исхода). */
    private ?int $incompleteGroupsRemaining = null;

    /** @var Carbon|null Момент, после которого докатка не начинает новых частей (#2411). null — бюджет выключен. */
    private ?Carbon $resumeDeadline = null;

    /** @var bool Прогон остановлен исчерпанным бюджетом — значит осмотрены не все группы (#2411). */
    private bool $resumeBudgetExhausted = false;

    public function handle(BackupWasSuccessful $event): void
    {
        // Источник — успешная копия на local; другие диски игнорируем.
        if ($event->diskName !== 'local') {
            return;
        }

        $targetDiskName = (string) config('backup.backup.split_upload.disk');
        $maxPartMb = (int) config('backup.backup.split_upload.max_part_mb', 700);
        $keepDays = (int) config('backup.backup.split_upload.keep_parts_days', 16);
        $this->verifyEnabled = (bool) config('backup.backup.split_upload.verify', true);
        $this->freshListEnabled = (bool) config('backup.backup.split_upload.fresh_list', true);

        if ($targetDiskName === '' || $targetDiskName === 'local' || $maxPartMb < 1) {
            return;
        }

        // H6306: префлайт шифрования ДО первой части — незашифрованный
        // архив off-site не уезжает ВООБЩЕ (раньше части молча лились
        // открытым zip). local-копия не страдает; свежесть off-site
        // честно краснеет в guards, а не врёт зелёным.
        if (! OffsiteArchiveEncryptionGate::passwordConfigured()) {
            Log::error('split-upload: ОТКАЗ — '.OffsiteArchiveEncryptionGate::refusalReason());

            return;
        }

        try {
            if (config('backup.backup.split_upload.defer_upload')) {
                DeferredYandexUpload::record($event->backupName, $targetDiskName, $maxPartMb * 1024 * 1024);

                return;
            }

            $this->upload(
                (string) config('backup.backup.name', ''),
                Storage::disk('local'),
                Storage::disk($targetDiskName),
                $maxPartMb * 1024 * 1024,
                $keepDays,
                $targetDiskName,
            );
        } catch (Throwable $e) {
            Log::error('split-upload: выгрузка частей не удалась, local-копия в безопасности', [
                'disk' => $targetDiskName,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Часовой systema-yandex-resume.timer: докатка и отложенный старт.
     */
    public function resumeOffsite(): void
    {
        $targetDiskName = (string) config('backup.backup.split_upload.disk');
        if ($targetDiskName === '' || $targetDiskName === 'local') {
            return;
        }

        $name = (string) config('backup.backup.name', '');
        if ($name === '') {
            return;
        }

        // H6306: докатка возит те же байты, что и основной прогон —
        // без пароля она столь же запрещена, как и выгрузка целиком.
        if (! OffsiteArchiveEncryptionGate::passwordConfigured()) {
            Log::error('split-upload: докатка ОТКАЗАНА — '.OffsiteArchiveEncryptionGate::refusalReason());

            return;
        }

        $this->freshListEnabled = (bool) config('backup.backup.split_upload.fresh_list', true);

        // H3410 (24-08-2026): резервный демаскер завершения — резервный, потому
        // что try/finally ниже уже покрывает штатный путь. Нужен на случай, если
        // PHP умрёт мимо finally (SIGKILL от timeout-обёртки/OOM): без этого
        // «докатка тихо не запустилась вовсе» неотличима от «докатка идёт», и
        // тревога о зависшей группе никогда не прозвучит. Флаг снимается САМ
        // register_shutdown_function'ом, штатный finally его лишь помечает.
        $completed = false;
        register_shutdown_function(function () use (&$completed): void {
            if (! $completed) {
                Log::error('split-upload: докатка завершилась НЕ штатно (процесс убит/упал до finally) — следующий запуск обязан добить недостающее');
            }
        });

        $this->incompleteGroupsRemaining = null;
        $this->resumeBudgetExhausted = false;
        // #2411: дедлайн ставится ОТ НАЧАЛА прогона, а не от первой части —
        // bootstrap, листинг off-site и сверка раскладки тоже расходуют бюджет
        // systemd-юнита, и не учесть их значило бы снова обещать больше, чем
        // осталось. now() (а не microtime) — чтобы тест двигал часы
        // Carbon::setTestNow вместо реального сна.
        $budgetSeconds = (int) config('backup.backup.split_upload.resume_budget_seconds', 0);
        $this->resumeDeadline = $budgetSeconds > 0 ? Carbon::now()->addSeconds($budgetSeconds) : null;

        $lock = null;
        try {
            $source = BackupDestination::create('local', $name);
            if (! $source->isReachable()) {
                Log::error('split-upload: локальный диск недоступен, докатка невозможна');

                return;
            }

            $local = Storage::disk('local');
            $partBytes = (int) config('backup.backup.split_upload.max_part_mb', 700) * 1024 * 1024;
            $deferUpload = (bool) config('backup.backup.split_upload.defer_upload');
            if ($deferUpload) {
                $dir = trim($name, '/');
                if ($dir === '' || ! is_dir($local->path($dir))) {
                    return;
                }
                $lock = DeferredYandexUpload::lock($local, $dir);
            } else {
                $newest = $source->backups()->newest();
                if ($newest === null || ! $newest->exists()) {
                    return;
                }
                $dir = ltrim((string) pathinfo($newest->path(), PATHINFO_DIRNAME), '/');
            }

            $this->resumePendingGroups(
                $local,
                Storage::disk($targetDiskName),
                $dir === '.' ? '' : $dir,
                '',
                $partBytes,
                $targetDiskName,
                $deferUpload,
            );
        } catch (Throwable $e) {
            $this->incompleteGroupsRemaining = null;
            Log::error('split-upload: докатка не удалась, local-копия в безопасности', [
                'disk' => $targetDiskName,
                'exception' => $e->getMessage(),
            ]);
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
            // Громкая строка ИСХОДА, а не только «начал»: тихий DONE неотличим
            // от «упал до первой строки». remaining=0 — норма (молчание было бы
            // нормой и раньше); remaining>0 — честно кричит, что группа осталась
            // неполной ПОСЛЕ прогона, а не только что кто-то её докатывал.
            $remaining = $this->incompleteGroupsRemaining ?? 0;
            if ($this->resumeBudgetExhausted) {
                // Сводка обязана остаться честной: по бюджету прогон вышел из
                // цикла групп досрочно, поэтому «остаются неполными N» — это
                // НИЖНЯЯ оценка, а не полный список.
                Log::error("split-upload: докатка остановлена бюджетом прогона, не меньше {$remaining} групп(ы) остаются неполными — следующий часовой прогон продолжит с этого места");
            } elseif ($this->incompleteGroupsRemaining === null) {
                Log::warning('split-upload: докатка отложена, полнота групп не проверена', ['disk' => $targetDiskName]);
            } elseif ($remaining > 0) {
                Log::error("split-upload: докатка завершена, но {$remaining} групп(а) остаются неполными — следующий запуск повторит попытку");
            } else {
                Log::info('split-upload: докатка завершена, неполных групп не осталось');
            }
            $this->resumeDeadline = null;
            $completed = true;
        }
    }

    private function upload(
        string $name,
        Filesystem $sourceDisk,
        Filesystem $target,
        int $maxPartBytes,
        int $keepDays,
        string $targetDiskName,
    ): void {
        if ($name === '') {
            return;
        }

        $source = BackupDestination::create('local', $name);
        if (! $source->isReachable()) {
            Log::error('split-upload: локальный диск недоступен, части не льём');

            return;
        }

        $newest = $source->backups()->newest();
        if ($newest === null || ! $newest->exists()) {
            Log::warning('split-upload: на local нет ни одного архива — львать нечего');

            return;
        }

        $sourcePath = $newest->path();
        $dir = ltrim((string) pathinfo($sourcePath, PATHINFO_DIRNAME), '/');
        $dir = $dir === '.' ? '' : $dir;
        $size = (int) $newest->sizeInBytes();
        $stem = (string) preg_replace('/\.zip$/', '', basename($sourcePath));

        $totalParts = (int) max(1, (int) ceil($size / $maxPartBytes));
        $plan = $totalParts === 1
            ? [['path' => $this->join($dir, basename($sourcePath)), 'offset' => 0, 'length' => $size]]
            : $this->planParts($dir, $stem, $totalParts, $maxPartBytes, $size);

        // H3371: сначала добиваем незавершённые группы прошлых прогонов,
        // потом льём свою — свежий off-site важнее нового ствола.
        $this->resumePendingGroups($sourceDisk, $target, $dir, $stem, $maxPartBytes, $targetDiskName);

        // Идемпотентность повторного запуска: группа уже уехала целиком — выходим.
        if ($this->groupAlreadyUploaded($target, $plan)) {
            return;
        }

        // Реверс: последняя часть может быть короткой, а guards смотрят на
        // размер новейшего файла — пусть новейшей будет гарантированно полная.
        foreach (array_reverse($plan) as $part) {
            // Мёртвый ствол TCP рвётся low-speed таймаутом (AppServiceProvider);
            // одна попытка — одно соединение, вторая открывает свежее.
            foreach ([1, 2] as $attempt) {
                try {
                    $this->uploadPart($sourceDisk, $target, $sourcePath, $part);
                    break;
                } catch (Throwable $e) {
                    if ($attempt === 2) {
                        // Одна непоехавшая часть не отменяет остальные: больше
                        // частей на диске — ближе к полной группе. Незакрытая
                        // группа честно краснеет в guards (свежесть меряется
                        // только полными группами) и добивается докаткой.
                        Log::error("split-upload: часть {$part['path']} не уехала после ретрая", [
                            'exception' => $e->getMessage(),
                        ]);
                    } else {
                        Log::warning("split-upload: часть {$part['path']} не доехала, ретраю", [
                            'exception' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // Чистка идёт ПОСЛЕ PUT'ов: отравленный хендл может уронить листинг —
        // это не провал выгрузки, недочищенное подберёт следующий запуск.
        try {
            $this->pruneOldGroups($target, $dir, $stem, $keepDays);
        } catch (Throwable $e) {
            Log::warning('split-upload: ретеншн-чистка не прошла, отложено на следующий запуск', [
                'exception' => $e->getMessage(),
            ]);
        }

        Log::info('split-upload: off-site обновлён', [
            'disk' => $targetDiskName,
            'archive' => basename($sourcePath),
            'parts' => count($plan),
            'bytes' => $size,
        ]);
    }

    /**
     * План частей: [ ['path' => ..., 'offset' => int, 'length' => int], ... ].
     *
     * @return list<array{path: string, offset: int, length: int}>
     */
    private function planParts(string $dir, string $stem, int $totalParts, int $maxPartBytes, int $size): array
    {
        $plan = [];
        $offset = 0;

        for ($i = 1; $i <= $totalParts; $i++) {
            $length = (int) min($maxPartBytes, $size - $offset);
            $plan[] = [
                'path' => sprintf('%s.part-%02d-of-%02d.zip', $this->join($dir, $stem), $i, $totalParts),
                'offset' => $offset,
                'length' => $length,
            ];
            $offset += $length;
        }

        return $plan;
    }

    /**
     * @param  list<array{path: string, offset: int, length: int}>  $plan
     */
    private function groupAlreadyUploaded(Filesystem $target, array $plan): bool
    {
        foreach ($plan as $part) {
            try {
                if (! $target->exists($part['path']) || (int) $target->size($part['path']) !== $part['length']) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{path: string, offset: int, length: int}  $part
     */
    private function uploadPart(Filesystem $sourceDisk, Filesystem $target, string $sourcePath, array $part, ?DeferredYandexUpload $archive = null): void
    {
        $in = $sourceDisk->readStream($sourcePath);
        if ($in === null) {
            throw new RuntimeException("split-upload: не удалось открыть поток {$sourcePath}");
        }

        try {
            if (fseek($in, $part['offset']) !== 0) {
                throw new RuntimeException('Не удалось перейти к началу части');
            }
            $chunk = fopen('php://temp', 'r+b');
            if ($chunk === false) {
                throw new RuntimeException('split-upload: php://temp недоступен');
            }

            try {
                if (stream_copy_to_stream($in, $chunk, $part['length']) !== $part['length']) {
                    throw new RuntimeException("split-upload: недочитан кусок для {$part['path']}");
                }
                rewind($chunk);

                // Check the open descriptor after reading, before any bytes leave local.
                if ($archive !== null && ! $archive->matches($in)) {
                    throw new RuntimeException('Локальный ZIP изменился во время докатки');
                }
                if ($archive === null) {
                    $target->delete($part['path']);
                }
                // H3410: длительность + байты/сек ИМЕННО PUT'а (не всего
                // uploadPart — чтение local и удаление старой части сюда не
                // входят). Раньше единственным симптомом стагнации было
                // отсутствие следующей строки лога через N минут; теперь сама
                // строка называет число.
                $putStartedAt = microtime(true);
                $written = $target->writeStream($part['path'], $chunk);
                if ($archive !== null && ! $written) {
                    throw new RuntimeException('Не удалось сохранить часть на внешнем диске');
                }
                $putSeconds = microtime(true) - $putStartedAt;
                $bytesPerSec = $putSeconds > 0 ? (int) round($part['length'] / $putSeconds) : $part['length'];
                Log::info("split-upload: PUT {$part['path']} завершён", [
                    'bytes' => $part['length'],
                    'seconds' => round($putSeconds, 1),
                    'bytes_per_sec' => $bytesPerSec,
                ]);
            } finally {
                fclose($chunk);
            }

            // ВЕРИМ HTTP-статусу, но не верим на слово сохранению: у sabre один
            // персистентный curl-хендл на процесс — обратные запросы после PUT
            // с телом ненадёжны («necessary data rewind»), а Яндекс изредка
            // отвечал 2xx вообще ничего не сохранив (прод 22-08/23-08: три
            // «успеха» за 9–12 минут на 2 ГБ, части 404). Факт существования и
            // размер меряет ОТДЕЛЬНЫЙ короткий процесс.
            if ($this->verifyEnabled && ! $this->verifyPartRemotely($part)) {
                // Лаг консистентности или честная потеря PUT — снаружи не
                // отличить. Часть остаётся ожидающей: группу не рвём, докатка
                // добьёт; guards посчитают группу незакрытой, пока она не полна.
                Log::warning("split-upload: часть {$part['path']} не видна после PUT и окна проб — ожидающая, добьёт backup:resume-yandex-parts");
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * Свежепроцессная проверка части (backup:verify-yandex-part) окном проб:
     * первая проба сразу после PUT, дальше паузы VERIFY_PROBE_DELAYS дают
     * лагу листинга Яндекса догнать. false = часть не видна/не сошлась
     * размером после всего окна.
     */
    private function verifyPartRemotely(array $part): bool
    {
        foreach (self::VERIFY_PROBE_DELAYS as $delay) {
            if ($delay > 0) {
                sleep($delay);
            }

            if ($this->verifyPartOnce($part)) {
                return true;
            }
        }

        return false;
    }

    private function verifyPartOnce(array $part): bool
    {
        $artisan = defined('ARTISAN_BINARY') && is_file(ARTISAN_BINARY)
            ? ARTISAN_BINARY
            : base_path('artisan');

        try {
            $result = Process::timeout(self::VERIFY_TIMEOUT_SECONDS)->run([
                PHP_BINARY,
                $artisan,
                'backup:verify-yandex-part',
                $part['path'],
                '--size='.(string) $part['length'],
            ]);
        } catch (Throwable) {
            // Таймаут пробы — не ответ: следующая проба окна повторит вопрос.
            return false;
        }

        return $result->successful();
    }

    /**
     * Добор незавершённых групп прошлых прогонов в каталоге $dir.
     *
     * Группа докатывается только если (а) локальный архив ствола ещё жив,
     * (б) раскладка частей по ТЕКУЩЕМУ max_part_mb совпадает с удалённой
     * группой по числу частей и размерам уже лежащих кусков. Иначе группу
     * не трогаем. Старт с нуля разрешен только для заявки на проверенный ZIP.
     */
    private function resumePendingGroups(
        Filesystem $sourceDisk,
        Filesystem $target,
        string $dir,
        string $currentStem,
        int $maxPartBytes,
        string $targetDiskName = '',
        bool $deferUpload = false,
    ): void {
        if ($maxPartBytes < 1) {
            return;
        }

        // H6556: листинг off-site — свежим subprocess'ом (свежий curl-хендл):
        // флап персистентного sabre-хендла ронял докатку целиком. Вместе с
        // именами приходит размер каждой части (один Depth-1 PROPFIND), так
        // что сверка раскладки ниже тоже не ходит в sabre. Гейт выключен —
        // in-process shallow-листинг, как до H6556 (listOffsite()).
        //
        // Ключи — basename, но НЕ всегда строки: PHP превращает числовое имя
        // ('1234567890') в int-ключ, отсюда int|string и strval() перед
        // строгим parseGroups().
        /** @var array<int|string, int|null> $listed */
        $listed = $this->listOffsite($target, $dir, $targetDiskName, $deferUpload);

        if ($listed === null) {
            // Строку листинга уже выкрикнул listOffsite(): fresh-путь — со
            // stderr'ом subprocess'а, in-process — с исключением.
            return;
        }

        // files() отдавала пути отсортированными (sortByPath) — разбор групп
        // обязан идти в том же порядке, что и прежде.
        ksort($listed, SORT_STRING);

        // PHP превращает числовые имена файлов в int-ключи массива: имя из
        // одних цифр (чужой мусор на диске) иначе уронило бы строгий
        // SplitGroupMath::parseGroups() TypeError'ом — и докатка отложилась.
        $basenames = array_map('strval', array_keys($listed));

        $groups = SplitGroupMath::parseGroups($basenames);
        // Validate the local ZIP after the potentially slow remote listing.
        $pending = $deferUpload ? DeferredYandexUpload::pending($sourceDisk, $dir, $targetDiskName, $maxPartBytes) : [];
        $this->incompleteGroupsRemaining = 0;
        foreach ($pending as $stem => $archive) {
            $total = (int) ceil(($archive?->size() ?? 0) / $maxPartBytes);
            $whole = array_key_exists($stem.'.zip', $listed);
            if ($total === 0 || ($whole && $total !== 1) || ($total === 1 && isset($groups[$stem]))) {
                unset($groups[$stem]);
                $this->incompleteGroupsRemaining++;
                Log::error("split-upload: заявка {$stem} не совпадает с архивом или раскладкой");

                continue;
            }
            $groups[$stem] ??= ['total' => $total, 'indices' => $whole ? [1 => true] : []];
        }

        foreach ($groups as $stem => $group) {
            $deferred = isset($pending[$stem]);
            if ($stem === $currentStem || (! $deferred && SplitGroupMath::isComplete($group))) {
                continue;
            }

            $localZipPath = $this->join($dir, $stem.'.zip');
            if ($deferred) {
                // Не снимаем заявку по одному PUT или по числу файлов: только
                // полный последующий листинг и совпадение всех размеров.
                $this->incompleteGroupsRemaining++;
            }
            if (! $sourceDisk->exists($localZipPath)) {
                continue;
            }

            // Existing partial groups need no receipt, but must also be encrypted in opt-in mode.
            $archive = $pending[$stem] ?? null;
            if ($deferUpload && ! $deferred) {
                $archive = DeferredYandexUpload::inspect($sourceDisk->path($localZipPath));
                if ($archive === null) {
                    Log::error("split-upload: не подтверждено шифрование ZIP {$stem}");
                    $this->incompleteGroupsRemaining++;

                    continue;
                }
            }
            $size = $archive?->size() ?? (int) $sourceDisk->size($localZipPath);
            if ($size < 1) {
                continue;
            }

            $totalParts = (int) max(1, (int) ceil($size / $maxPartBytes));
            if ($totalParts !== $group['total']) {
                Log::info("split-upload: группа {$stem} лежит в другой раскладке, пропускаю");

                continue;
            }

            $plan = $deferred && $totalParts === 1
                ? [['path' => $localZipPath, 'offset' => 0, 'length' => $size]]
                : $this->planParts($dir, $stem, $totalParts, $maxPartBytes, $size);

            // Уже лежащие куски обязаны совпасть с раскладкой байт-в-байт по
            // размеру: иначе это мусор от другой конфигурации, не докатываем.
            // Размер берётся из того же листинга (H6556: в fresh-режиме — из
            // ответа свежего subprocess'а); отдельный size() — только когда
            // метаданных в нём нет или они непригодны (null/0).
            $consistent = true;
            foreach (array_keys($group['indices']) as $index) {
                $placed = $plan[$index - 1] ?? null;
                if ($placed === null) {
                    $consistent = false;

                    break;
                }

                if ($deferUpload && ! array_key_exists(basename($placed['path']), $listed)) {
                    $consistent = false;

                    break;
                }
                $remoteSize = $listed[basename($placed['path'])] ?? null;
                if (! is_int($remoteSize) || $remoteSize < 1) {
                    $remoteSize = (int) $target->size($placed['path']);
                }

                if ($remoteSize !== $placed['length']) {
                    $consistent = false;

                    break;
                }
            }

            if (! $consistent) {
                Log::warning("split-upload: группа {$stem} не сходится с локальным архивом, пропускаю");

                continue;
            }

            if ($deferred && SplitGroupMath::isComplete($group)) {
                $archive->confirm($sourceDisk, $localZipPath, $targetDiskName, $maxPartBytes);
                $this->incompleteGroupsRemaining--;

                continue;
            }

            Log::info("split-upload: докатываю незавершённую группу {$stem}");
            $waiting = $deferred ? DeferredYandexUpload::waiting($sourceDisk, $localZipPath) : [];
            $missing = [];
            for ($i = 1; $i <= $totalParts; $i++) {
                if (! isset($group['indices'][$i]) && ! isset($waiting[$i])) {
                    $missing[] = $i;
                }
            }

            $stillMissing = 0;
            $queue = array_reverse($missing);
            foreach ($queue as $position => $index) {
                // #2411: бюджет проверяется ПЕРЕД частью, а не после. Часть,
                // начатая без запаса на худший случай (PART_SLOT_SECONDS),
                // доедет ровно до SIGTERM'а systemd — недокатанная часть плюс
                // юнит в failed вместо честного «не успели, продолжим через час».
                if (! $this->hasBudgetForPart()) {
                    $postponed = count($queue) - $position;
                    $stillMissing += $postponed;
                    $this->resumeBudgetExhausted = true;
                    Log::warning("split-upload: бюджет прогона исчерпан на группе {$stem} — {$postponed} част(ей) отложены до следующего часового прогона");

                    break;
                }

                $part = $plan[$index - 1];
                try {
                    $this->uploadPart($sourceDisk, $target, $localZipPath, $part, $archive);
                    if ($deferred) {
                        DeferredYandexUpload::sent($sourceDisk, $localZipPath, $waiting, $index);
                    }
                } catch (Throwable $e) {
                    $stillMissing++;
                    Log::error("split-upload: докатка части {$part['path']} не удалась", [
                        'exception' => $e->getMessage(),
                    ]);
                }
            }

            // H3410: строка исхода честная, а не оптимистичная — раньше здесь
            // всегда стояло «долита до полной», даже если часть(и) выше упала
            // в catch и осталась недостающей. Именно по этой строке
            // resumeOffsite() считает remaining для громкой финальной сводки.
            if ($stillMissing > 0) {
                if (! $deferred) {
                    $this->incompleteGroupsRemaining++;
                }
                Log::warning("split-upload: группа {$stem} осталась неполной — {$stillMissing} част(ей) не доехали, следующий прогон повторит попытку");
            } elseif ($deferred) {
                Log::info("split-upload: группа {$stem} ожидает подтверждения следующим листингом");
            } else {
                Log::info("split-upload: группа {$stem} долита до полной");
            }

            // Бюджет кончился на этой группе — следующая тем более не
            // поместится: листинг прогона уже сделан, но на каждую её часть
            // придутся PUT'ы, а без пригодного размера в листинге — ещё и
            // отдельные size(), и всё это уже за пределами бюджета. Выходим;
            // остаток осмотрит следующий прогон.
            if ($this->resumeBudgetExhausted) {
                break;
            }
        }
    }

    /**
     * Листинг off-site каталога для докатки: карта basename => размер.
     *
     * H6556 (прод 12-10-2026): по умолчанию — свежий subprocess
     * (backup:list-yandex-parts, по образцу backup:verify-yandex-part):
     * один короткий процесс — один свежий curl-хендл — один Depth-1
     * PROPFIND. null = листинг не удался в пределах таймаута (кривые
     * креды/мёртвая сеть — негативный контроль обязан выйти, а не зависнуть).
     * Гейт fresh_list выключен (тесты: subprocess не видит Storage::fake) —
     * листим in-process, как до H6556.
     *
     * @return array<int|string, int|null>|null
     */
    private function listOffsite(Filesystem $target, string $dir, string $targetDiskName, bool $strict): ?array
    {
        if (! $this->freshListEnabled || $targetDiskName === '') {
            try {
                /** @var array<int|string, int|null> $listed */
                $listed = [];
                foreach ($target->getDriver()->listContents($dir, false) as $item) {
                    if (! $item instanceof FileAttributes) {
                        continue;
                    }

                    $filename = basename($item->path());
                    if ($filename === '') {
                        continue;
                    }

                    $listed[$filename] = $item->fileSize();
                }
            } catch (Throwable $e) {
                Log::warning('split-upload: листинг off-site не удался, докатка отложена', [
                    'exception' => $e->getMessage(),
                ]);

                return null;
            }

            return $listed;
        }

        $artisan = defined('ARTISAN_BINARY') && is_file(ARTISAN_BINARY)
            ? ARTISAN_BINARY
            : base_path('artisan');

        try {
            $startedAt = microtime(true);
            $result = Process::timeout(self::LISTING_TIMEOUT_SECONDS)->run([
                PHP_BINARY,
                $artisan,
                'backup:list-yandex-parts',
                $dir,
                '--disk='.$targetDiskName,
            ]);
        } catch (Throwable $e) {
            // Таймаут пробы — не ответ: докатка откладывается громко, а не висит.
            Log::warning('split-upload: свежепроцессный листинг off-site не удался, докатка отложена', [
                'disk' => $targetDiskName,
                'dir' => $dir,
                'reason' => 'timeout',
                'exception' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $result->successful()) {
            Log::warning('split-upload: свежепроцессный листинг off-site не удался, докатка отложена', [
                'disk' => $targetDiskName,
                'dir' => $dir,
                'stderr' => mb_substr(trim($result->errorOutput()), 0, 300),
            ]);

            return null;
        }

        /** @var array<int|string, int> $map */
        $map = [];
        foreach (preg_split('/\r?\n/', trim($result->output())) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            [$name, $size] = array_pad(explode("\t", $line, 2), 2, null);
            // A malformed listing must not look like permission to start from zero.
            if ($strict && ($name === '' || $size === null || ! ctype_digit($size) || isset($map[$name]))) {
                Log::warning('split-upload: непригодный ответ листинга, докатка отложена');

                return null;
            }
            if ($size === null) {
                continue;
            }
            $map[$name] = (int) $size;
        }

        Log::info('split-upload: листинг off-site свежим процессом', [
            'disk' => $targetDiskName,
            'dir' => $dir,
            'files' => count($map),
            'seconds' => round(microtime(true) - $startedAt, 1),
        ]);

        return $map;
    }

    /**
     * Есть ли у прогона запас на ЕЩЁ ОДНУ часть в худшем случае (#2411).
     * Бюджет выключен (`resume_budget_seconds=0`) — поведение до #2411:
     * докатка льёт, пока её не убьют.
     */
    private function hasBudgetForPart(): bool
    {
        if ($this->resumeDeadline === null) {
            return true;
        }

        return Carbon::now()->addSeconds(self::PART_SLOT_SECONDS)->lessThanOrEqualTo($this->resumeDeadline);
    }

    /**
     * Группы старше keep_days удаляются целиком — включая легаси-обрезки
     * полноразмерных имён: их паттерн совпадает с групповой маской.
     */
    private function pruneOldGroups(Filesystem $target, string $dir, string $currentStem, int $keepDays): void
    {
        if ($keepDays <= 0) {
            return;
        }

        $cutoff = Carbon::now()->subDays($keepDays)->startOfDay();

        $groups = [];
        foreach ($target->files($dir) as $file) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2})\.(?:part-\d+-of-\d+\.)?zip$/', basename($file), $m) !== 1) {
                continue;
            }
            $groups[$m[1]][] = $file;
        }

        foreach ($groups as $stem => $groupFiles) {
            if ($stem === $currentStem) {
                continue;
            }
            try {
                $date = Carbon::createFromFormat('Y-m-d-H-i-s', $stem);
            } catch (InvalidFormatException) {
                continue;
            }
            if ($date === null || $date->gte($cutoff)) {
                continue;
            }
            foreach ($groupFiles as $file) {
                try {
                    $target->delete($file);
                } catch (Throwable $e) {
                    Log::warning("split-upload: не удалось удалить устаревшую часть {$file}", [
                        'exception' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function join(string $dir, string $filename): string
    {
        return $dir === '' ? $filename : $dir.'/'.$filename;
    }
}
