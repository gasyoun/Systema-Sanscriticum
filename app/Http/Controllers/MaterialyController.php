<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;

/**
 * H8210 — открытые постоянные страницы материалов и наборов к этапам курса
 * Кочергиной. Публично, без auth: решение MG 13-11-2026 («все ссылки открыты»).
 *
 * Содержимое целиком живёт в resources/data/materialy.json (реестр материалов
 * + наборов). Материалы со статусом blocked НЕ получают ссылок — исходник не
 * найден, пункт явно заблокирован до восстановления (acceptance H8210).
 */
final class MaterialyController extends Controller
{
    public function index(): View
    {
        return view('materialy.index', $this->registry());
    }

    public function show(string $bundle): View
    {
        $registry = $this->registry();

        $bundle = collect($registry['bundles'])->firstWhere('slug', $bundle);
        abort_if($bundle === null, 404);

        return view('materialy.show', $registry + [
            'bundle' => $bundle,
            'zaToc' => $this->zalizniakTocMap(),
        ]);
    }

    public function zalizniak(): View
    {
        $fragmentPath = resource_path('data/materialy/zalizniak-reader.html');
        $tocPath = resource_path('data/materialy/zalizniak-reader-toc.json');
        abort_unless(is_file($fragmentPath) && is_file($tocPath), 404);

        $toc = json_decode((string) file_get_contents($tocPath), true);
        $material = $this->registry()['materials']['zalizniak-konspekt'] ?? null;
        abort_if($material === null, 404);

        return view('materialy.zalizniak', [
            'toc' => is_array($toc) ? $toc : ['sections' => [], 'rules' => []],
            'html' => (string) file_get_contents($fragmentPath),
            'material' => $material,
        ]);
    }

    /**
     * Плоская карта id→название для ссылок на разделы конспекта из наборов.
     *
     * @return array<string, string>
     */
    private function zalizniakTocMap(): array
    {
        $tocPath = resource_path('data/materialy/zalizniak-reader-toc.json');
        if (! is_file($tocPath)) {
            return [];
        }
        $toc = json_decode((string) file_get_contents($tocPath), true);
        if (! is_array($toc)) {
            return [];
        }

        $map = [];
        foreach (['sections', 'rules'] as $group) {
            foreach ($toc[$group] ?? [] as $entry) {
                if (is_array($entry) && isset($entry['anchor'], $entry['title'])) {
                    $map[$entry['anchor']] = $entry['title'];
                }
            }
        }

        return $map;
    }

    /**
     * @return array{materials: array<string, mixed>, bundles: list<array<string, mixed>>}
     */
    private function registry(): array
    {
        $path = resource_path('data/materialy.json');
        abort_unless(is_file($path), 404);

        $payload = json_decode((string) file_get_contents($path), true);
        $payload = is_array($payload) ? $payload : [];

        $materials = is_array($payload['materials'] ?? null) ? $payload['materials'] : [];
        $bundles = is_array($payload['bundles'] ?? null) ? $payload['bundles'] : [];

        // Рантайм-защита acceptance H8210: доступный файл, которого нет на
        // диске, отдаётся как blocked (никаких мёртвых ссылок), факт логируется.
        foreach ($materials as $id => $material) {
            foreach ($material['files'] ?? [] as $i => $file) {
                if (! is_file(public_path((string) $file['path']))) {
                    $materials[$id]['status'] = 'blocked';
                    $materials[$id]['blocker'] = 'Файл отсутствует на сервере — пункт временно заблокирован.';
                    $materials[$id]['files'][$i]['missing'] = true;
                    Log::warning('materialy: registry file missing', [
                        'material' => $id, 'path' => $file['path'] ?? null,
                    ]);
                }
            }
        }

        return ['materials' => $materials, 'bundles' => $bundles];
    }
}
