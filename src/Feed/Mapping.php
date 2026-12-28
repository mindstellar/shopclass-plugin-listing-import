<?php
/*
 * This file is part of the Listing Import plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later.
 * See LICENSE (GPL-3.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\listingimport\Feed;

use mindstellar\listingimport\Record\Validator;

/**
 * Turns a feed's own field names into ours, then flat names into the nested record.
 *
 * A mapping is written one per line, "their name = our name": "Headline = title",
 * "Town = location.city". A dotted name of ours nests, so "price.amount" and "price.currency"
 * make one price. A name with no line keeps its own name, and of two that reach one field the
 * later in the record wins.
 *
 * "+their name = our name" copies instead: the name also keeps its other use, and may be a
 * dotted path into nested data. "-" as our name leaves a field out.
 */
final class Mapping
{
    public const DROP = '-';

    public const COPY = '+';

    /** @var array<string,string> their name, lower case => our name */
    private array $names = array();

    /** @var array<int,array{0: string, 1: string}> the "+" lines */
    private array $copies = array();

    /**
     * @param string $text the mapping as the admin wrote it
     */
    public function __construct(string $text)
    {
        foreach (self::pairs($text) as [$theirs, $ours]) {
            $this->names[mb_strtolower($theirs)] = $ours;
            if ($theirs[0] === self::COPY && strlen($theirs) > 1) {
                $this->copies[] = array($theirs, $ours);
            }
        }
    }

    /**
     * The mapping's lines as written, in order.
     *
     * @return array<int,array{0: string, 1: string}> their name, our name
     */
    public static function pairs(string $text): array
    {
        $pairs = array();
        foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
            $pair = self::pair($line);
            if ($pair !== null) {
                $pairs[] = $pair;
            }
        }

        return $pairs;
    }

    /** @return array{0: string, 1: string}|null */
    public static function pair(string $line): ?array
    {
        $parts = explode('=', $line, 2);

        return count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== ''
            ? array(trim($parts[0]), trim($parts[1]))
            : null;
    }

    /**
     * A row of their fields as one of our records.
     *
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    public function apply(array $row): array
    {
        $record = array();
        foreach ($row as $name => $value) {
            $name = trim((string)$name);
            self::set($record, $this->names[mb_strtolower($name)] ?? $name, $value);
        }
        $read = array();
        foreach ($this->copies as [$theirs, $ours]) {
            // A column really called "+name" is taken by its own line above.
            if (self::child($row, $theirs) !== null) {
                continue;
            }
            $from = substr($theirs, 1);
            if ($ours === self::DROP) {
                self::remove($record, explode('.', $from));
                continue;
            }
            self::set($record, $ours, self::find($row, $from, $ours === 'images' || strncmp($ours, 'fields.', 7) === 0));
            $read[] = explode('.', $from)[0];
        }
        // Nested data that was read from is not an unknown field.
        foreach (array_keys($record) as $key) {
            if (!Validator::knows((string)$key) && is_array($record[$key]) && preg_grep('/^' . preg_quote((string)$key, '/') . '$/iu', $read)) {
                unset($record[$key]);
            }
        }

        return $record;
    }

    /**
     * Their value by name: the field so named, else a dotted path into nested data.
     *
     * @param array<string,mixed> $row
     * @param bool                $many keep every match of a list, not the first
     *
     * @return mixed
     */
    private static function find(array $row, string $name, bool $many)
    {
        $found = self::child($row, $name);
        if ($found !== null || strpos($name, '.') === false) {
            return $found;
        }
        $values = array($row);
        $spread = false;
        foreach (explode('.', $name) as $step) {
            $next = array();
            foreach ($values as $value) {
                if (is_array($value) && $value !== array() && Validator::isList($value)) {
                    $spread = true;
                } else {
                    $value = array($value);
                }
                foreach ($value as $item) {
                    $child = is_array($item) ? self::child($item, $step) : null;
                    if ($child !== null) {
                        $next[] = $child;
                    }
                }
            }
            $values = $next;
        }
        if (!$spread || !$many) {
            return $values[0] ?? null;
        }
        $all = array();
        foreach ($values as $value) {
            $all = array_merge($all, (array)$value);
        }

        return $all;
    }

    /**
     * @param array<mixed> $row
     *
     * @return mixed
     */
    private static function child(array $row, string $name)
    {
        $wanted = mb_strtolower($name);
        foreach ($row as $key => $value) {
            if (mb_strtolower(trim((string)$key)) === $wanted) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $record
     * @param mixed               $value
     */
    private static function set(array &$record, string $name, $value): void
    {
        if ($name === self::DROP || $value === '' || $value === null) {
            return;
        }
        if ($name === 'images' && is_string($value)) {
            // A cell or field holding several addresses, separated by spaces, commas or bars.
            $value = array_values(array_filter(preg_split('/[\s,|]+/', $value), 'strlen'));
        }
        self::put($record, explode('.', $name), $value);
    }

    /**
     * @param array<mixed>      $record
     * @param array<int,string> $path
     */
    private static function remove(array &$record, array $path): void
    {
        $key = array_shift($path);
        if ($path === array()) {
            unset($record[$key]);
        } elseif (isset($record[$key]) && is_array($record[$key])) {
            self::remove($record[$key], $path);
        }
    }

    /**
     * @param array<string,mixed> $record
     * @param array<int,string>   $path
     * @param mixed               $value
     *
     * @return void
     */
    private static function put(array &$record, array $path, $value): void
    {
        $key = array_shift($path);
        if ($path === array()) {
            $record[$key] = $value;

            return;
        }
        if (!isset($record[$key]) || !is_array($record[$key])) {
            $record[$key] = array();
        }
        self::put($record[$key], $path, $value);
    }
}
