<?php

declare(strict_types=1);

namespace App\Services\BankStatements;

use RuntimeException;

/**
 * Parse complete CSV records from an in-memory statement.
 * fgetcsv, unlike line-by-line str_getcsv, keeps quoted line breaks inside one record.
 */
final class CsvRecords
{
    /**
     * @return list<list<string>>
     */
    public static function parse(string $contents, string $delimiter = ','): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Не удалось открыть буфер разбора CSV.');
        }

        try {
            if (fwrite($stream, $contents) === false) {
                throw new RuntimeException('Не удалось записать буфер разбора CSV.');
            }
            rewind($stream);

            $records = [];
            while (($row = fgetcsv($stream, null, $delimiter, '"', '\\')) !== false) {
                if ($row === [] || $row === [null]) {
                    continue;
                }
                $cells = array_map(static fn (?string $cell): string => $cell ?? '', $row);
                if (count($cells) === 1 && trim($cells[0]) === '') {
                    continue;
                }
                $records[] = $cells;
            }

            return $records;
        } finally {
            fclose($stream);
        }
    }
}
