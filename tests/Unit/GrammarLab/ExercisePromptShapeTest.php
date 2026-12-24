<?php

declare(strict_types=1);

namespace Tests\Unit\GrammarLab;

use App\Services\GrammarLab\ExerciseValidator;
use PHPUnit\Framework\TestCase;

final class ExercisePromptShapeTest extends TestCase
{
    public function test_invalid_prompt_shapes_return_validation_errors(): void
    {
        $validator = new ExerciseValidator;
        foreach ([
            ['prompt_iast' => ['bad' => 'prompt']],
            ['prompt_iast' => [1, 2]],
        ] as $overrides) {
            $this->assertSame(
                ['prompt_iast'],
                $validator->errors(array_replace($this->payload(), $overrides), false),
            );
        }

        foreach ([
            ['bad' => 'question'],
            12345678,
            str_repeat(' ', 8),
            str_repeat("\u{00A0}", 8),
            'Коротко',
        ] as $prompt) {
            $this->assertSame(
                ['prompt_ru'],
                $validator->errors(array_replace($this->payload(), ['prompt_ru' => $prompt]), false),
            );
        }
    }

    public function test_valid_and_optional_prompts_remain_accepted(): void
    {
        $validator = new ExerciseValidator;
        foreach ([
            [],
            ['prompt_iast' => null],
            ['prompt_iast' => ''],
            ['prompt_iast' => 'guṇasya rūpam'],
            ['prompt_ru' => '  Что это?  '],
        ] as $overrides) {
            $this->assertSame([], $validator->errors(array_replace($this->payload(), $overrides), false));
        }
    }

    private function payload(): array
    {
        return [
            'id' => 'ex:grammar-lab:synthetic-prompt',
            'topic_id' => 'subject:grammar-lab:synthetic-topic',
            'risk_class' => 'deterministic',
            'prompt_ru' => 'Синтетический вопрос?',
            'answer' => 'guṇa',
            'answer_normalized' => 'guṇa',
            'source_ids' => ['synthetic-source'],
        ];
    }
}
