<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\GroupResource;
use App\Models\Group;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GroupVacationListLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_list_distinguishes_an_unknown_resume_date_from_no_vacation(): void
    {
        Http::preventStrayRequests();

        $states = [
            'Учебная группа Альфа' => [true, null, 'Дата выхода уточняется'],
            'Учебная группа Бета' => [true, '2027-01-21', '21.01.2027'],
            'Учебная группа Гамма' => [false, null, '—'],
        ];
        foreach ($states as $name => [$onVacation, $resumeDate]) {
            Group::factory()->create([
                'name' => $name,
                'is_on_vacation' => $onVacation,
                'vacation_resume_date' => $resumeDate,
            ]);
        }

        $response = $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(GroupResource::getUrl('index'))
            ->assertOk();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        foreach ($states as $name => [, , $expected]) {
            $column = sprintf(
                '//tr[td[contains(@class, "fi-table-cell-name") and normalize-space(.) = "%s"]]'
                .'/td[contains(@class, "fi-table-cell-vacation-resume-date")]',
                $name,
            );
            $this->assertSame(1, $xpath->query($column)->length, $name);
            $this->assertSame($expected, $xpath->evaluate("normalize-space(string($column))"), $name);
        }
    }
}
