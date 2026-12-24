<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ShopCourseResource;
use App\Filament\Resources\ShopCourseResource\Pages\EditShopCourse;
use App\Filament\Resources\ShopCourseResource\RelationManagers\BlocksRelationManager;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class ShopCourseBlockListSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_block_list_honors_number_sort_without_changing_course_relation_order(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $course = Course::factory()->create(['title' => 'Fixture shop course']);
        $foreign = Course::factory()->create();
        $foreignBlock = $foreign->blocks()->create(['number' => 99, 'title' => 'Fixture other course block']);
        $blocks = [];
        foreach ([13, 1, 10, 2, 9, 3, 8, 4, 7, 5, 6, 12, 11] as $number) {
            $blocks[$number] = $course->blocks()->create([
                'number' => $number,
                'title' => sprintf('Fixture block %02d', $number),
                'is_active' => true,
            ]);
        }
        ksort($blocks);
        $ids = collect($blocks)->pluck('id')->all();
        $this->assertSame($ids, $course->blocks()->pluck('id')->all());

        $this->get(ShopCourseResource::getUrl('edit', ['record' => $course]))
            ->assertOk()->assertSee($course->title);
        Route::get('/_fixture/shop-course-blocks', fn () => Livewire::mount(
            BlocksRelationManager::class,
            ['ownerRecord' => $course, 'pageClass' => EditShopCourse::class, 'lazy' => false],
        ))->middleware(['web', 'auth']);
        $this->get('/_fixture/shop-course-blocks')->assertOk()
            ->assertSeeInOrder(['Fixture block 01', 'Fixture block 02', 'Fixture block 10'])
            ->assertDontSeeText('Fixture block 13')
            ->assertDontSeeText($foreignBlock->title);

        $table = Livewire::test(BlocksRelationManager::class, [
            'ownerRecord' => $course,
            'pageClass' => EditShopCourse::class,
        ])->assertOk();
        $records = $table->instance()->getTableRecords();
        $this->assertSame(10, $records->perPage());
        $this->assertTrue($records->hasMorePages());
        $this->assertSame(array_slice($ids, 0, 10), $records->getCollection()->modelKeys());

        $table->sortTable('number', 'desc');
        $records = $table->instance()->getTableRecords();
        $this->assertSame(10, $records->perPage());
        $this->assertTrue($records->hasMorePages());
        $this->assertSame(array_slice(array_reverse($ids), 0, 10), $records->getCollection()->modelKeys());
        $this->assertSame($ids, $course->blocks()->pluck('id')->all());

        $table->sortTable('number', 'asc');
        $records = $table->instance()->getTableRecords();
        $this->assertSame(array_slice($ids, 0, 10), $records->getCollection()->modelKeys());
        $table->set('tableRecordsPerPage', 25);
        $records = $table->instance()->getTableRecords();
        $this->assertFalse($records->hasMorePages());
        $this->assertSame($ids, $records->getCollection()->modelKeys());
        $table->assertCanNotSeeTableRecords([$foreignBlock]);

        foreach ($blocks as $block) {
            $this->assertSame($block->fresh()->number, $block->number);
            $this->assertNull($block->fresh()->starts_at);
            $this->assertNull($block->fresh()->ends_at);
        }
        $this->assertSame(14, CourseBlock::count());
        $this->assertSame($ids, $course->blocks()->pluck('id')->all());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
