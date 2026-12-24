<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;

class GroupAttendanceMatrixAccessibilityTest extends TestCase
{
    private function renderMatrix(array $schedules, array $students, array $status): DOMXPath
    {
        $html = view('filament.group.attendance-matrix', [
            'group' => new Group(['name' => 'Синтетическая группа']),
            'data' => [
                'schedules' => collect($schedules),
                'students' => collect($students),
                'status' => $status,
            ],
        ])->render();

        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($dom);
    }

    public function test_matrix_associates_status_text_with_student_and_session_headers(): void
    {
        $schedules = [
            (new Schedule)->forceFill(['id' => 101, 'title' => 'Первое занятие', 'start' => '2026-10-25 14:00:00']),
            (new Schedule)->forceFill(['id' => 102, 'title' => 'Второе занятие', 'start' => '2026-10-26 14:00:00']),
            (new Schedule)->forceFill(['id' => 103, 'title' => 'Третье занятие', 'start' => '2026-10-27 14:00:00']),
        ];
        $students = [
            (new User)->forceFill(['id' => 10, 'name' => 'Тестовая Алиса']),
            (new User)->forceFill(['id' => 11, 'name' => 'Тестовый Борис']),
        ];

        $xpath = $this->renderMatrix($schedules, $students, [
            10 => [101 => 'present', 102 => 'clicked', 103 => 'absent'],
        ]);
        $tables = $xpath->query('//table');
        $this->assertCount(1, $tables);
        $table = $tables->item(0);

        $cells = $xpath->query('./tbody/tr[1]/*[self::td or self::th][position() > 1]', $table);
        $this->assertCount(3, $cells);
        foreach (['✓', '~', '—'] as $index => $mark) {
            $this->assertSame(
                $mark,
                $xpath->evaluate('normalize-space(string(./span[@aria-hidden="true"] | ./text()[normalize-space(.)]))', $cells->item($index)),
            );
        }

        $this->assertCount(1, $xpath->query('./caption[normalize-space(.)="Посещаемость занятий группы"]', $table));
        $this->assertCount(4, $xpath->query('./thead/tr/th[@scope="col"]', $table));
        $this->assertCount(1, $xpath->query('./thead/tr/th[@scope="col" and @title="Второе занятие" and normalize-space(.)="26.10"]', $table));
        $this->assertCount(1, $xpath->query('./tbody/tr[1]/th[@scope="row" and normalize-space(.)="Тестовая Алиса"]', $table));
        $this->assertCount(1, $xpath->query('./tbody/tr[2]/th[@scope="row" and normalize-space(.)="Тестовый Борис"]', $table));
        $this->assertCount(6, $xpath->query('./tbody/tr/td/span[@aria-hidden="true"]', $table));

        $labels = $xpath->query('./tbody/tr/td/span[@class="sr-only"]', $table);
        $this->assertSame(
            ['пришел (Zoom)', 'перешел по ссылке', 'не был', 'не был', 'не был', 'не был'],
            array_map(static fn ($label): string => trim($label->textContent), iterator_to_array($labels)),
        );
    }

    public function test_empty_matrix_has_only_its_empty_message(): void
    {
        $xpath = $this->renderMatrix([], [], []);

        $this->assertCount(0, $xpath->query('//table'));
        $this->assertCount(1, $xpath->query('//div[not(*) and normalize-space(.)="Нет занятий или студентов за период."]'));
    }
}
