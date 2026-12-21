<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

class PublicGrammarLabLandingCopyTest extends GrammarLabTestCase
{
    public function test_guest_sees_an_empty_package_without_internal_release_instructions(): void
    {
        $this->enableLab();

        $this->get('/grammar-lab')
            ->assertOk()
            ->assertSeeText('Тем в пакете: 0.')
            ->assertDontSeeText('Включение на проде')
            ->assertSee('href="'.route('login').'"', false);
    }

    public function test_signed_in_student_sees_the_published_count_and_cabinet_link(): void
    {
        $this->enableLab();
        $this->importFixture();

        $this->actingAs($this->student())
            ->get('/grammar-lab')
            ->assertOk()
            ->assertSeeText('Тем в пакете: 2.')
            ->assertSee('href="'.route('student.grammar-lab.index').'"', false);
    }
}
