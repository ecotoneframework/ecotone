<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class McpApplicationTables
{
    private const SKIPPED_DIRECTORIES = ['vendor', 'var', 'storage', 'node_modules', 'bootstrap', 'public', '.git', 'flow-versions', 'tests'];
    private const MAX_NAMES = 6;
    private const DIRECTORIES_WITHOUT_USAGES = ['vendor', 'var', 'storage', 'node_modules', 'bootstrap', 'public', '.git', 'flow-versions'];

    /**
     * @return list<string>
     */
    public static function describe(string $root): array
    {
        $created = [];
        $columns = [];
        $addedColumns = [];
        $written = [];
        $read = [];
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, true)),
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $relative = McpFlowGraph::relative($file->getPathname());
            $isMigration = str_contains($relative, 'migration');
            preg_match_all('/(?:Schema::create\(\s*[\'"]|CREATE TABLE(?: IF NOT EXISTS)?\s+)(\w+)/i', $code, $creates, PREG_OFFSET_CAPTURE);
            preg_match_all('/ALTER TABLE\s+(\w+)\s+ADD\s+(?:COLUMN\s+)?([^\'";]+)/i', $code, $alters, PREG_SET_ORDER);
            foreach ($alters as [, $table, $column]) {
                $added = self::sqlColumn($column);
                if ($added !== null) {
                    $addedColumns[strtolower($table)][] = $added;
                }
            }
            preg_match_all('/Schema::table\(\s*[\'"](\w+)[\'"](.*?)\}\s*\)/s', $code, $changes, PREG_SET_ORDER);
            foreach ($changes as [, $table, $body]) {
                foreach (self::columnsIn($body) as $added) {
                    $addedColumns[strtolower($table)][] = $added;
                }
            }
            foreach ($creates[1] as $index => [$table, $offset]) {
                $created[strtolower($table)][$relative] = true;
                $end = $creates[1][$index + 1][1] ?? strlen($code);
                $columns[strtolower($table)] = self::columnsIn(substr($code, $offset, $end - $offset));
            }
            if ($isMigration) {
                continue;
            }
            $owner = $file->getBasename('.php');
            preg_match_all('/(?:INSERT INTO|UPDATE|DELETE FROM)\s+(\w+)/i', $code, $writes);
            preg_match_all('/(?:table\(\s*[\'"](\w+)[\'"]\s*\)\s*(?:->\w+\([^)]*\)\s*)*->(?:insert|insertOrIgnore|upsert|update|updateOrInsert|delete|increment|decrement)\b)/', $code, $builderWrites);
            preg_match_all('/(?:\bFROM|\bJOIN)\s+(\w+)/', $code, $reads);
            preg_match_all('/table\(\s*[\'"](\w+)[\'"]\s*\)/', $code, $builderTables);
            preg_match('/protected\s+\$table\s*=\s*[\'"](\w+)[\'"]/', $code, $modelTable);
            foreach ([...$writes[1], ...$builderWrites[1]] as $table) {
                $written[strtolower($table)][$owner] = $relative;
            }
            foreach ([...$reads[1], ...$builderTables[1], ...(isset($modelTable[1]) ? [$modelTable[1]] : [])] as $table) {
                $read[strtolower($table)][$owner] = $relative;
            }
        }

        $lines = [];
        $described = [];
        $usages = self::usagesOf($root, array_unique(array_merge(...array_map(fn (array $owners): array => array_keys($owners), [...array_values($written), ...array_values($read)]))));
        ksort($created);
        foreach ($created as $table => $migrations) {
            $writers = $written[$table] ?? [];
            $readers = array_diff_key($read[$table] ?? [], $writers);
            if ($writers === [] && $readers === []) {
                continue;
            }
            $lines[] = "{$table}(" . implode(', ', array_unique([...$columns[$table] ?? [], ...$addedColumns[$table] ?? []])) . '): created in ' . implode(', ', array_keys($migrations))
                . ($writers === [] ? '' : '; written by ' . self::names($writers))
                . ($readers === [] ? '' : '; read by ' . self::names($readers));
            foreach ([...array_keys($writers), ...array_keys($readers)] as $owner) {
                if (($usages[$owner] ?? []) !== [] && ! isset($described[$owner])) {
                    $described[$owner] = true;
                    $lines[] = "  {$owner} is used in " . implode(', ', array_slice($usages[$owner], 0, self::MAX_NAMES)) . (count($usages[$owner]) > self::MAX_NAMES ? ', …' : '');
                }
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private static function columnsIn(string $definition): array
    {
        $columns = [];
        preg_match_all('/\$table->(\w+)\(\s*[\'"](\w+)[\'"]([^;]*);/', $definition, $builder, PREG_SET_ORDER);
        foreach ($builder as [, $type, $name, $rest]) {
            if (! in_array($type, ['index', 'unique', 'primary', 'foreign', 'dropColumn', 'dropIndex'], true)) {
                $columns[] = "{$name} {$type}" . (str_contains($rest, 'nullable()') ? '?' : '');
            }
        }
        $open = strpos($definition, '(');
        if ($columns !== [] || $open === false) {
            return $columns;
        }
        $depth = 0;
        $current = '';
        foreach (str_split(substr($definition, $open + 1)) as $character) {
            if ($character === '(') {
                $depth++;
            } elseif ($character === ')' && $depth-- === 0) {
                break;
            }
            if ($character === ',' && $depth === 0) {
                $columns[] = $current;
                $current = '';
            } else {
                $current .= $character;
            }
        }
        $columns[] = $current;

        return array_values(array_filter(array_map(fn (string $column): ?string => self::sqlColumn($column), $columns)));
    }

    private static function sqlColumn(string $column): ?string
    {
        if (preg_match('/^\s*(\w+)\s+(\w+(?:\(\d+\))?)/', $column, $match) !== 1 || in_array(strtoupper($match[1]), ['PRIMARY', 'UNIQUE', 'CONSTRAINT', 'FOREIGN', 'CHECK', 'INDEX', 'KEY'], true)) {
            return null;
        }

        return strtolower($match[1]) . ' ' . strtolower($match[2]) . (stripos($column, 'NOT NULL') === false && stripos($column, 'PRIMARY KEY') === false ? '?' : '');
    }

    /**
     * @param list<string> $classNames
     * @return array<string, list<string>>
     */
    private static function usagesOf(string $root, array $classNames): array
    {
        if ($classNames === []) {
            return [];
        }
        $usages = [];
        $pattern = '/\\b(' . implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $classNames)) . ')\\b/';
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), self::DIRECTORIES_WITHOUT_USAGES, true)),
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($files as $file) {
            if (! in_array($file->getExtension(), ['php', 'twig'], true)) {
                continue;
            }
            preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $found);
            $self = str_replace('.blade', '', $file->getBasename('.php'));
            foreach (array_unique($found[1]) as $name) {
                if ($name !== $self) {
                    $usages[$name][] = McpFlowGraph::relative($file->getPathname());
                }
            }
        }

        return $usages;
    }

    /**
     * @param array<string, string> $owners
     */
    private static function names(array $owners): string
    {
        $names = array_map(fn (string $owner, string $file): string => "{$owner} ({$file})", array_keys($owners), $owners);

        return implode(', ', array_slice($names, 0, self::MAX_NAMES)) . (count($names) > self::MAX_NAMES ? ', …' : '');
    }
}
