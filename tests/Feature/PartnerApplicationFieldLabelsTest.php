<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PartnerApplicationFieldLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_visible_application_labels_name_their_native_guest_fields(): void
    {
        Http::preventStrayRequests();
        config(['partner.enabled' => true]);

        $response = $this->get('/partners')->assertOk();
        $this->assertGuest();

        $page = new Crawler($response->getContent());
        $form = $page->filter('#join form');
        $this->assertCount(1, $form);
        $this->assertSame('POST', $form->attr('method'));
        $this->assertSame(route('partners.register'), $form->attr('action'));
        $this->assertCount(1, $form->filter('input[type="checkbox"][name="pd_consent"][required]'));

        $ids = array_count_values($page->filter('[id]')->extract(['id']));
        foreach ([
            'name' => ['Ваше имя *', 'text', true],
            'telegram_username' => ['Telegram', 'text', false],
            'email' => ['Email', 'email', false],
            'phone' => ['Телефон', 'text', false],
            'payout_details' => ['Реквизиты для выплат (необязательно)', 'text', false],
        ] as $name => [$text, $type, $required]) {
            $input = $form->filter('input[name="'.$name.'"]');
            $this->assertCount(1, $input);
            $this->assertSame($type, $input->attr('type'));
            $this->assertSame($required, $input->getNode(0)->hasAttribute('required'));
            $this->assertSame('', $input->attr('value'));

            $id = $input->attr('id');
            $this->assertIsString($id, "No native label target for {$name}.");
            $this->assertSame(1, $ids[$id] ?? 0, "Label target for {$name} must be unique.");
            $label = $form->filter('label[for="'.$id.'"]');
            $this->assertCount(1, $label);
            $this->assertSame($text, $label->text());
        }
    }
}
