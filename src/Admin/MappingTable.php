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

namespace mindstellar\listingimport\Admin;

use mindstellar\listingimport\Feed\Mapping;
use mindstellar\listingimport\Feed\XmlFeed;
use mindstellar\listingimport\Record\Validator;

/**
 * The field table's rules: which of our fields there are, what a feed's names most likely
 * mean, and how a choice is written back into the mapping text. The text stays the only
 * stored form, so lines the table does not know are left as they are.
 */
final class MappingTable
{
    public const RECORD = 'record';

    /**
     * Our field => the names feeds use for it, lower case with punctuation taken out.
     *
     * @var array<string,array<int,string>>
     */
    private const GUESSES = array(
        'external_id'        => array('externalid', 'id', 'sku', 'guid', 'productid', 'listingid', 'itemid', 'adid', 'reference', 'ref'),
        'title'              => array('title', 'headline', 'name', 'productname', 'subject'),
        'description'        => array('description', 'desc', 'longdescription', 'body', 'text', 'details', 'content', 'summary'),
        'price.amount'       => array('priceamount', 'amount', 'price', 'cost', 'saleprice'),
        'price.currency'     => array('pricecurrency', 'currency', 'currencycode'),
        'category'           => array('category', 'categoryname', 'productcategory', 'producttype'),
        'location.country'   => array('locationcountry', 'country', 'countrycode'),
        'location.region'    => array('locationregion', 'region', 'state', 'province', 'county'),
        'location.city'      => array('locationcity', 'city', 'town', 'locality'),
        'location.city_area' => array('locationcityarea', 'cityarea', 'district', 'neighborhood', 'neighbourhood', 'suburb'),
        'location.address'   => array('locationaddress', 'address', 'street', 'streetaddress'),
        'location.zip'       => array('locationzip', 'zip', 'zipcode', 'postcode', 'postalcode'),
        'location.lat'       => array('locationlat', 'latitude', 'lat'),
        'location.lng'       => array('locationlng', 'longitude', 'lng', 'lon', 'long'),
        'contact.name'       => array('contactname', 'sellername', 'dealername', 'agentname', 'seller', 'contact'),
        'contact.email'      => array('contactemail', 'selleremail', 'email'),
        'contact.phone'      => array('contactphone', 'sellerphone', 'phone', 'telephone', 'tel', 'mobile'),
        'images'             => array('images', 'image', 'photos', 'photo', 'imageurl', 'imagelink', 'additionalimagelink', 'pictures', 'picture', 'img', 'enclosure'),
        'source_url'         => array('sourceurl', 'url', 'link', 'permalink', 'producturl'),
        'published_at'       => array('publishedat', 'published', 'pubdate', 'datecreated', 'createdat', 'date'),
        'expires_at'         => array('expiresat', 'expires', 'expiry', 'expirydate', 'expirationdate', 'validuntil'),
    );

    private const REQUIRED = array('external_id', 'title', 'description');

    /** Parents whose "name" or "title" is about someone or something else. */
    private const OTHERS = array('seller', 'contact', 'dealer', 'agent', 'owner', 'category', 'brand', 'location', 'image', 'photo', 'channel');

    /**
     * @return array<string,array{label: string, required: bool}>
     */
    public static function fields(): array
    {
        $labels = array(
            'external_id'        => __('ID (unique per listing)', 'listing-import'),
            'title'              => __('Title', 'listing-import'),
            'description'        => __('Description', 'listing-import'),
            'price.amount'       => __('Price', 'listing-import'),
            'price.currency'     => __('Currency', 'listing-import'),
            'category'           => __('Category', 'listing-import'),
            'location.country'   => __('Country', 'listing-import'),
            'location.region'    => __('Region or state', 'listing-import'),
            'location.city'      => __('City', 'listing-import'),
            'location.city_area' => __('City area', 'listing-import'),
            'location.address'   => __('Street address', 'listing-import'),
            'location.zip'       => __('Postcode', 'listing-import'),
            'location.lat'       => __('Latitude', 'listing-import'),
            'location.lng'       => __('Longitude', 'listing-import'),
            'contact.name'       => __('Contact name', 'listing-import'),
            'contact.email'      => __('Contact e-mail', 'listing-import'),
            'contact.phone'      => __('Contact phone', 'listing-import'),
            'images'             => __('Photos', 'listing-import'),
            'source_url'         => __('Link to the listing', 'listing-import'),
            'published_at'       => __('Date published', 'listing-import'),
            'expires_at'         => __('Date it expires', 'listing-import'),
        );
        $fields = array();
        foreach (array_keys(self::GUESSES) as $name) {
            $fields[$name] = array('label' => $labels[$name], 'required' => in_array($name, self::REQUIRED, true));
        }

        return $fields;
    }

    /**
     * The likeliest source for each field, from the feed's own names. A source is used once.
     *
     * @param array<int,string> $paths
     *
     * @return array<string,string> field => path
     */
    public static function guess(array $paths): array
    {
        $names = array();
        foreach (array_filter($paths, array(self::class, 'writable')) as $path) {
            $steps = preg_split('#[./]#', $path);
            $steps = array_map(static fn ($s) => (string)preg_replace('/^.*:|[^\p{L}\p{N}]/u', '', mb_strtolower($s)), $steps);
            $last  = (string)array_pop($steps);
            $above = (string)end($steps);
            // "photo/@src" says photo.
            if (in_array($last, array('src', 'url', 'href'), true) && $above !== '') {
                $last  = $above;
                $above = (string)(count($steps) > 1 ? $steps[count($steps) - 2] : '');
                array_pop($steps);
            }
            $full = implode('', $steps) . $last;
            // The plain "name" of a seller or a category is not the listing's.
            if (in_array($above, self::OTHERS, true) && in_array($last, array('id', 'name', 'title'), true)) {
                $last = '';
            }
            $names[] = array('path' => $path, 'full' => $full, 'last' => $last, 'depth' => count($steps));
        }
        usort($names, static fn ($a, $b) => $a['depth'] <=> $b['depth']);

        $guess = array();
        foreach (array('full', 'last') as $by) {
            foreach (self::GUESSES as $field => $aliases) {
                if (isset($guess[$field])) {
                    continue;
                }
                foreach ($aliases as $alias) {
                    foreach ($names as $name) {
                        if ($name[$by] === $alias && !in_array($name['path'], $guess, true)) {
                            $guess[$field] = $name['path'];
                            continue 3;
                        }
                    }
                }
            }
        }

        return $guess;
    }

    /**
     * What each field is read from, as the text and the format have it.
     *
     * @param array<int,string> $paths the feed's names; outside XML a field whose own name is
     *                                 among them is read without a line
     *
     * @return array<string,string> field => source, '' for none
     */
    public static function current(string $text, string $format, array $paths = array()): array
    {
        $lines   = Mapping::pairs($text);
        $current = array();
        foreach (array_keys(self::GUESSES) as $field) {
            $current[$field] = self::line($lines, $field);
        }
        if ($format === 'xml') {
            return $current;
        }
        foreach ($current as $field => $source) {
            // "+name" reads "name", unless a column is really called that.
            if (strlen($source) > 1 && $source[0] === Mapping::COPY && self::find($paths, $source) === null) {
                $current[$field] = substr($source, 1);
            } elseif ($source === '' && self::byName($lines, $paths, $field)) {
                $current[$field] = (string)self::find($paths, $field);
            }
        }

        return $current;
    }

    /**
     * Where the table starts after reading a feed: what the text says, else a guess. Guesses
     * are written into the text, so what is shown is what a save stores. What the text already
     * says is never replaced, unless the admin picked another record element.
     *
     * @param array<int,string>    $paths
     * @param string|null          $record the XML record element read
     * @param array<string,string> $values path => a value from the feed, to check guesses with
     * @param bool                 $picked the admin chose the record element just now
     *
     * @return string the text
     */
    public static function propose(string $text, string $format, array $paths, ?string $record, array $values = array(), bool $picked = false): string
    {
        if ($format === 'xml' && $record !== null) {
            $written = self::record($text);
            if ($written === null) {
                $text = self::setRecord($text, $record);
            } elseif (!XmlFeed::means($written, $record, true)) {
                // A saved record element that this sample lacks stays, and so do its paths.
                if (!$picked) {
                    return $text;
                }
                $text = self::setRecord(self::without($text, $paths), $record);
            }
        }
        $current = self::current($text, $format, $paths);
        $used    = array_filter($current);
        foreach (self::guess($paths) as $field => $path) {
            if ($current[$field] !== '' || self::dropped($text, $field) || !self::accepts($field, (string)($values[$path] ?? ''))) {
                continue;
            }
            foreach ($used as $source) {
                if ($source === $path || ($format === 'xml' && XmlFeed::means($source, $path))) {
                    continue 2;
                }
            }
            $text   = self::set($text, $format, $field, $path, $paths);
            $used[] = $path;
        }

        return $text;
    }

    /** Whether a record would be accepted with this value in this field. */
    public static function accepts(string $field, string $value): bool
    {
        if ($value === '') {
            return true;
        }
        $record = (new Mapping('value = ' . $field))->apply(array('value' => $value));
        foreach (array_keys(Validator::check($record)['errors']) as $at) {
            if ($at === $field || strncmp($at, $field . '.', strlen($field) + 1) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * The text with the table's changes. A field the admin also changed in the text keeps what
     * the text says.
     *
     * @param string              $text    the text box as posted
     * @param string              $base    the text the table was drawn from
     * @param array<string,mixed> $choices field => chosen source
     * @param array<string,mixed> $was     field => the source the table showed
     * @param array<int,string>   $paths
     */
    public static function merge(string $text, string $base, string $format, array $choices, array $was, array $paths): string
    {
        $typed  = Mapping::pairs($text);
        $before = Mapping::pairs($base);
        foreach (array_keys(self::GUESSES) as $field) {
            $choice = $choices[$field] ?? null;
            if (!is_string($choice) || $choice === ($was[$field] ?? '') || !self::writable($choice)
                || self::line($typed, $field) !== self::line($before, $field)
            ) {
                continue;
            }
            $text = self::set($text, $format, $field, $choice, $paths);
        }

        return $text;
    }

    /**
     * The labels of the required fields a submitted table and text leave without a source.
     *
     * @param array<string,mixed> $choices
     *
     * @return array<int,string>
     */
    public static function missing(string $text, array $choices): array
    {
        $lines   = Mapping::pairs($text);
        $missing = array();
        foreach (self::fields() as $field => $about) {
            if ($about['required'] && ($choices[$field] ?? '') === '' && self::line($lines, $field) === '') {
                $missing[] = $about['label'];
            }
        }

        return $missing;
    }

    /** The XML record element the text names, or null. */
    public static function record(string $text): ?string
    {
        $record = self::line(Mapping::pairs($text), self::RECORD);

        return $record === '' ? null : trim($record, '/');
    }

    private static function setRecord(string $text, string $record): string
    {
        $rest = self::filter($text, static fn (array $pair) => $pair[1] !== self::RECORD);

        return trim($record . ' = ' . self::RECORD . "\n" . $rest);
    }

    /**
     * The text less the table's lines whose path the record element lacks. The id's line stays:
     * another id would import every listing again.
     *
     * @param array<int,string> $paths
     */
    private static function without(string $text, array $paths): string
    {
        return self::filter($text, static function (array $pair) use ($paths) {
            if (!isset(self::GUESSES[$pair[1]]) || $pair[1] === 'external_id') {
                return true;
            }
            foreach ($paths as $path) {
                if (XmlFeed::means($pair[0], $path)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Whether a field is read from the name the feed shares with it: no line renames it.
     *
     * @param array<int,array{0: string, 1: string}> $lines
     * @param array<int,string>                      $paths
     */
    private static function byName(array $lines, array $paths, string $field): bool
    {
        foreach ($lines as [$theirs]) {
            if (mb_strtolower($theirs) === $field || mb_strtolower($theirs) === Mapping::COPY . $field) {
                return false;
            }
        }

        return self::find($paths, $field) !== null;
    }

    private static function dropped(string $text, string $field): bool
    {
        foreach (Mapping::pairs($text) as [$theirs, $ours]) {
            if ($ours === Mapping::DROP && ltrim(mb_strtolower($theirs), Mapping::COPY) === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * Point one field at a source, or at nothing.
     *
     * @param array<int,string> $paths
     */
    private static function set(string $text, string $format, string $field, string $source, array $paths): string
    {
        $flat  = $format !== 'xml';
        $own   = $flat && self::find($paths, $field) !== null;
        $lines = $text === '' ? array() : preg_split('/\r\n|\n|\r/', $text);
        $at    = null;
        foreach ($lines as $i => $line) {
            $pair = Mapping::pair($line);
            if ($pair === null) {
                continue;
            }
            // "name = -" lines are replaced by the choice that concerns that name.
            if ($pair[1] === Mapping::DROP && in_array(ltrim(mb_strtolower($pair[0]), Mapping::COPY), array($field, mb_strtolower($source)), true)) {
                unset($lines[$i]);
            } elseif ($pair[1] === $field) {
                // Photos may come from several places: only the first is the table's.
                if ($at === null) {
                    $at = $i;
                    unset($lines[$i]);
                } elseif ($field !== 'images' || $source === '') {
                    unset($lines[$i]);
                }
            }
        }
        // Their names that a plain line already sends somewhere.
        $renamed = array();
        foreach ($lines as $line) {
            $pair = Mapping::pair($line);
            if ($pair !== null) {
                $renamed[mb_strtolower($pair[0])] = true;
            }
        }
        $new    = array();
        $nested = static fn (string $name) => $format !== 'csv' && strpos($name, '.') !== false;
        $free   = $own && !isset($renamed[$field]);
        $same   = mb_strtolower($source) === $field;
        if ($source !== '' && !$flat) {
            $new[] = $source . ' = ' . $field;
        } elseif ($source !== '' && $same) {
            // Read by its own name, unless a line took the name elsewhere.
            if (isset($renamed[$field])) {
                $new[] = Mapping::COPY . $source . ' = ' . $field;
            }
        } elseif ($source !== '') {
            // A name with another use is copied, so that use stays.
            $lower = mb_strtolower($source);
            $copy  = $nested($source) || isset($renamed[$lower]) || (isset(self::GUESSES[$lower]) && self::find($paths, $source) !== null);
            $new[] = ($copy ? Mapping::COPY : '') . $source . ' = ' . $field;
            // The feed's own column of this name must not compete with the choice.
            if ($free) {
                $new[] = ($nested($field) ? Mapping::COPY : '') . $field . ' = ' . Mapping::DROP;
            }
        } elseif ($free) {
            $new[] = ($nested($field) ? Mapping::COPY : '') . $field . ' = ' . Mapping::DROP;
        }
        if ($new !== array()) {
            $lines = array_values($lines);
            $to    = 0;
            foreach (preg_split('/\r\n|\n|\r/', $text) as $i => $line) {
                if ($i === $at) {
                    break;
                }
                $to += in_array($line, $lines, true) ? 1 : 0;
            }
            array_splice($lines, $at === null ? count($lines) : $to, 0, $new);
        }

        return implode("\n", $lines);
    }

    /**
     * Whether a name from the feed can stand on a mapping line: nothing that reads as markup,
     * a new line or a second "=", written plainly or as an entity.
     */
    public static function writable(string $source): bool
    {
        $plain = html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return strlen($source) <= 200 && $source === trim($source) && preg_match('/[<>=\p{Cc}]/u', $plain) === 0;
    }

    /**
     * @param array<int,array{0: string, 1: string}> $lines
     */
    private static function line(array $lines, string $field): string
    {
        foreach ($lines as [$theirs, $ours]) {
            if ($ours === $field) {
                return $theirs;
            }
        }

        return '';
    }

    /**
     * @param array<int,string> $paths
     */
    private static function find(array $paths, string $name): ?string
    {
        foreach ($paths as $path) {
            if (mb_strtolower($path) === mb_strtolower($name)) {
                return $path;
            }
        }

        return null;
    }

    private static function filter(string $text, callable $keep): string
    {
        return implode("\n", array_filter(preg_split('/\r\n|\n|\r/', $text), static function ($line) use ($keep) {
            $pair = Mapping::pair($line);

            return $pair === null || $keep($pair);
        }));
    }
}
