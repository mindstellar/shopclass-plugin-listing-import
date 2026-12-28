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

use mindstellar\listingimport\Record\FileReader;
use XMLReader;

/**
 * Reads a downloaded feed into records: JSON, NDJSON, CSV, XML or another Shopclass site's RSS.
 */
final class FeedReader
{
    /** The most records one feed may hold. */
    public const MAX_RECORDS = 5000;

    public const CUT_OFF = 'The feed ends early.';

    public const BROKEN_XML = 'The feed is not well-formed XML.';

    public const ENTITY_REFUSED = 'The feed declares a DOCTYPE or an entity; refused.';

    /**
     * @param string $path    the downloaded file
     * @param string $format  json, ndjson, csv, xml or shopclass-rss
     * @param string $mapping field names, as the admin wrote them
     *
     * @return array{records: array<int,array<string,mixed>>, error: ?string, partial?: bool} partial when
     *         the last row may be cut off
     */
    public static function read(string $path, string $format, string $mapping = ''): array
    {
        $map = new Mapping($mapping);
        switch ($format) {
            case 'json':
            case 'ndjson':
                $read = FileReader::read($path);
                if ($read['error'] === null) {
                    $read['records'] = array_map(array($map, 'apply'), $read['records']);
                }
                break;
            case 'csv':
                $read = self::csv($path, $map);
                break;
            case 'xml':
                $read = XmlFeed::read($path, $mapping);
                break;
            case 'shopclass-rss':
                $read = self::rss($path);
                break;
            default:
                return array('records' => array(), 'error' => 'Unknown format ' . $format . '.');
        }
        if ($read['error'] === null && count($read['records']) > self::MAX_RECORDS) {
            return array('records' => array(), 'error' => 'The feed holds more than ' . self::MAX_RECORDS . ' records.');
        }

        return $read;
    }

    /**
     * A header row names the fields; each row after it is a record. The separator is
     * whichever of comma, semicolon, tab or bar the header uses most.
     *
     * @param string  $path
     * @param Mapping $map
     *
     * @return array{records: array<int,array<string,mixed>>, error: ?string}
     */
    private static function csv(string $path, Mapping $map): array
    {
        $opened = self::csvOpen($path);
        if (isset($opened['error'])) {
            return array('records' => array(), 'error' => $opened['error']);
        }
        [$handle, $separator, $header] = $opened['ok'];

        $records = array();
        $lastAt  = 0;
        $last    = array();
        while (true) {
            $at  = (int)ftell($handle);
            $row = fgetcsv($handle, 0, $separator, '"', '');
            if ($row === false) {
                break;
            }
            if ($row === array(null) || count(array_filter($row, static fn ($cell) => trim((string)$cell) !== '')) === 0) {
                continue;
            }
            [$lastAt, $last] = array($at, $row);
            $flat = array();
            foreach ($header as $i => $name) {
                if ($name !== '') {
                    $flat[$name] = trim((string)($row[$i] ?? ''));
                }
            }
            $records[] = $map->apply($flat);
            if (count($records) > self::MAX_RECORDS) {
                break;
            }
        }
        $open    = false;
        $partial = false;
        if (feof($handle) && $records !== array()) {
            fseek($handle, $lastAt);
            $tail = (string)stream_get_contents($handle);
            $open = self::openQuote($tail, $separator);
            // Short of cells and with no line end, the last row may be cut off, or may only
            // leave optional cells out. It is imported, but proves nothing about what follows.
            $partial = count($last) < count($header) && !preg_match('/[\r\n]$/', $tail);
        }
        fclose($handle);
        if ($open) {
            return array('records' => array(), 'error' => self::CUT_OFF);
        }

        return array('records' => $records, 'error' => $records === array() ? 'The feed holds no records.' : null)
            + ($partial ? array('partial' => true) : array());
    }

    /**
     * The column names of a CSV feed, empty when it cannot be read.
     *
     * @return array<int,string>
     */
    public static function csvHeader(string $path): array
    {
        $opened = self::csvOpen($path);
        if (isset($opened['error'])) {
            return array();
        }
        fclose($opened['ok'][0]);

        return array_values(array_filter($opened['ok'][2], 'strlen'));
    }

    /**
     * @return array{ok?: array{0: resource, 1: string, 2: array<int,string>}, error?: string}
     *         the file past its header line, the separator and the header names
     */
    private static function csvOpen(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return array('error' => 'Cannot read the feed.');
        }
        $first = (string)fgets($handle);
        if (strncmp($first, "\xEF\xBB\xBF", 3) === 0) {
            $first = substr($first, 3);
        }
        $counts = array();
        foreach (array(',', ';', "\t", '|') as $separator) {
            $counts[$separator] = substr_count($first, $separator);
        }
        arsort($counts);
        $separator = (string)key($counts);
        $header    = array_map(static fn ($name) => trim((string)$name), str_getcsv(rtrim($first, "\r\n"), $separator, '"', ''));
        // A header line may end in separators; they name no column.
        while ($header !== array() && end($header) === '') {
            array_pop($header);
        }
        if ($header === array()) {
            fclose($handle);

            return array('error' => $first === '' ? 'The file is empty.' : 'The feed has no header row.');
        }

        return array('ok' => array($handle, $separator, $header));
    }

    /** Whether the last row stops inside a quoted cell. */
    private static function openQuote(string $tail, string $separator): bool
    {
        // An open quote swallows the line added after the row.
        $probe = fopen('php://temp', 'w+b');
        fwrite($probe, $tail . "\nend\n");
        rewind($probe);
        $lastRow = array();
        while (($row = fgetcsv($probe, 0, $separator, '"', '')) !== false) {
            $lastRow = $row;
        }
        fclose($probe);

        return $lastRow !== array('end');
    }

    /**
     * Another Shopclass site's RSS feed. Each item's guid is its external id, so the same
     * listing keeps its id from one fetch to the next.
     *
     * A document declaring a DOCTYPE or an entity is refused before it is parsed: that is
     * how external-entity and entity-expansion attacks arrive, and a real feed has neither.
     *
     * @param string $path
     *
     * @return array{records: array<int,array<string,mixed>>, error: ?string}
     */
    private static function rss(string $path): array
    {
        if (self::declaresEntity($path)) {
            return array('records' => array(), 'error' => self::ENTITY_REFUSED);
        }

        $internal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            return self::rssStream($path);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internal);
        }
    }

    /**
     * @return array{records: array<int,array<string,mixed>>, error: ?string}
     */
    private static function rssStream(string $path): array
    {
        $xml = new XMLReader();
        if (!@$xml->open($path, null, LIBXML_NONET | LIBXML_NOBLANKS)) {
            return array('records' => array(), 'error' => 'The feed is not XML.');
        }
        $records = array();
        $isXml   = false;
        $broken  = false;
        $closed  = false;
        while (@$xml->read()) {
            // The check above reads only the start; a DOCTYPE further in is caught here.
            if ($xml->nodeType === XMLReader::DOC_TYPE) {
                $xml->close();

                return array('records' => array(), 'error' => self::ENTITY_REFUSED);
            }
            $isXml  = $isXml || $xml->nodeType === XMLReader::ELEMENT;
            $closed = $closed || self::closesRoot($xml);
            if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'item') {
                continue;
            }
            $outer = $xml->readOuterXml();
            // Asked before the item is parsed, so the reader's errors stay apart from the item's.
            $broken = $broken || self::brokenXml();
            $item   = @simplexml_load_string($outer, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors();
            // An item that gives no id stays as an empty record, to be reported.
            $records[] = ($item === false ? null : self::rssItem($item)) ?? array();
            if (count($records) > self::MAX_RECORDS) {
                break;
            }
        }
        $broken = $broken || self::brokenXml();
        $xml->close();

        if (!$isXml) {
            return array('records' => array(), 'error' => 'The feed is not XML.');
        }
        // A broken feed must not pass as a short one: the listings it lost would be deactivated.
        // Past the record limit the reading stops on purpose, and the feed is refused for its size.
        if (count($records) <= self::MAX_RECORDS && ($broken || !$closed)) {
            return array('records' => array(), 'error' => self::BROKEN_XML);
        }
        if ($records === array()) {
            return array('records' => array(), 'error' => 'The feed holds no items.');
        }

        return array('records' => $records, 'error' => null);
    }

    /**
     * Whether the reader stands where the root element ends. libxml can stop early with only a
     * minor error, so this is what shows a feed was read to its end.
     */
    public static function closesRoot(XMLReader $xml): bool
    {
        return $xml->depth === 0 && ($xml->nodeType === XMLReader::END_ELEMENT
            || ($xml->nodeType === XMLReader::ELEMENT && $xml->isEmptyElement));
    }

    /**
     * Whether libxml has met a parse error, whatever its level. An undeclared namespace prefix
     * (codes 200 to 299) loses nothing, so it does not count.
     */
    public static function brokenXml(): bool
    {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR && ($error->code < 200 || $error->code > 299)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the start of an XML file declares a DOCTYPE or an entity. */
    public static function declaresEntity(string $path): bool
    {
        $head = (string)file_get_contents($path, false, null, 0, 4096);

        return stripos($head, '<!DOCTYPE') !== false || stripos($head, '<!ENTITY') !== false;
    }

    /**
     * @param \SimpleXMLElement $item
     *
     * @return array<string,mixed>|null
     */
    private static function rssItem(\SimpleXMLElement $item): ?array
    {
        $id = trim((string)$item->guid) ?: trim((string)$item->link);
        if ($id === '') {
            return null;
        }
        // Core's feed opens each description with a thumbnail link; the listing's own text follows.
        $description = trim((string)preg_replace('#^\s*<a\b[^>]*>\s*<img\b[^>]*>\s*</a>\s*#i', '', (string)$item->description));

        $record = array(
            'external_id' => mb_substr($id, 0, 191),
            'title'       => trim((string)$item->title),
            'description' => $description,
            'category'    => array('label' => trim((string)$item->category)),
            'source_url'  => trim((string)$item->link),
        );
        $location = array_filter(array(
            'country'   => trim((string)$item->country),
            'region'    => trim((string)$item->region),
            'city'      => trim((string)$item->city),
            'city_area' => trim((string)$item->cityArea),
        ), 'strlen');
        if ($location !== array()) {
            $record['location'] = $location;
        }
        $image = (string)($item->enclosure['url'] ?? '');
        if ($image !== '') {
            $record['images'] = array($image);
        }
        if ($record['category']['label'] === '') {
            unset($record['category']);
        }

        return $record;
    }
}
