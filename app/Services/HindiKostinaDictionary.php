<?php

declare(strict_types=1);

namespace App\Services;

/**
 * H3206 — Kostina Hindi module dictionaries (M1–M12) from the PDF text layer.
 *
 * Committed JSON only. No OCR at request time. Does not grant access.
 */
final class HindiKostinaDictionary
{
    public const STORE = 'database/data/kostina_hindi_dicts/entries.json';

    /** @var list<string> */
    public const MODULES = ['M1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7', 'M8', 'M9', 'M10', 'M11', 'M12'];

    /** @var array<string, mixed>|null */
    private ?array $payload = null;

    private ?string $source = null;

    public function storePath(): string
    {
        return base_path(self::STORE);
    }

    /**
     * @return list<array{id: string, module: string, label: string, count: int}>
     */
    public function modules(): array
    {
        $counts = $this->payload()['per_module'] ?? [];
        $out = [];
        foreach (self::MODULES as $module) {
            $out[] = [
                'id' => $module,
                'module' => $module,
                'label' => $this->label($module),
                'count' => (int) ($counts[$module] ?? 0),
            ];
        }

        return $out;
    }

    public function label(string $module): string
    {
        $n = (int) substr($module, 1);
        $part = $n <= 6 ? 1 : 2;

        return 'Часть '.$part.' · модуль '.$n;
    }

    public function isModule(string $module): bool
    {
        return in_array($module, self::MODULES, true);
    }

    /**
     * @return list<array{
     *     id: string,
     *     module: string,
     *     page: int,
     *     hindi: string,
     *     ru: string,
     *     gender: string,
     *     examples: list<string>
     * }>
     */
    public function entriesFor(string $module): array
    {
        $out = [];
        foreach ((array) ($this->payload()['entries'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (is_array($row['module'] ?? null) || (string) ($row['module'] ?? '') !== $module) {
                continue;
            }
            if (is_array($row['id'] ?? null) || is_array($row['hindi'] ?? null) || is_array($row['ru'] ?? null)) {
                // A nested payload is not a word, translation or stable identity.
                continue;
            }
            $hindi = trim((string) ($row['hindi'] ?? ''));
            $ru = trim((string) ($row['ru'] ?? ''));
            if ($hindi === '' || $ru === '') {
                continue;
            }
            $examples = $row['examples'] ?? [];
            $page = $row['page'] ?? 0;
            $gender = $row['gender'] ?? '';
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'module' => $module,
                'page' => is_scalar($page) ? (int) $page : 0,
                'hindi' => $hindi,
                'ru' => $ru,
                'gender' => is_scalar($gender) ? (string) $gender : '',
                'examples' => is_array($examples)
                    ? array_values(array_map('strval', array_filter($examples, static fn ($value): bool => is_scalar($value) || $value === null)))
                    : [],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        if ($this->payload !== null) {
            return $this->payload;
        }
        $decoded = json_decode($this->source(), true);
        $this->payload = is_array($decoded) ? $decoded : [];

        return $this->payload;
    }

    public function version(): string
    {
        return hash('xxh128', $this->source());
    }

    private function source(): string
    {
        if ($this->source === null) {
            $path = $this->storePath();
            $this->source = is_file($path) ? (string) file_get_contents($path) : '';
        }

        return $this->source;
    }
}
