<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lead;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class InstituteVitrineTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_renders_with_brand_guards(): void
    {
        $this->get('/institut')
            ->assertOk()
            ->assertSee('Институт исследования санскрита')
            ->assertSee('30 000 ₽')
            ->assertSee('72 академических часа')
            ->assertDontSee('школа')
            ->assertDontSee('академия');
    }

    public function test_guest_application_fields_have_visible_labels(): void
    {
        $response = $this->get('/institut')->assertOk();

        $document = new DOMDocument;
        $document->loadHTML(
            (string) $response->getContent(),
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );
        $xpath = new DOMXPath($document);

        $form = $xpath->query('//main//form[@action="'.route('institute.apply').'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form);

        foreach ([
            'name' => 'Имя',
            'contact' => 'Email или Telegram',
            'experience' => 'Роль и опыт (необязательно)',
        ] as $name => $label) {
            $field = $xpath->query('.//*[@name="'.$name.'"]', $form)->item(0);
            $this->assertInstanceOf(DOMElement::class, $field);

            $id = $field->getAttribute('id');
            $this->assertNotSame('', $id, $name.' field must have a label target');
            $this->assertSame(
                $label,
                $xpath->evaluate('normalize-space(.//label[@for="'.$id.'"])', $form),
            );
        }
    }

    #[TestWith(['name'])]
    #[TestWith(['contact'])]
    public function test_invalid_application_redisplays_answers_and_links_to_the_error(string $invalid): void
    {
        $url = route('institute.landing');
        $values = [
            'name' => 'Тестовый слушатель',
            'contact' => 'learner@example.test',
            'experience' => 'Опыт < 2 лет & читаю санскрит',
        ];
        $response = $this->get($url)->assertOk();
        $form = (new Crawler($response->getContent()))->selectButton('Подать заявку')->form();
        $form->setValues(array_merge($values, [$invalid => '   ', 'pd_consent' => '1']));

        $this->from($url)->post($form->getUri(), $form->getPhpValues())
            ->assertRedirect($url)->assertSessionHasErrors($invalid);
        $error = session('errors')->first($invalid);
        $this->assertSame(0, Lead::count());

        $retry = $this->get($url)->assertOk();
        $page = new Crawler($retry->getContent());
        $fields = $page->selectButton('Подать заявку')->form()->getPhpValues();
        $this->assertSame($values['experience'], $fields['experience']);
        $other = $invalid === 'name' ? 'contact' : 'name';
        $this->assertSame($values[$other], $fields[$other]);
        $link = $page->filter('[role="alert"] a[href="#institute-'.$invalid.'"]');
        $this->assertCount(1, $link);
        $this->assertSame($error, $link->text());
    }

    public function test_unrelated_flashed_input_does_not_prefill_the_application(): void
    {
        $response = $this->withSession(['_old_input' => [
            'name' => 'Другой ввод', 'contact' => 'other@example.test', 'experience' => 'Другая форма',
        ]])->get('/institut')->assertOk();
        $fields = (new Crawler($response->getContent()))->selectButton('Подать заявку')->form()->getPhpValues();

        foreach (['name', 'contact', 'experience'] as $field) {
            $this->assertSame('', $fields[$field]);
        }
    }

    public function test_apply_creates_lead_with_role_and_utm(): void
    {
        $this->post('/institut/zayavka', [
            'name' => 'Тест Заявитель',
            'contact' => 'probe@example.com',
            'experience' => 'Преподаю йогу, читаю мантры',
            'pd_consent' => '1',
            'website' => '',
            'utm_source' => 'vk',
        ])->assertRedirect(route('institute.landing'));

        $lead = Lead::query()->where('utm_source', 'vk')->first();
        $this->assertNotNull($lead);
        $this->assertSame('Тест Заявитель', $lead->name);
        $this->assertStringContainsString('Роль/опыт: Преподаю йогу', $lead->contact);
        $this->assertSame('probe@example.com', $lead->email);
        // 152-ФЗ: рассылка отдельно от ПДн — без галочки рассылки согласия нет.
        $this->assertFalse((bool) $lead->is_promo_agreed);
    }

    public function test_honeypot_rejects_silently(): void
    {
        $this->post('/institut/zayavka', [
            'name' => 'Бот',
            'contact' => 'bot@example.com',
            'pd_consent' => '1',
            'website' => 'http://spam.example',
        ])->assertSessionHasErrors('website');

        $this->assertSame(0, Lead::count());
    }

    public function test_requires_pd_consent(): void
    {
        $this->post('/institut/zayavka', [
            'name' => 'Без согласия',
            'contact' => 'x@example.com',
        ])->assertSessionHasErrors('pd_consent');

        $this->assertSame(0, Lead::count());
    }
}
