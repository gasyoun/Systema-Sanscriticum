<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MarketingSetting;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentMaintenanceViewTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('messages')]
    public function test_maintenance_content_has_a_primary_landmark(?string $message, string $expected): void
    {
        MarketingSetting::create([
            'student_maintenance_enabled' => true,
            'student_maintenance_message' => $message,
        ]);
        MarketingSetting::flushCached();

        $response = $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get('/home')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '3600')
            ->assertSeeText($expected);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//main/h1')->length);
        $this->assertSame(1, $xpath->query('//main/p[contains(., "Общество ревнителей санскрита")]')->length);
    }

    public static function messages(): array
    {
        return [
            'default' => [null, 'Идут технические работы'],
            'configured' => ['Кабинет временно недоступен для обслуживания', 'Кабинет временно недоступен для обслуживания'],
        ];
    }
}
