<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Certificate;
use App\Models\Course;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Публичный реестр выданных документов (сертификаты и справки) — /sertifikat
 * (старый адрес /sertifikaty оставлен 301-редиректом).
 * Три представления: хронологически (default), алфавитно, по группам; фильтры
 * по курсу и году. Полные ФИО — решение владельца (как бумажные реестры вузов);
 * строка ведёт на страницу верификации /verify/{number}. Баллы экзамена в
 * списке не показываются — только на verify.
 */
class CertificateRegistryController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $course = null;
        $validated = $request->validate([
            'sort' => ['nullable', 'in:name,date,group'],
            'course' => ['bail', 'nullable', 'string', 'max:255', function (string $attribute, string $value, Closure $fail) use (&$course): void {
                $course = Course::resolveBySlug($value);
                if ($course === null) {
                    $fail('validation.exists')->translate();
                }
            }],
            'year' => ['nullable', 'integer', 'min:2020', 'max:'.(now()->year + 1)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // An old bookmarked filter is still the same course after a slug rename.
        // Use a temporary redirect: a slug can later become another course's canonical slug.
        if ($course !== null && $validated['course'] !== $course->slug) {
            return redirect()->route('certificate.registry', array_replace($validated, ['course' => $course->slug]));
        }

        $sort = $validated['sort'] ?? 'date';

        $query = Certificate::query()
            ->select([
                'certificates.id', 'certificates.user_id', 'certificates.course_id',
                'certificates.student_name', 'certificates.course_title',
                'certificates.document_type', 'certificates.number',
                'certificates.issued_at', 'certificates.group_id',
            ])
            ->with(['user:id,name', 'course:id,title', 'group:id,name']);

        if ($course !== null) {
            $query->where('certificates.course_id', $course->id);
        }

        if (! empty($validated['year'])) {
            $query->whereYear('certificates.issued_at', (int) $validated['year']);
        }

        match ($sort) {
            // student_name у старых строк бэкафилится миграцией; фолбэк COALESCE
            // на users.name — на случай ручных строк без снапшота.
            'name' => $query
                ->leftJoin('users', 'users.id', '=', 'certificates.user_id')
                ->orderByRaw("COALESCE(NULLIF(certificates.student_name, ''), users.name)"),
            'group' => $query
                ->leftJoin('groups', 'groups.id', '=', 'certificates.group_id')
                ->leftJoin('users', 'users.id', '=', 'certificates.user_id')
                ->orderByRaw('groups.name IS NULL') // группы сначала, «—» в конец
                ->orderBy('groups.name')
                ->orderByRaw("COALESCE(NULLIF(certificates.student_name, ''), users.name)"),
            default => $query
                ->orderByDesc('certificates.issued_at')
                ->orderByDesc('certificates.id'),
        };

        $certificates = $query->paginate(50)->withQueryString();

        $courses = Course::query()
            ->whereIn('id', Certificate::query()->select('course_id'))
            ->orderBy('title')
            ->get(['id', 'slug', 'title']);

        // issued_at — DATE (YYYY-MM-DD) в MySQL и SQLite; в PHP нужны только уникальные годы.
        $years = Certificate::query()
            ->whereNotNull('issued_at')
            ->selectRaw('SUBSTR(issued_at, 1, 4) as issue_year')
            ->distinct()
            ->orderByDesc('issue_year')
            ->pluck('issue_year')
            ->map(static fn ($year): int => (int) $year);

        return view('certificate.registry', [
            'certificates' => $certificates,
            'courses' => $courses,
            'years' => $years,
            'sort' => $sort,
            'filters' => [
                'course' => $validated['course'] ?? null,
                'year' => $validated['year'] ?? null,
            ],
        ]);
    }
}
