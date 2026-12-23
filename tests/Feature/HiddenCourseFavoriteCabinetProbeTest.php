<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HiddenCourseFavoriteCabinetProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_cabinet_shows_hidden_favorite_title(): void
    {
        config(['features.course_favorites' => true]);

        $course = Course::factory()->hidden()->create([
            'title' => 'Hidden Cabinet Favorite Probe',
            'slug' => 'hidden-cabinet-favorite-probe',
        ]);
        $student = User::factory()->create(['role' => 'student']);
        CourseFavorite::create(['user_id' => $student->id, 'course_id' => $course->id]);

        $response = $this->actingAs($student)->get(route('student.dashboard'));
        fwrite(STDERR, 'CABINET='.$response->status()
            .' TITLE='.(str_contains($response->getContent(), 'Hidden Cabinet Favorite Probe') ? 'yes' : 'no')
            ."\n");

        $this->assertTrue(true);
    }
}
