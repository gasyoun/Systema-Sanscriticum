<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\GroupResource\Pages\ListGroups;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Group;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Filament CSV exports open in Excel. A student-chosen name that starts with
 * a formula prefix must leave the writer already neutralized.
 */
class FilamentExportFormulaGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('local');
    }

    /** @test */
    public function connected_bot_export_neutralizes_a_formula_shaped_student_name(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $student = User::factory()->create([
            'name' => '=1+1',
            'email' => 'plain-student@example.test',
            'phone' => '+79990001122',
            'telegram_id' => 424242,
            'is_admin' => false,
        ]);
        $group = Group::factory()->create(['name' => 'Группа экспорта']);
        $group->users()->attach($student->id);

        Livewire::actingAs($admin)
            ->test(ListUsers::class)
            ->callAction('exportConnectedBot', data: [
                'columnMap' => $this->columnMap([
                    'id' => 'ID',
                    'name' => 'Имя',
                    'email' => 'Email',
                    'phone' => 'Телефон',
                    'has_telegram' => 'Telegram',
                    'telegram_connected_at' => 'TG',
                    'has_vk' => 'VK',
                    'vk_connected_at' => 'VK date',
                    'groups' => 'Группы',
                ]),
            ])
            ->assertHasNoActionErrors();

        $csv = $this->exportedCsv();

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(',=1+1,', $csv);
        $this->assertStringContainsString("'+79990001122", $csv);
        $this->assertStringContainsString('plain-student@example.test', $csv);
    }

    /** @test */
    public function group_export_neutralizes_a_formula_shaped_student_name_in_the_member_list(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $student = User::factory()->create([
            'name' => '=1+1',
            'is_admin' => false,
        ]);
        $group = Group::factory()->create(['name' => 'Обычная группа']);
        $group->users()->attach($student->id);

        Livewire::actingAs($admin)
            ->test(ListGroups::class)
            ->callAction('export', data: [
                'columnMap' => $this->columnMap([
                    'id' => 'ID',
                    'name' => 'Название группы',
                    'users_count' => 'Кол-во учеников',
                    'users_list' => 'Ученики',
                    'created_at' => 'Создана',
                    'updated_at' => 'Обновлена',
                ]),
            ])
            ->assertHasNoActionErrors();

        $csv = $this->exportedCsv();

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(',=1+1', $csv);
        $this->assertStringContainsString('Обычная группа', $csv);
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, array{isEnabled: bool, label: string}>
     */
    private function columnMap(array $labels): array
    {
        $map = [];
        foreach ($labels as $column => $label) {
            $map[$column] = ['isEnabled' => true, 'label' => $label];
        }

        return $map;
    }

    private function exportedCsv(): string
    {
        $files = array_values(array_filter(
            Storage::disk('local')->allFiles('filament_exports'),
            fn (string $file): bool => str_ends_with($file, '.csv') && ! str_ends_with($file, 'headers.csv'),
        ));

        $this->assertNotEmpty($files, 'Filament export did not write a CSV');

        return (string) Storage::disk('local')->get($files[0]);
    }
}
