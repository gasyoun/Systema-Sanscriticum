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
            // H6556: контракт «ОДИН shallow-листинг» испытывается в in-process
            // режиме — subprocess не видит Storage::fake (fresh_list-механика
            // покрыта Process::fake в SplitUploadToYandexTest).
            'backup.backup.split_upload.fresh_list' => false,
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
            [[self::NAME, false]],
            $target->getDriver()->listContentsCalls,
            'Докатка обязана обойтись ОДНИМ shallow-листингом: путь и глубина — часть контракта.'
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

        $target = $this->countingTargetDisk(stripSizes: true);
        $target->put(self::NAME."/{$stem}.part-01-of-04.zip", substr($original, 0, 1024 * 1024));
        $target->put(self::NAME."/{$stem}.part-02-of-04.zip", substr($original, 1024 * 1024, 1024 * 1024));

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
     * Регрессия: PHP превращает числовую строку-ключ в int, поэтому имя
     * «1234567890» возвращалось из array_keys() числом и роняло строгий
     * SplitGroupMath::parseGroups() TypeError'ом — докатка молча откладывалась
     * целиком. Легитимная неполная группа обязана доехать, мусорное имя — не
     * помешать и остаться нетронутым.
     */
    public function test_resume_is_not_broken_by_an_all_digit_remote_filename(): void
    {
        $original = random_bytes(3 * 1024 * 1024 + 500);
        $stem = '2026-08-22-17-09-58';
        Storage::disk('local')->put(self::NAME."/{$stem}.zip", $original);

        $target = $this->countingTargetDisk();
        $target->put(self::NAME."/{$stem}.part-01-of-04.zip", substr($original, 0, 1024 * 1024));
        // Всё-цифровое имя: ключом массива оно стало бы int'ом.
        $target->put(self::NAME.'/1234567890', 'not-a-part');

        (new SplitUploadToYandex)->resumeOffsite();

        $this->assertSame(
            $original,
            $target->get(self::NAME."/{$stem}.part-01-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-02-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-03-of-04.zip")
                .$target->get(self::NAME."/{$stem}.part-04-of-04.zip"),
            'Числовое имя-мусор не должно срывать докатку легитимной группы.'
        );
        $this->assertSame('not-a-part', $target->get(self::NAME.'/1234567890'), 'Мусорный файл не трогается.');
        $this->assertSame(0, $target->sizeCalls, 'Размеры — из единственного листинга.');
        $this->assertSame(
            [[self::NAME, false]],
            $target->getDriver()->listContentsCalls,
            'Мусорное имя не должно провоцировать ни лишних листингов, ни глубокого обхода.'
        );
    }

    /**
     * Обёртка над Storage::fake('yandex_disk'): (а) spy-драйвер ставится
     * РЕАЛЬНЫМ driver'ом адаптера (а не подменой getDriver()), поэтому даже
     * обход через files()/allFiles() — они идут в $this->driver напрямую —
     * попадает в трассу; (б) size() считается, чтобы отличить один листинг от
     * пачки PROPFIND'ов (H3371). $stripSizes — WebDAV без getcontentlength.
     */
    private function countingTargetDisk(bool $stripSizes = false): FilesystemAdapter
    {
        $fake = Storage::disk('yandex_disk');
        $spy = $this->spyDriver($fake, $stripSizes);

        $disk = new class($spy, $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
        {
            public int $sizeCalls = 0;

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
     * Драйвер-обёртка над РЕАЛЬНЫМ fake-адаптером, записывающая каждый вызов
     * listContents($location, $deep): полная трасса (путь + глубина) — и есть
     * доказательство, что докатка делает ОДИН SHALLOW-листинг, а не пачку
     * повторов и не глубокий обход. $stripSizes имитирует WebDAV, не
     * приславший getcontentlength.
     *
     * @return FilesystemOperator объект также несёт public list<array{0: string, 1: bool}> $listContentsCalls
     */
    private function spyDriver(FilesystemAdapter $fake, bool $stripSizes = false): FilesystemOperator
    {
        return new class($fake->getDriver(), $fake->getAdapter(), $stripSizes) extends FlysystemFilesystem
        {
            /** @var list<array{0: string, 1: bool}> */
            public array $listContentsCalls = [];

            public function __construct(
                private readonly FilesystemOperator $inner,
                FlysystemAdapter $adapter,
                private readonly bool $stripSizes,
            ) {
                parent::__construct($adapter);
            }

            public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
            {
                $this->listContentsCalls[] = [$location, $deep];

                $items = [];
                foreach ($this->inner->listContents($location, $deep) as $item) {
                    $items[] = $this->stripSizes && $item instanceof FileAttributes
                        ? new FileAttributes($item->path(), null, $item->visibility(), $item->lastModified())
                        : $item;
                }

                return new DirectoryListing($items);
            }
        };
    }
}
