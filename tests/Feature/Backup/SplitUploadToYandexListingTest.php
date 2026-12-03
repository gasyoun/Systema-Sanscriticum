<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Listeners\Backup\SplitUploadToYandex;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem as FlysystemFilesystem;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use Tests\TestCase;

/**
 * H3371/H3802: докатка неполных групп обязана узнавать размеры уже лежащих
 * частей из ОДНОГО shallow-листинга, а не отдельным size() (PROPFIND) на
 * каждую часть. Живёт отдельным файлом от SplitUploadToYandexTest ради
 * лимита размера файла; механика разбиения и ретеншна — там.
 */
class SplitUploadToYandexListingTest extends TestCase
{
    private const NAME = 'TestApp';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'backup.backup.name' => self::NAME,
            // H6306: off-site нога отказывает без пароля архива.
            'backup.backup.password' => 'test-backup-archive-password',
            'backup.backup.split_upload.disk' => 'yandex_disk',
            // 1 МиБ — мелкие части, чтобы тест гонял быстро.
            'backup.backup.split_upload.max_part_mb' => 1,
            // Свежепроцессная верификация в тестах выключена: subprocess не
            // видит Storage::fake.
            'backup.backup.split_upload.verify' => false,
        ]);
        Storage::fake('local');
        Storage::fake('yandex_disk');

        // Часы приколочены: фикстуры — календарные штампы (2026-08-22), а
        // ретеншн и бюджет докатки меряются от now().
        Carbon::setTestNow('2026-08-23 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * H3371/H3802: осмотр незавершённой группы — ОДИН shallow-листинг. Размеры
     * уже лежащих частей приходят из него же, поэтому ни одного отдельного
     * size() (PROPFIND'а) на часть быть не должно: именно эти запросы лагают
     * на WebDAV и сжигают бюджет часового прогона.
     */
    public function test_resume_takes_part_sizes_from_a_single_listing_without_size_calls_per_part(): void
    {
        $original = random_bytes(3 * 1024 * 1024 + 500);
        $stem = '2026-08-22-17-09-58';
        Storage::disk('local')->put(self::NAME."/{$stem}.zip", $original);

        $target = $this->countingTargetDisk();
        $target->put(self::NAME."/{$stem}.part-01-of-04.zip", substr($original, 0, 1024 * 1024));
        $target->put(self::NAME."/{$stem}.part-02-of-04.zip", substr($original, 1024 * 1024, 1024 * 1024));

        (new SplitUploadToYandex)->resumeOffsite();

        $this->assertSame(
            0,
            $target->sizeCalls,
            'Размеры лежащих частей обязаны браться из листинга — per-part size() запрещён.'
        );
        $this->assertSame(
            $original,
            $target->get(self::NAME."/{$stem}.part-01-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-02-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-03-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-04-of-04.zip"),
            'Докатка по размерам из листинга обязана собрать байт-в-байт исходный архив.'
        );
    }

    /**
     * Листинг без размеров (WebDAV вправе не прислать getcontentlength) — не
     * повод отказать группе: размер добирается отдельным size() на часть.
     */
    public function test_resume_falls_back_to_size_when_listing_has_no_size_metadata(): void
    {
        $original = random_bytes(3 * 1024 * 1024 + 500);
        $stem = '2026-08-22-17-09-58';
        Storage::disk('local')->put(self::NAME."/{$stem}.zip", $original);

        $target = $this->countingTargetDisk();
        $target->put(self::NAME."/{$stem}.part-01-of-04.zip", substr($original, 0, 1024 * 1024));
        $target->put(self::NAME."/{$stem}.part-02-of-04.zip", substr($original, 1024 * 1024, 1024 * 1024));
        $target->listing = $this->driverWithoutListedSizes();

        (new SplitUploadToYandex)->resumeOffsite();

        $this->assertSame(
            2,
            $target->sizeCalls,
            'Без размеров в листинге — ровно по одному size() на каждую уже лежащую часть.'
        );
        $this->assertSame(
            $original,
            $target->get(self::NAME."/{$stem}.part-01-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-02-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-03-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-04-of-04.zip"),
            'Фолбэк на size() обязан сохранить байт-в-байт докатку.'
        );
    }

    /**
     * Размер из листинга — не украшение: группа, чья лежащая часть не сходится
     * с раскладкой локального архива, по-прежнему отвергается (мусор от другой
     * конфигурации), причём решение выносится без единого size().
     */
    public function test_resume_refuses_group_when_listed_size_does_not_match_the_layout(): void
    {
        $original = random_bytes(3 * 1024 * 1024 + 500);
        $stem = '2026-08-22-17-09-58';
        Storage::disk('local')->put(self::NAME."/{$stem}.zip", $original);

        $target = $this->countingTargetDisk();
        // Часть заведомо не той длины: 1 байт вместо 1 МиБ.
        $target->put(self::NAME."/{$stem}.part-01-of-04.zip", 'x');

        Log::spy();

        (new SplitUploadToYandex)->resumeOffsite();

        $this->assertSame(
            0,
            $target->sizeCalls,
            'Отказ обязан выноситься по размеру из листинга, без отдельных size().'
        );
        $this->assertSame('x', $target->get(self::NAME."/{$stem}.part-01-of-04.zip"), 'Чужая часть не перезаписывается.');
        foreach ([2, 3, 4] as $index) {
            $this->assertFalse(
                $target->exists(self::NAME."/{$stem}.part-0{$index}-of-04.zip"),
                'Группа с несошедшимся размером не докатывается.'
            );
        }

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'не сходится с локальным архивом'))
            ->once();
    }

    /**
     * Обёртка над Storage::fake('yandex_disk'), считающая size(): по этому
     * счётчику видно, стоил ли осмотр группы N PROPFIND'ов или одного
     * листинга (H3371 — листинг дорог и лагает). Через ->listing можно
     * подменить драйвер, чей listContents не отдаёт размеры.
     */
    private function countingTargetDisk(): FilesystemAdapter
    {
        $fake = Storage::disk('yandex_disk');

        $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
        {
            public int $sizeCalls = 0;

            public ?FilesystemOperator $listing = null;

            public function getDriver()
            {
                return $this->listing ?? parent::getDriver();
            }

            public function size($path)
            {
                $this->sizeCalls++;

                return parent::size($path);
            }
        };

        Storage::set('yandex_disk', $disk);

        return $disk;
    }

    /**
     * Драйвер-обёртка с shallow-листингом БЕЗ размеров: WebDAV вправе не
     * прислать getcontentlength, и тогда пригоден только size() на часть.
     */
    private function driverWithoutListedSizes(): FilesystemOperator
    {
        $fake = Storage::disk('yandex_disk');

        return new class($fake->getDriver(), $fake->getAdapter()) extends FlysystemFilesystem
        {
            public function __construct(
                private readonly FilesystemOperator $inner,
                FlysystemAdapter $adapter,
            ) {
                parent::__construct($adapter);
            }

            public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
            {
                $items = [];
                foreach ($this->inner->listContents($location, $deep) as $item) {
                    $items[] = $item instanceof FileAttributes
                        ? new FileAttributes($item->path(), null, $item->visibility(), $item->lastModified())
                        : $item;
                }

                return new DirectoryListing($items);
            }
        };
    }
}
