<?php
/*
 * This file is part of the Listing Import plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * XML feeds read by the paths a source names, and the hostile ones refused.
 */

require __DIR__ . '/lib/harness.php';
harness_plugin();

use mindstellar\listingimport\Feed\FeedReader;
use mindstellar\listingimport\Feed\XmlFeed;

$dir = sys_get_temp_dir() . '/li-xml-' . getmypid() . '/';
@mkdir($dir);
$read = static function (string $xml, string $mapping) use ($dir): array {
    file_put_contents($dir . 'f.xml', $xml);

    return FeedReader::read($dir . 'f.xml', 'xml', $mapping);
};

harness_section('paths');

$map = "shop/products/product = record\n@id = external_id\ndetails/name = title\ndetails/text = description\n"
    . "details/price = price.amount\ndetails/price/@currency = price.currency\ncity = location.city\nphotos/photo/@src = images\ncover = images";
$xml = '<?xml version="1.0" encoding="UTF-8"?><shop><info><id>not a record</id></info><products>'
    . '<product id="A1"><details><name> Blue bike </name><text><![CDATA[A <b>good</b> bike.]]></text><price currency="EUR">1.234,50</price></details>'
    . '<city>Munich</city><photos><photo src="https://a.example/1.jpg"/><photo src="https://a.example/2,w_10.jpg"/></photos>'
    . '<cover>https://a.example/c.jpg</cover><name>not mapped</name></product>'
    . '<product id="A2"><details><name>Red <em>fast</em> car</name></details></product>'
    . '</products></shop>';
$got = $read($xml, $map);
pin('a record per element, with attributes, nesting and repeated photos', array(
    'external_id' => 'A1',
    'title'       => 'Blue bike',
    'description' => 'A <b>good</b> bike.',
    'price'       => array('amount' => '1.234,50', 'currency' => 'EUR'),
    'location'    => array('city' => 'Munich'),
    'images'      => array('https://a.example/1.jpg', 'https://a.example/2,w_10.jpg', 'https://a.example/c.jpg'),
), $got['records'][0] ?? null);
pin('nothing carries over to the next, and text inside child elements is kept', array('external_id' => 'A2', 'title' => 'Red fast car'), $got['records'][1] ?? null);

$one = '<r><p><n>x</n><img>https://a.example/f,w_1.jpg</img></p><p><n>y</n><img>https://a.example/1.jpg https://a.example/2.jpg</img></p></r>';
$got = $read($one, "p = record\nn = title\nimg = images");
pin('a comma stays part of a single address', array('https://a.example/f,w_1.jpg'), (array)($got['records'][0]['images'] ?? null));
pin('one element holding two addresses is two photos', array('https://a.example/1.jpg', 'https://a.example/2.jpg'), $got['records'][1]['images'] ?? null);

harness_section('namespaces');

$ns = '<rss xmlns:g="http://base.example/ns" xmlns="http://default.example/"><channel>'
    . '<item><g:id>G1</g:id><title>Plain</title><g:title>Google</g:title><g:price g:cur="EUR">5</g:price></item></channel></rss>';
$got = $read($ns, "channel/item = record\ng:id = external_id\ng:title = title\nprice = price.amount\nprice/@cur = price.currency");
pin('a prefix picks that namespace; no prefix matches any', array('external_id' => 'G1', 'title' => 'Google', 'price' => array('amount' => '5', 'currency' => 'EUR')), $got['records'][0] ?? null);

harness_section('hostile and broken feeds');

$m       = "item = record\nid = external_id";
$refused = 'The feed declares a DOCTYPE or an entity; refused.';
pin('an external entity', $refused, $read('<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r><item><id>&x;</id></item></r>', $m)['error']);
pin('a DOCTYPE hidden past the first 4 KB', $refused, $read('<?xml version="1.0"?><!--' . str_repeat(' ', 5000) . '--><!DOCTYPE r [<!ENTITY x "boom">]><r><item><id>&x;</id></item></r>', $m)['error']);
$utf16 = "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r [<!ENTITY x "boom">]><r><item><id>&x;</id></item></r>', 'UTF-16LE', 'UTF-8');
pin('a DOCTYPE in another encoding', $refused, $read($utf16, $m)['error']);
pin('very deep nesting', 'The feed nests more than 32 elements deep.', $read('<r><item><id>1</id>' . str_repeat('<a>', 100) . str_repeat('</a>', 100) . '</item></r>', $m)['error']);
pin('a feed cut off half way is refused whole', 'The feed is not well-formed XML.', $read('<r><item><id>1</id></item><item><id>2</id></item><item><id>', $m)['error']);
pin('not XML at all', 'The feed is not well-formed XML.', $read('nothing here', $m)['error']);
pin('no matching element says so', 'No element in the feed matches the record path.', $read('<r><other/></r>', $m)['error']);

$long = $read('<r><item><id>1</id><d>' . str_repeat('x', 200000) . '</d><e>' . str_repeat('y', 200000) . '</e></item></r>', $m . "\nd = description\ne = title");
$size = strlen((string)json_encode($long['records'][0] ?? array()));
check('a huge record is cut, but stays over the job limit so it is refused', $size > 60000 && $size < 61000, (string)$size);
$two = $read('<r><item><id>1</id><d>' . str_repeat('x', 40000) . '</d><e>' . str_repeat('y', 40000) . '</e></item></r>', $m . "\nd = description\ne = title");
check('the cut is for the record as a whole', strlen((string)json_encode($two['records'][0] ?? array())) < 61000);
$many = $read('<r><item><id>1</id>' . str_repeat('<p>https://a.example/p.jpg</p>', 500) . '</item></r>', $m . "\np = images");
pin('a repeated element is kept at most 50 times', 50, count($many['records'][0]['images'] ?? array()));
pin('a feed over the record limit is refused', 'The feed holds more than 5000 records.', $read('<r>' . str_repeat('<item><id>1</id></item>', 6000) . '</r>', $m)['error']);

harness_section('the mapping itself');

foreach (array(
    'no record line'        => 'id = external_id',
    'no field line'         => 'item = record',
    'XPath predicates'      => "item = record\nid[1] = external_id",
    'a function'            => "item = record\nid/text() = external_id",
    'an empty step'         => "item = record\na//id = external_id",
    'a parent step'         => "item = record\n../id = external_id",
    'two record lines'      => "item = record\nb = record\nid = external_id",
    'a bad field name'      => "item = record\nid = a[b]",
    'a field name too deep' => "item = record\nid = a.b.c.d.e",
    'too many lines'        => "item = record\n" . str_repeat("id = external_id\n", 101),
) as $what => $mapping) {
    check($what . ' is refused', XmlFeed::paths($mapping)['error'] !== null);
}

array_map('unlink', glob($dir . '*'));
@rmdir($dir);

exit(harness_result());
