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

use XMLReader;

/**
 * Any XML feed: the mapping names the element that holds one record and, per field, a path
 * inside it. The file is streamed once; only the mapped values are kept.
 *
 *   shop/product = record
 *   @id = external_id
 *   details/name = title
 *   photos/photo/@src = images
 *
 * A path is element names joined by "/", optionally ending in "@attribute". A name without a
 * prefix matches any namespace; "g:price" matches that prefix only.
 */
final class XmlFeed
{
    /** The mapping's own name for the repeating element. */
    public const RECORD = 'record';

    public const MAX_DEPTH = 32;

    public const SAMPLE_NODES = 500000;

    public const SAMPLE_SECONDS = 5.0;

    public const MAX_PATHS = 100;

    private const OUTLINE_ELEMENTS = 20000;

    private const OUTLINE_PATHS = 500;

    private const MAX_STEPS = 16;

    private const MAX_REPEATS = 50;

    /** Past core's job payload limit, so a record cut here is still refused as too large. */
    private const MAX_RECORD_TEXT = 60001;

    public const NAME = '/^(?:[\p{L}_][\p{L}\p{N}_.\-]*:)?[\p{L}_][\p{L}\p{N}_.\-]*$/u';

    private const OURS = '/^[\p{L}\p{N}_\-]+(?:\.[\p{L}\p{N}_\-]+){0,3}$/u';

    /**
     * Whether a written path means an element path found in a feed, as reading does: a step
     * with no prefix matches any.
     *
     * @param bool $end the written path need only be the last steps, as a record line is
     */
    public static function means(string $written, string $found, bool $end = false): bool
    {
        $steps = explode('/', trim($written, '/'));
        $names = explode('/', $found);
        if ($end && count($names) > count($steps)) {
            $names = array_slice($names, -count($steps));
        }
        if (count($steps) !== count($names)) {
            return false;
        }
        foreach ($steps as $i => $step) {
            $name = $names[$i];
            if (strpos($step, ':') === false) {
                $at   = $name !== '' && $name[0] === '@' ? '@' : '';
                $name = $at . preg_replace('/^@?(?:[^:]*:)?/', '', $name);
            }
            if ($step !== $name) {
                return false;
            }
        }

        return true;
    }

    /**
     * The mapping as paths, or why it cannot be used.
     *
     * @param string $mapping
     *
     * @return array{record: array<int,string>, fields: array<int,array{steps: array<int,string>, attr: ?string, name: string}>, error: ?string}
     */
    public static function paths(string $mapping): array
    {
        $record = array();
        $fields = array();
        $fail   = static fn (string $why): array => array('record' => array(), 'fields' => array(), 'error' => $why);
        $pairs  = Mapping::pairs($mapping);
        if (count($pairs) > self::MAX_PATHS) {
            return $fail('More than ' . self::MAX_PATHS . ' field lines.');
        }
        foreach ($pairs as [$path, $name]) {
            $steps = explode('/', trim($path, '/'));
            $attr  = null;
            $last  = (string)end($steps);
            if ($last !== '' && $last[0] === '@') {
                $attr = substr($last, 1);
                array_pop($steps);
            }
            if (count($steps) > self::MAX_STEPS || ($attr !== null && preg_match(self::NAME, $attr) !== 1)
                || count(preg_grep(self::NAME, $steps)) !== count($steps) || ($steps === array() && $attr === null)
            ) {
                return $fail('Not a path: ' . $path);
            }
            if ($name === self::RECORD) {
                if ($attr !== null || $record !== array()) {
                    return $fail('Name the record element once, with no attribute.');
                }
                $record = $steps;
                continue;
            }
            if (preg_match(self::OURS, $name) !== 1) {
                return $fail('Not a field name: ' . $name);
            }
            $fields[] = array('steps' => $steps, 'attr' => $attr, 'name' => $name);
        }
        if ($record === array()) {
            return $fail('Add a line naming the record element, such as "products/product = record".');
        }
        if ($fields === array()) {
            return $fail('Add a line for each field to read, such as "name = title".');
        }

        return array('record' => $record, 'fields' => $fields, 'error' => null);
    }

    /**
     * @param string $path    the downloaded file
     * @param string $mapping
     *
     * @return array{records: array<int,array<string,mixed>>, error: ?string}
     */
    public static function read(string $path, string $mapping): array
    {
        $paths = self::paths($mapping);
        if ($paths['error'] !== null) {
            return self::refused($paths['error']);
        }
        if (FeedReader::declaresEntity($path)) {
            return self::refused(FeedReader::ENTITY_REFUSED);
        }

        $map = new Mapping('');

        return self::quietly(static fn () => self::stream(
            $path,
            $paths['record'],
            $paths['fields'],
            static fn (array $values) => $map->apply(self::row($paths['fields'], $values)),
            FeedReader::MAX_RECORDS
        ));
    }

    /**
     * The first records' raw values, every match of every path, for showing what a feed holds.
     *
     * @param string $mapping a record line and field lines
     *
     * @return array{records: array<int,array<int,array<int,string>>>, error: ?string} per record,
     *         field line index => values
     */
    public static function sample(string $path, string $mapping, int $limit, float $seconds = self::SAMPLE_SECONDS): array
    {
        $paths = self::paths($mapping);
        if ($paths['error'] !== null) {
            return self::refused($paths['error']);
        }

        return self::quietly(static fn () => self::stream($path, $paths['record'], $paths['fields'], static fn (array $values) => $values, $limit - 1, $seconds));
    }

    /**
     * Every element path in the start of a feed, from the root.
     *
     * @return array{elements: array<string,array{count: int, parent: bool, text: bool, attrs: array<string,true>}>, error: ?string}
     */
    public static function outline(string $path): array
    {
        if (FeedReader::declaresEntity($path)) {
            return array('elements' => array(), 'error' => FeedReader::ENTITY_REFUSED);
        }

        return self::quietly(static function () use ($path): array {
            $xml = new XMLReader();
            if (!@$xml->open($path, null, LIBXML_NONET)) {
                return array('elements' => array(), 'error' => 'The feed is not XML.');
            }
            $elements = array();
            $stack    = array();
            $seen     = 0;
            while ($seen < self::OUTLINE_ELEMENTS && @$xml->read()) {
                if ($xml->nodeType === XMLReader::DOC_TYPE) {
                    $xml->close();

                    return array('elements' => array(), 'error' => FeedReader::ENTITY_REFUSED);
                }
                if ($xml->nodeType === XMLReader::TEXT || $xml->nodeType === XMLReader::CDATA) {
                    $key = implode('/', array_slice($stack, 0, $xml->depth));
                    if (isset($elements[$key])) {
                        $elements[$key]['text'] = true;
                    }
                    continue;
                }
                if ($xml->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($xml->depth >= self::MAX_DEPTH) {
                    $xml->close();

                    return array('elements' => array(), 'error' => 'The feed nests more than ' . self::MAX_DEPTH . ' elements deep.');
                }
                $seen++;
                array_splice($stack, $xml->depth);
                $parent          = implode('/', $stack);
                $stack[]         = $xml->name;
                $key             = implode('/', $stack);
                if (!isset($elements[$key])) {
                    if (count($elements) >= self::OUTLINE_PATHS) {
                        continue;
                    }
                    $elements[$key] = array('count' => 0, 'parent' => false, 'text' => false, 'attrs' => array());
                }
                $elements[$key]['count']++;
                if (isset($elements[$parent])) {
                    $elements[$parent]['parent'] = true;
                }
                while ($xml->moveToNextAttribute()) {
                    if ($xml->name !== 'xmlns' && $xml->prefix !== 'xmlns' && count($elements[$key]['attrs']) < 50) {
                        $elements[$key]['attrs'][$xml->name] = true;
                    }
                }
                $xml->moveToElement();
            }
            // Stopping at the limit says nothing about the rest of the file.
            $broken = $seen < self::OUTLINE_ELEMENTS && FeedReader::brokenXml();
            $xml->close();
            if ($broken || $elements === array()) {
                return array('elements' => array(), 'error' => FeedReader::BROKEN_XML);
            }

            return array('elements' => $elements, 'error' => null);
        });
    }

    /**
     * Run with libxml's errors collected, not printed.
     *
     * @return array<string,mixed>
     */
    private static function quietly(callable $read): array
    {
        $internal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            return $read();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internal);
        }
    }

    /**
     * @param array<int,string>                                                  $recordSteps
     * @param array<int,array{steps: array<int,string>, attr: ?string, name: string}> $fields
     *
     * @param callable $shape what one record's values become
     * @param int      $limit stop once there are more records than this
     *
     * @return array{records: array<int,mixed>, error: ?string}
     */
    private static function stream(string $path, array $recordSteps, array $fields, callable $shape, int $limit, ?float $seconds = null): array
    {
        $xml = new XMLReader();
        if (!@$xml->open($path, null, LIBXML_NONET)) {
            return self::refused('The feed is not XML.');
        }
        $records = array();
        $stack   = array();  // depth => array(qualified name, local name)
        $start   = null;     // depth of the open record element
        $values  = array();  // field index => values
        $open    = array();  // text being collected: array(depth, field index, text)
        $size    = 0;
        $closed  = false;
        $nodes   = 0;
        $until   = $seconds === null ? null : microtime(true) + $seconds;

        while (count($records) <= $limit && @$xml->read()) {
            // A sample is for the form, which must answer.
            if ($until !== null && (++$nodes > self::SAMPLE_NODES || ($nodes % 1000 === 0 && microtime(true) > $until))) {
                $xml->close();

                return self::refused(Detector::TOO_LARGE);
            }
            $type   = $xml->nodeType;
            $depth  = $xml->depth;
            $closed = $closed || FeedReader::closesRoot($xml);
            if ($type === XMLReader::DOC_TYPE) {
                $xml->close();

                return self::refused(FeedReader::ENTITY_REFUSED);
            }
            if ($type === XMLReader::ELEMENT) {
                if ($depth >= self::MAX_DEPTH) {
                    $xml->close();

                    return self::refused('The feed nests more than ' . self::MAX_DEPTH . ' elements deep.');
                }
                array_splice($stack, $depth);
                $stack[$depth] = array($xml->name, $xml->localName);
                $empty         = $xml->isEmptyElement;
                if ($start === null) {
                    $from = $depth + 1 - count($recordSteps);
                    if ($from < 0 || !self::matches($recordSteps, array_slice($stack, $from))) {
                        continue;
                    }
                    [$start, $values, $open, $size] = array($depth, array(), array(), 0);
                }
                $inside = array_slice($stack, $start + 1);
                foreach ($fields as $i => $field) {
                    if (!self::matches($field['steps'], $inside)) {
                        continue;
                    }
                    if ($field['attr'] === null) {
                        $open[] = array($depth, $i, '');
                        continue;
                    }
                    $value = self::attribute($xml, $field['attr']);
                    if ($value !== null) {
                        self::keep($values, $i, $value, $size);
                    }
                }
                if (!$empty) {
                    continue;
                }
                $type = XMLReader::END_ELEMENT;
            }
            if ($start === null) {
                continue;
            }
            if ($type === XMLReader::TEXT || $type === XMLReader::CDATA
                || $type === XMLReader::WHITESPACE || $type === XMLReader::SIGNIFICANT_WHITESPACE
            ) {
                foreach ($open as $n => $collector) {
                    if (strlen($collector[2]) < self::MAX_RECORD_TEXT) {
                        $open[$n][2] .= substr($xml->value, 0, self::MAX_RECORD_TEXT);
                    }
                }
                continue;
            }
            if ($type !== XMLReader::END_ELEMENT) {
                continue;
            }
            while ($open !== array() && end($open)[0] === $depth) {
                [, $i, $text] = array_pop($open);
                self::keep($values, $i, $text, $size);
            }
            if ($depth === $start) {
                $records[] = $shape($values);
                $start     = null;
            }
        }
        $xml->close();

        // A broken feed must not pass as a short one: the listings it lost would be deactivated.
        if (count($records) <= $limit && (!$closed || FeedReader::brokenXml())) {
            return self::refused(FeedReader::BROKEN_XML);
        }
        if ($records === array()) {
            return self::refused('No element in the feed matches the record path.');
        }

        return array('records' => $records, 'error' => null);
    }

    /**
     * @param array<int,string>                  $steps
     * @param array<int,array{0:string,1:string}> $names
     */
    private static function matches(array $steps, array $names): bool
    {
        if (count($steps) !== count($names)) {
            return false;
        }
        foreach (array_values($names) as $i => [$qualified, $local]) {
            if ($steps[$i] !== (strpos($steps[$i], ':') === false ? $local : $qualified)) {
                return false;
            }
        }

        return true;
    }

    private static function attribute(XMLReader $xml, string $wanted): ?string
    {
        $found = null;
        $more  = $xml->moveToFirstAttribute();
        while ($more && $found === null) {
            if ($wanted === (strpos($wanted, ':') === false ? $xml->localName : $xml->name) && $xml->prefix !== 'xmlns') {
                $found = $xml->value;
            }
            $more = $xml->moveToNextAttribute();
        }
        $xml->moveToElement();

        return $found;
    }

    /**
     * @param array<int,array<int,string>> $values
     */
    private static function keep(array &$values, int $field, string $value, int &$size): void
    {
        $value = trim($value);
        if ($value === '' || $size >= self::MAX_RECORD_TEXT || count($values[$field] ?? array()) >= self::MAX_REPEATS) {
            return;
        }
        $value            = substr($value, 0, self::MAX_RECORD_TEXT - $size);
        $size            += strlen($value);
        $values[$field][] = $value;
    }

    /**
     * One record's values under our names: every match for photos, the first for the rest.
     *
     * @param array<int,array{name: string}>  $fields
     * @param array<int,array<int,string>>    $values
     *
     * @return array<string,mixed>
     */
    private static function row(array $fields, array $values): array
    {
        $row = array();
        foreach ($fields as $i => $field) {
            if (!isset($values[$i])) {
                continue;
            }
            $name = $field['name'];
            if ($name === 'images') {
                $row[$name] = array_merge($row[$name] ?? array(), $values[$i]);
            } elseif (!isset($row[$name])) {
                $row[$name] = $values[$i][0];
            }
        }
        // One element may hold several addresses, as a CSV cell may. A comma alone is part of an address.
        if (isset($row['images']) && count($row['images']) === 1 && preg_match('#[\s|]|,https?://#', $row['images'][0])) {
            $row['images'] = $row['images'][0];
        }

        return $row;
    }

    /**
     * @return array{records: array<int,array<string,mixed>>, error: string}
     */
    private static function refused(string $why): array
    {
        return array('records' => array(), 'error' => $why);
    }
}
