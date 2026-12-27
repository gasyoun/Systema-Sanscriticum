<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    // 1. Массив разрешенных полей (строгий список, без стрелочек!)
    protected $fillable = [
        'title',
        'preview',
        'target_groups',
        'target_courses',
        'image_path',
        'content',
        'button_text',
        'button_url',
        'is_published',
        'scheduled_at',
        'dispatched_at',
        'send_to_email',
        'send_to_telegram',
        'send_to_vk',
    ];

    // 2. Настройка типов данных.
    // Свойство `$casts`, не метод `casts()`: метод поддерживается лишь с Laravel 11,
    // а проект на Laravel 10 — иначе касты молча игнорируются (target_groups/target_courses
    // приходили JSON-строкой → array_intersect в StudentController упал бы на не-пустом
    // значении; спасал только guard empty()).
    protected $casts = [
        'target_groups' => 'array',
        'target_courses' => 'array',
        'is_published' => 'boolean',
        'scheduled_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'send_to_email' => 'boolean',
        'send_to_telegram' => 'boolean',
        'send_to_vk' => 'boolean',
    ];

    /**
     * Кабинет и рассылка смотрят одну аудиторию. Пустые оба списка — всем.
     * target_courses хранит id курсов из формы, а не id групп.
     */
    public function isVisibleTo(User $user): bool
    {
        $groupIds = $this->intIds($this->target_groups);
        $courseIds = $this->intIds($this->target_courses);

        if ($groupIds === [] && $courseIds === []) {
            return true;
        }

        if ($groupIds !== [] && ! $user->groups()->whereIn('groups.id', $groupIds)->exists()) {
            return false;
        }

        if ($courseIds !== [] && ! $user->groups()->whereHas(
            'courses',
            fn ($query) => $query->whereIn('courses.id', $courseIds),
        )->exists()) {
            return false;
        }

        return true;
    }

    /**
     * @return list<int>
     */
    public function audienceGroupIds(): array
    {
        return $this->intIds($this->target_groups);
    }

    /**
     * @return list<int>
     */
    public function audienceCourseIds(): array
    {
        return $this->intIds($this->target_courses);
    }

    /**
     * @return list<int>
     */
    private function intIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $value)));
    }
}
