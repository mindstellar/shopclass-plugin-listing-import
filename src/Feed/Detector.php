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

use mindstellar\listingimport\Admin\MappingTable;
use mindstellar\listingimport\Record\Validator;

/**
 * Finds what a feed calls its fields, with an example of each, from its first records.
 */
final class Detector
{
    public const RECORDS = 50;

    public const PATHS = 200;

    private const RECORD_CHOICES = 20;

    private const EXAMPLE = 60;

    /** JSON takes up to 100 times its size in memory, so these keep a sample under 64 MB. */
    private const JSON_BYTES = 524288;

    private const FLAT_BYTES = 1048576;

    private const HEADER_BYTES = 32768;

    public const TOO_LARGE = 'The sample is too large to read here. Choose a smaller sample file with a few records.';

    /**
     * The format a file looks to be, keeping the chosen one when it fits.
     */
    public static function format(string $path, string $chosen): string
    {
        $head = ltrim((string)file_get_contents($path, false, null, 0, 65536), "\xEF\xBB\xBF \t\r\n");
        if ($head !== '' && $head[0] === '<') {
            return 'xml';
        }
        if ($head !== '' && ($head[0] === '{' || $head[0] === '[')) {
            // A first line that is a whole object, with another after it, is one record per line.
            $lines = preg_split('/\r\n|\n|\r/', $head, 3);
            if (count($lines) > 1 && $head[0] === '{' && is_array(json_decode($lines[0], true)) && ltrim($lines[1]) !== '') {
                return 'ndjson';
            }

            return $chosen === 'ndjson' ? 'ndjson' : 'json';
        }

        return 'csv';
    }

    /**
     * @param string      $path   the sample file
     * @param string      $format json, ndjson, csv or xml
     * @param string|null $record the XML record element to read, or null to propose one
     *
     * @return array{error: ?string, record: ?string, records: array<int,string>, counts?: array<string,int>,
     *               paths: array<int,array{path: string, example: string, value: string, count: int}>}
     */
    public static function detect(string $path, string $format, ?string $record = null): array
    {
        return $format === 'xml' ? self::xml($path, $record) : self::flat($path, $format);
    }

    /**
     * @return array<string,mixed>
     */
    private static function flat(string $path, string $format): array
    {
        $start = self::start($path, $format);
        if ($start === null) {
            return self::failed(self::TOO_LARGE);
        }
        try {
            return self::names($start, $format);
        } finally {
            if ($start !== $path) {
                @unlink($start);
            }
        }
    }

    /**
     * The file, or a copy of its first lines when it is long; null when it cannot be cut.
     */
    private static function start(string $path, string $format): ?string
    {
        $size = (int)filesize($path);
        if ($format === 'json') {
            return $size > self::JSON_BYTES ? null : $path;
        }
        $most = $format === 'ndjson' ? self::JSON_BYTES : self::FLAT_BYTES;
        $head = (string)file_get_contents($path, false, null, 0, $most);
        if ($format === 'csv' && strcspn($head, "\r\n") > self::HEADER_BYTES) {
            return null;
        }
        if ($size <= $most) {
            return $path;
        }
        $end = strrpos($head, "\n");
        if ($end === false) {
            return null;
        }
        $cut = $path . '.start';

        return file_put_contents($cut, substr($head, 0, $end + 1)) === false ? null : $cut;
    }

    /**
     * @return array<string,mixed>
     */
    private static function names(string $path, string $format): array
    {
        $read = FeedReader::read($path, $format);
        if ($read['error'] !== null) {
            return self::failed($read['error']);
        }
        $found = array();
        // A CSV column with no value in the sample is still a column.
        if ($format === 'csv') {
            foreach (FeedReader::csvHeader($path) as $name) {
                self::note($found, $name, array(), 0);
            }
        }
        foreach (array_slice($read['records'], 0, self::RECORDS) as $record) {
            self::walk($found, $record, '', 0);
        }

        return array('error' => null, 'record' => null, 'records' => array(), 'paths' => array_values($found));
    }

    /**
     * @param array<string,array<string,mixed>> $found
     * @param array<mixed>                      $data
     */
    private static function walk(array &$found, array $data, string $prefix, int $depth): void
    {
        foreach ($data as $key => $value) {
            $key = (string)$key;
            // A dot inside a nested key cannot be told from a step of a path.
            if ($depth > 0 && strpos($key, '.') !== false) {
                continue;
            }
            $path = $prefix . $key;
            if (!is_array($value)) {
                self::note($found, $path, array(is_bool($value) ? ($value ? 'true' : 'false') : (string)$value), 1);
            } elseif ($value !== array() && Validator::isList($value)) {
                $scalars = array_values(array_filter($value, 'is_scalar'));
                if ($scalars !== array()) {
                    self::note($found, $path, array_map('strval', $scalars), count($scalars));
                } elseif ($depth < 3) {
                    foreach (array_slice($value, 0, 10) as $item) {
                        if (is_array($item)) {
                            self::walk($found, $item, $path . '.', $depth + 1);
                        }
                    }
                }
            } elseif ($depth < 3) {
                self::walk($found, $value, $path . '.', $depth + 1);
            }
        }
    }

    /**
     * @param array<string,array<string,mixed>> $found
     * @param array<int,string>                 $values
     */
    private static function note(array &$found, string $path, array $values, int $count): void
    {
        // Such a name cannot be written on a mapping line.
        if ($path === '' || !MappingTable::writable($path)) {
            return;
        }
        $key = 'p' . $path;
        if (!isset($found[$key])) {
            if (count($found) >= self::PATHS) {
                return;
            }
            $found[$key] = array('path' => $path, 'example' => '', 'value' => '', 'count' => 0);
        }
        $first = self::example((string)($values[0] ?? ''));
        if ($found[$key]['example'] === '' && $first !== '') {
            $found[$key]['example'] = $first;
            $found[$key]['value']   = self::value((string)$values[0]);
        }
        $found[$key]['count'] = max($found[$key]['count'], $count);
    }

    /** The whole value, bounded, for checking it against what a record allows. */
    private static function value(string $value): string
    {
        return mb_substr(trim(mb_scrub($value)), 0, 2000);
    }

    private static function example(string $value): string
    {
        $value = trim((string)preg_replace('/\s+/u', ' ', mb_scrub($value)));

        return mb_strlen($value) > self::EXAMPLE ? mb_substr($value, 0, self::EXAMPLE - 1) . '…' : $value;
    }

    /**
     * @return array<string,mixed>
     */
    private static function xml(string $path, ?string $record): array
    {
        $outline = XmlFeed::outline($path);
        if ($outline['error'] !== null) {
            return self::failed($outline['error']);
        }
        $elements = $outline['elements'];
        $choices  = self::recordChoices($elements);
        $counts = array();
        if ($record === null || !isset($elements[$record])) {
            $record = self::match($elements, $record) ?? $choices[0];
        }
        if (!in_array($record, $choices, true)) {
            array_unshift($choices, $record);
        }

        $inside = array();
        foreach ($elements as $key => $element) {
            if ($key !== $record && strncmp($key, $record . '/', strlen($record) + 1) !== 0) {
                continue;
            }
            $relative = $key === $record ? '' : substr($key, strlen($record) + 1);
            if ($relative !== '' && ($element['text'] || (!$element['parent'] && $element['attrs'] === array()))) {
                $inside[] = $relative;
            }
            foreach (array_keys($element['attrs']) as $attr) {
                $inside[] = ($relative === '' ? '' : $relative . '/') . '@' . $attr;
            }
        }
        $inside = array_values(array_filter($inside, static fn ($p) => MappingTable::writable($p)
            && XmlFeed::paths("r = record\n" . $p . ' = x')['error'] === null));
        $inside = array_slice($inside, 0, XmlFeed::MAX_PATHS - 1);

        // A root with nothing in it.
        if ($inside === array() && count($elements) === 1) {
            return self::failed('The feed holds no records.');
        }

        $found = array();
        if ($inside !== array()) {
            $mapping = $record . " = record\n";
            foreach ($inside as $i => $p) {
                $mapping .= $p . ' = p' . $i . "\n";
            }
            $sample = XmlFeed::sample($path, $mapping, self::RECORDS);
            if ($sample['error'] !== null) {
                return self::failed($sample['error']);
            }
            foreach ($inside as $i => $p) {
                $value = '';
                $count = 0;
                foreach ($sample['records'] as $values) {
                    $value = $value !== '' ? $value : self::value((string)($values[$i][0] ?? ''));
                    $count = max($count, count($values[$i] ?? array()));
                }
                $found[] = array('path' => $p, 'example' => self::example($value), 'value' => $value, 'count' => $count);
            }
        }

        foreach ($choices as $choice) {
            $counts[$choice] = $elements[$choice]['count'];
        }

        return array('error' => null, 'record' => $record, 'records' => $choices, 'counts' => $counts, 'paths' => $found);
    }

    /**
     * The element path a written record line means, as XmlFeed matches it: by its last steps.
     *
     * @param array<string,array<string,mixed>> $elements
     */
    private static function match(array $elements, ?string $record): ?string
    {
        if ($record === null || $record === '') {
            return null;
        }
        foreach (array_keys($elements) as $key) {
            if (XmlFeed::means($record, (string)$key, true)) {
                return (string)$key;
            }
        }

        return null;
    }

    /**
     * Elements that could hold one record each, the likeliest first: the repeating element with
     * the most in it, or one repeating inside it that looks more like a listing.
     *
     * @param array<string,array<string,mixed>> $elements
     *
     * @return array<int,string>
     */
    private static function recordChoices(array $elements): array
    {
        $scores = array();
        foreach ($elements as $key => $element) {
            $key = (string)$key;
            if (strpos($key, '/') === false || (!$element['parent'] && $element['attrs'] === array())) {
                continue;
            }
            $fields = count($element['attrs']);
            foreach ($elements as $other => $_) {
                if (strncmp((string)$other, $key . '/', strlen($key) + 1) === 0) {
                    $fields++;
                }
            }
            $scores[$key] = $element['count'] * $fields;
        }
        $top = array();
        foreach ($scores as $key => $score) {
            if ($elements[$key]['count'] > 1) {
                $top[$key] = $score;
            }
        }
        // Of a repeating element and one inside it, only one holds the listings.
        foreach (array_keys($top) as $outer) {
            foreach (array_keys($top) as $inner) {
                if (isset($top[$outer], $top[$inner]) && strncmp((string)$inner, $outer . '/', strlen((string)$outer) + 1) === 0) {
                    unset($top[self::isListing($elements, (string)$inner, (string)$outer) ? $outer : $inner]);
                }
            }
        }
        arsort($top);
        // A feed of one record: the element just under the root with the most in it.
        $rest = $scores;
        arsort($rest);
        $choices = array_keys($top + $rest);
        if ($choices === array()) {
            $choices = array((string)array_key_first($elements));
        }

        return array_slice(array_map('strval', $choices), 0, self::RECORD_CHOICES);
    }

    /**
     * Whether an element repeating inside another is the listing: a car in a dealer is, a photo
     * in an advert is not.
     *
     * @param array<string,array<string,mixed>> $elements
     */
    private static function isListing(array $elements, string $inner, string $outer): bool
    {
        if (preg_match('/(image|photo|picture|img|media|file|variant|option|attribute|feature|tag|categor)[^\/]*$/i', $inner)) {
            return false;
        }
        $mine   = self::ownFields($elements, $inner, '');
        $theirs = self::ownFields($elements, $outer, $inner);
        $named  = static fn (array $names) => preg_grep('/(^|:|@)(id|sku|guid|ref|reference)$/i', $names) !== array()
            && preg_grep('/(^|:)(title|name|headline)$/i', $names) !== array();

        $titled = preg_grep('/(^|:)(title|name|headline)$/i', $mine) !== array();

        return ($titled && count($mine) > count($theirs)) || ($named($mine) && !$named($theirs));
    }

    /**
     * The leaf elements and attributes of an element, less those under $without.
     *
     * @param array<string,array<string,mixed>> $elements
     *
     * @return array<int,string>
     */
    private static function ownFields(array $elements, string $of, string $without): array
    {
        $fields = array();
        foreach ($elements as $key => $element) {
            $key = (string)$key;
            if (($key !== $of && strncmp($key, $of . '/', strlen($of) + 1) !== 0)
                || ($without !== '' && ($key === $without || strncmp($key, $without . '/', strlen($without) + 1) === 0))
            ) {
                continue;
            }
            if ($key !== $of && !$element['parent']) {
                $fields[] = substr($key, strlen($of) + 1);
            }
            foreach (array_keys($element['attrs']) as $attr) {
                $fields[] = '@' . $attr;
            }
        }

        return $fields;
    }

    /**
     * @return array<string,mixed>
     */
    private static function failed(string $error): array
    {
        return array('error' => $error, 'record' => null, 'records' => array(), 'paths' => array());
    }
}
