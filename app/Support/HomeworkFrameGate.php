<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Lesson;

/**
 * Z8N - каркасный гейт сдачи ДЗ (первый каркас: op.sandhi_split).
 *
 * Гейт включается только когда включён флаг features.homework_frame_gate и
 * задание урока называет сандхи. Урок не несёт рунг или id операции, поэтому
 * текст задания - единственный честный триггер; отсутствие маркера записано
 * остатком в docs/pedagogy/FRAMES_FROM_LESSONS_METHOD.md.
 *
 * Гейт не оценивает и не пишет студенту: он лишь требует показать ход работы
 * (деление, правило, проверку) и складывает показанное в сообщение сдачи.
 */
final class HomeworkFrameGate
{
    public const OPERATION = 'op.sandhi_split';

    /** @var array<string, array{label: string, hint: string}> */
    public const FIELDS = [
        'split' => ['label' => 'Снятие сандхи', 'hint' => 'где стык и на какие слова делится'],
        'rule' => ['label' => 'Правило стыка', 'hint' => 'какое правило сандхи применилось'],
        'check' => ['label' => 'Проверка', 'hint' => 'чем подтверждается: словарная форма или аттестованный источник'],
    ];

    private const PROMPT_PATTERN = '/сандхи|sandhi|разлож|снять|разбер/iu';

    public static function enabled(): bool
    {
        return (bool) config('features.homework_frame_gate', false);
    }

    public static function appliesTo(?Lesson $lesson): bool
    {
        if (! self::enabled() || $lesson === null) {
            return false;
        }

        // Маркер урока (Z8N) сильнее текста задания: если операция названа,
        // гейт решает по ней. Пустой маркер - обратная совместимость с 98
        // уроками, у которых его ещё нет.
        $operation = trim((string) $lesson->homework_operation);
        if ($operation !== '') {
            return $operation === self::OPERATION;
        }

        return preg_match(self::PROMPT_PATTERN, (string) $lesson->homework_prompt) === 1;
    }

    /** @return array<string, string> */
    public static function rules(): array
    {
        return [
            'split' => 'required|string|max:2000',
            'rule' => 'required|string|max:2000',
            'check' => 'required|string|max:2000',
        ];
    }

    /** @param array<string, string> $fields */
    public static function block(array $fields): string
    {
        $lines = ['[каркас: '.self::OPERATION.']'];
        foreach (self::FIELDS as $id => $meta) {
            $lines[] = $meta['label'].': '.trim($fields[$id] ?? '');
        }

        return implode("\n", $lines);
    }
}
