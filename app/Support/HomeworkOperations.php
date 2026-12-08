<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\Yaml\Yaml;

/**
 * Z8N: операции учебной модели как источник для маркера «урок → операция».
 *
 * Список не дублируется в PHP: он читается из канонического
 * docs/schema/ai_native_pedagogy_model.yaml (файл потребляется как есть,
 * никогда не правится). Ошибка чтения не валит админку: пустой список
 * означает «маркер недоступен», а гейт в этом случае живёт по тексту задания.
 */
final class HomeworkOperations
{
    /** @var array<string, string>|null */
    private static ?array $options = null;

    /** @return array<string, string> id => label_ru */
    public static function options(): array
    {
        if (self::$options !== null) {
            return self::$options;
        }

        $path = base_path('docs/schema/ai_native_pedagogy_model.yaml');
        if (! is_file($path)) {
            return self::$options = [];
        }

        try {
            $data = Yaml::parseFile($path);
        } catch (\Throwable) {
            return self::$options = [];
        }

        $out = [];
        foreach ((array) ($data['operations'] ?? []) as $operation) {
            $id = (string) ($operation['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[$id] = (string) ($operation['label_ru'] ?? $id);
        }

        return self::$options = $out;
    }

    public static function sandhiOperation(): string
    {
        return HomeworkFrameGate::OPERATION;
    }
}
