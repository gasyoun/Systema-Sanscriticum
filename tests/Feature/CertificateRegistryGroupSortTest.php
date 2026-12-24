<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CertificateRegistryGroupSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_sort_uses_displayed_names_for_missing_snapshots(): void
    {
        $course = Course::factory()->create(['title' => 'Synthetic registry course']);
        $groupA = Group::create(['name' => 'A synthetic group', 'status' => 'archived']);
        $groupB = Group::create(['name' => 'B synthetic group', 'status' => 'archived']);

        $makeRow = static function (
            string $profileName,
            ?string $snapshotName,
            ?int $groupId,
            string $number
        ) use ($course): int {
            $user = User::factory()->create(['name' => $profileName]);

            // Direct test-database fixture only, no certificate issuance,
            // model callbacks, PDF/JPEG generation, or verify requests.
            return (int) DB::table('certificates')->insertGetId([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'group_id' => $groupId,
                'student_name' => $snapshotName,
                'course_title' => $course->title,
                'number' => $number,
                'issued_at' => '2026-01-01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };

        $zeta = $makeRow('Zeta fixture', '', $groupA->id, 'FIXTURE-GROUP-Z');
        $alpha = $makeRow('Ignored fixture profile', 'Alpha fixture', $groupA->id, 'FIXTURE-GROUP-A');
        $beta = $makeRow('Beta fixture', null, $groupA->id, 'FIXTURE-GROUP-B');
        $other = $makeRow('Other fixture', 'Other fixture', $groupB->id, 'FIXTURE-GROUP-O');
        $ungrouped = $makeRow('Ungrouped fixture', 'Ungrouped fixture', null, 'FIXTURE-GROUP-U');

        $response = $this->get('/sertifikat?sort=group')->assertOk();
        $certificates = $response->viewData('certificates')->getCollection();

        $this->assertSame([$alpha, $beta, $zeta, $other, $ungrouped], $certificates->pluck('id')->all());
        $this->assertSame(
            ['Alpha fixture', 'Beta fixture', 'Zeta fixture', 'Other fixture', 'Ungrouped fixture'],
            $certificates->map(fn ($certificate) => $certificate->displayStudentName())->all(),
        );
        $response->assertSeeInOrder([
            'Alpha fixture',
            'Beta fixture',
            'Zeta fixture',
            'Other fixture',
            'Ungrouped fixture',
        ])->assertDontSee('Ignored fixture profile');
    }
}
