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

    private const MAX_PATHS = 100;

    private const MAX_STEPS = 16;

    private const MAX_REPEATS = 50;

    /** Past core's job payload limit, so a record cut here is still refused as too large. */
    private const MAX_RECORD_TEXT = 60001;

    private const NAME = '/^(?:[\p{L}_][\p{L}\p{N}_.\-]*:)?[\p{L}_][\p{L}\p{N}_.\-]*$/u';

    private const OURS = '/^[\p{L}\p{N}_\-]+(?:\.[\p{L}\p{N}_\-]+){0,3}$/u';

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

        $internal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            return self::stream($path, $paths['record'], $paths['fields']);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internal);
        }
    }

    /**
     * @param array<int,string>                                                  $recordSteps
     * @param array<int,array{steps: array<int,string>, attr: ?string, name: string}> $fields
     *
     * @return array{records: array<int,array<string,mixed>>, error: ?string}
     */
    private static function stream(string $path, array $recordSteps, array $fields): array
    {
        $xml = new XMLReader();
        if (!@$xml->open($path, null, LIBXML_NONET)) {
            return self::refused('The feed is not XML.');
        }
        $map     = new Mapping('');
        $records = array();
        $stack   = array();  // depth => array(qualified name, local name)
        $start   = null;     // depth of the open record element
        $values  = array();  // field index => values
        $open    = array();  // text being collected: array(depth, field index, text)
        $size    = 0;
        $closed  = false;

        while (count($records) <= FeedReader::MAX_RECORDS && @$xml->read()) {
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
                $records[] = $map->apply(self::row($fields, $values));
                $start     = null;
            }
        }
        $xml->close();

        // A broken feed must not pass as a short one: the listings it lost would be deactivated.
        if (count($records) <= FeedReader::MAX_RECORDS && (!$closed || FeedReader::brokenXml())) {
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
