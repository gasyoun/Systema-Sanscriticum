<?php

declare(strict_types=1);

namespace Tests\Unit\GrammarLab;

use App\Services\GrammarLab\ExerciseValidator;
use PHPUnit\Framework\TestCase;

final class ExerciseChoiceShapeTest extends TestCase
{
    public function test_malformed_choices_are_rejected_instead_of_silently_discarded(): void
    {
        $validator = new ExerciseValidator;
        foreach ([['bad'], 12, null, '', '  ', "\u{00A0}\u{202F}"] as $malformed) {
            $errors = $validator->errors(array_replace($this->payload(), [
                'choices' => ['guṇa', 'vṛddhi', $malformed],
            ]), false);
            $this->assertContains('choices_invalid', $errors);
        }
        // Even when every choice would have been filtered away, the
        // nonempty original array renders radio inputs rather than free text.
        $this->assertContains('choices_invalid', $validator->errors(array_replace($this->payload(), [
            'choices' => [null, ['bad']],
        ]), false));
    }

    public function test_valid_choices_and_free_text_remain_accepted(): void
    {
        $validator = new ExerciseValidator;
        $payload = $this->payload();
        $this->assertSame([], $validator->errors($payload, false));
        $this->assertSame([], $validator->errors(array_replace($payload, ['choices' => null]), false));
        $this->assertSame([], $validator->errors(array_replace($payload, ['choices' => []]), false));
        $this->assertSame([], $validator->errors(array_replace($payload, [
            'choices' => ["GUN\u{0323}A", 'vṛddhi', '0'],
        ]), false));
        $this->assertContains('choices_not_unique', $validator->errors(array_replace($payload, [
            'choices' => ['guṇa', " GUN\u{0323}A "],
        ]), false));
    }

    public function test_multiple_choice_requires_the_answer_and_an_alternative(): void
    {
        $validator = new ExerciseValidator;
        $payload = $this->payload();

        $this->assertSame(['answer_not_in_choices'], $validator->errors(array_replace($payload, [
            'choices' => ['vṛddhi', 'śūnya'],
        ]), false));

        $this->assertSame(['choices_min'], $validator->errors(array_replace($payload, [
            'choices' => [" GUN\u{0323}A "],
        ]), false));
    }

    private function payload(): array
    {
        return [
            'id' => 'ex:grammar-lab:synthetic-choice',
            'topic_id' => 'subject:grammar-lab:synthetic-topic',
            'risk_class' => 'deterministic',
            'prompt_ru' => 'Синтетический вопрос?',
            'answer' => 'guṇa',
            'answer_normalized' => 'guṇa',
            'source_ids' => ['synthetic-source'],
        ];
    }
}
