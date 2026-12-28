<?php
/*
 * This file is part of the Listing Import plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The field table: finding a feed's names, guessing what they mean, writing choices back into
 * the mapping text, and reading a feed from the source form.
 */

require __DIR__ . '/lib/harness.php';
harness_plugin();

$dir = sys_get_temp_dir() . '/li-fields-' . getmypid() . '/';
@mkdir($dir . 'uploads/temp', 0777, true);
$GLOBALS['__flash'] = array();

final class Params
{
    public static array $request = array();

    public static function getParam($name, $html = false, $xss = true)
    {
        return self::$request[$name] ?? '';
    }

    public static function getParamString($name)
    {
        return is_string(self::$request[$name] ?? null) ? self::$request[$name] : '';
    }

    public static function getParamInt($name)
    {
        return (int)self::getParamString($name);
    }

    public static function getServerParam($name)
    {
        return 'POST';
    }

    public static function setParam($name, $value)
    {
        self::$request[$name] = $value;
    }

    public static function getFiles($name)
    {
        return array();
    }
}
function __($text, $domain = '')
{
    return $text;
}
function osc_esc_html($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES);
}
function osc_content_path()
{
    return $GLOBALS['dir'];
}
function osc_add_flash_error_message($message, $section = '')
{
    $GLOBALS['__flash'][] = 'error: ' . $message;
}
function osc_add_flash_info_message($message, $section = '')
{
    $GLOBALS['__flash'][] = 'info: ' . $message;
}
function osc_csrf_check()
{
    throw new \RuntimeException('token refused');
}

use mindstellar\listingimport\Admin\FieldPanel;
use mindstellar\listingimport\Admin\MappingTable;
use mindstellar\listingimport\Admin\Sources;
use mindstellar\listingimport\Feed\Detector;
use mindstellar\listingimport\Feed\FeedReader;
use mindstellar\listingimport\Feed\Mapping;

$file = static function (string $text) use ($dir): string {
    file_put_contents($dir . 'feed', $text);

    return $dir . 'feed';
};
$paths = static fn (array $found) => array_column($found['paths'], 'path');
$byPath = static fn (array $found) => array_column($found['paths'], null, 'path');

harness_section('XML');

$xml = '<?xml version="1.0"?><shop xmlns:g="http://base.example/ns"><categories><category id="1">Bikes</category><category id="2">Cars</category></categories><products>'
    . '<product sku="A1"><g:title>Blue bike</g:title><text>A <b>good</b> bike.</text><price currency="EUR">10</price><seller><name>Sam</name></seller>'
    . '<photos><photo src="https://a.example/1.jpg"/><photo src="https://a.example/2.jpg"/></photos></product>'
    . '<product sku="A2"><g:title>Red car</g:title><text>A car.</text><price currency="EUR">900</price></product></products></shop>';
$found = Detector::detect($file($xml), 'xml');
pin('proposes the repeating element with the most in it', 'shop/products/product', $found['record']);
check('and offers the other repeating one', in_array('shop/categories/category', $found['records'], true));
$p = $byPath($found);
pin('paths include attributes, prefixes and repeated elements, with examples', array('A1', 'Blue bike', 'EUR', 2), array(
    $p['@sku']['example'] ?? null, $p['g:title']['example'] ?? null, $p['price/@currency']['example'] ?? null, $p['photos/photo/@src']['count'] ?? null,
));
$guess = MappingTable::guess($paths($found));
pin('guesses from common names', array('@sku', 'g:title', 'text', 'price', 'price/@currency', 'seller/name', 'photos/photo/@src'), array_map(
    static fn ($f) => $guess[$f] ?? null,
    array('external_id', 'title', 'description', 'price.amount', 'price.currency', 'contact.name', 'images')
));
pin('another record element can be picked', array('@id'), $paths(Detector::detect($file($xml), 'xml', 'shop/categories/category')));
pin('a written record line is followed', 'shop/categories/category', Detector::detect($file($xml), 'xml', 'categories/category')['record']);
pin('a DOCTYPE is refused', FeedReader::ENTITY_REFUSED, Detector::detect($file('<!DOCTYPE r [<!ENTITY x "y">]><r/>'), 'xml')['error']);

$rss = '<rss version="2.0"><channel><title>Site</title><item><title>One</title><link>https://a.example/1</link><guid>1</guid><description>D</description>'
    . '<enclosure url="https://a.example/1.jpg"/></item><item><title>Two</title><guid>2</guid></item></channel></rss>';
$found = Detector::detect($file($rss), 'xml');
$guess = MappingTable::guess($paths($found));
pin('RSS: the item, and its names', array('rss/channel/item', 'guid', 'title', 'link', 'enclosure/@url'), array(
    $found['record'], $guess['external_id'] ?? null, $guess['title'] ?? null, $guess['source_url'] ?? null, $guess['images'] ?? null,
));

$nested = '<r><p><i a="1" b="2" c="3" d="4" e="5"/><i a="1"/><i a="1"/><i a="1"/><i a="1"/></p><p><i a="1"/></p></r>';
pin('a repeating part of a record is not proposed as the record', 'r/p', Detector::detect($file($nested), 'xml')['record']);

harness_section('CSV and JSON');

$csv = "Ref;Headline;Details;Cost;Town;Empty\nC1;Bike;Good;10;Munich;\n";
$found = Detector::detect($file($csv), 'csv');
pin('the header names, empty columns too', array('Ref', 'Headline', 'Details', 'Cost', 'Town', 'Empty'), $paths($found));
$guess = MappingTable::guess($paths($found));
pin('are guessed', array('Ref', 'Headline', 'Details', 'Cost', 'Town'), array($guess['external_id'], $guess['title'], $guess['description'], $guess['price.amount'], $guess['location.city']));

$json = json_encode(array('products' => array(array('id' => 7, 'name' => 'Bike', 'seller' => array('name' => 'Sam'), 'media' => array(array('url' => 'https://a.example/1.jpg'), array('url' => 'https://a.example/2.jpg'))))));
$found = Detector::detect($file($json), 'json');
pin('dot paths into nested data', array('id', 'name', 'seller.name', 'media.url'), $paths($found));
$record = (new Mapping("id = external_id\nseller.name = contact.name\nmedia.url = images"))->apply(FeedReader::read($file($json), 'json')['records'][0]);
pin('and the mapping reads them', array(7, 'Sam', array('https://a.example/1.jpg', 'https://a.example/2.jpg')), array($record['external_id'], $record['contact']['name'] ?? null, $record['images'] ?? null));
pin('one source may fill two fields', array('external_id' => 'u', 'source_url' => 'u'), (new Mapping("url = external_id\nurl = source_url"))->apply(array('url' => 'u')));
pin('"name = -" drops a field', array('external_id' => '1'), (new Mapping('title = -'))->apply(array('external_id' => '1', 'title' => 'T')));
pin('the format is read from the file', array('xml', 'json', 'ndjson', 'csv'), array(
    Detector::format($file($xml), 'json'), Detector::format($file($json), 'csv'),
    Detector::format($file("{\"a\":1}\n{\"a\":2}\n"), 'json'), Detector::format($file($csv), 'json'),
));

harness_section('the table and the text');

$names = array('Ref', 'Headline', 'Details', 'title', 'Extra');
$text  = "Extra = fields.colour\nodd line\nDetails = title.de_DE";
$base  = MappingTable::propose($text, 'csv', $names, null);
pin('guesses are added, other lines kept', "Extra = fields.colour\nodd line\nDetails = title.de_DE\nRef = external_id\nDetails = description", $base);
$was = MappingTable::current($base, 'csv', $names);
pin('a field the feed names as we do needs no line', array('Ref', 'title'), array($was['external_id'], $was['title']));
$saved = MappingTable::merge($base, $base, 'csv', array('title' => 'Headline', 'description' => 'Details') + $was, $was, $names);
pin('choices are written as lines', "Extra = fields.colour\nodd line\nDetails = title.de_DE\nRef = external_id\nDetails = description\nHeadline = title", $saved);
$again = MappingTable::current($saved, 'csv', $names);
pin('and read back the same', array('Ref', 'Headline', 'Details'), array($again['external_id'], $again['title'], $again['description']));
pin('saving again changes nothing', $saved, MappingTable::merge($saved, $saved, 'csv', $again, $again, $names));
$dropped = MappingTable::merge($saved, $saved, 'csv', array('title' => '') + $again, $again, $names);
pin('"Not in the feed" drops a name the feed shares with us', true, str_contains($dropped, 'title = -') && !str_contains($dropped, 'Headline = title'));
pin('and choosing it again takes the line away', '', MappingTable::current($dropped, 'csv', $names)['title']);
pin('text edited by hand wins over an old choice', "Mine = title\nRef = external_id", MappingTable::merge("Mine = title\nRef = external_id", 'Ref = external_id', 'csv', array('title' => 'Headline'), array('title' => 'title'), $names));
$twice = "a = title\nb = title";
pin('a choice left alone rewrites nothing', $twice, MappingTable::merge($twice, $twice, 'xml', array('title' => 'a'), array('title' => 'a'), array()));
pin('a choice that would break a line is ignored', $saved, MappingTable::merge($saved, $saved, 'csv', array('title' => "a\nb = owner"), $again, $names));
$photos = "a/@src = images\nb = images";
pin('a second photo path survives a change of the first', "c = images\nb = images", MappingTable::merge($photos, $photos, 'xml', array('images' => 'c'), array('images' => 'a/@src'), array()));
pin('required fields with no source are named', array('Title', 'Description'), MappingTable::missing('Ref = external_id', array('external_id' => 'Ref', 'title' => '', 'description' => '')));

harness_section('the source form');

Params::$request = array('route' => Sources::EDIT_ROUTE, 'li_do' => 'save', 'li_read' => '1', 's_url' => 'https://a.example/f');
$said = null;
try {
    Sources::handlePost();
} catch (\RuntimeException $e) {
    $said = $e->getMessage();
}
pin('a post with no token is refused before anything is read', array('token refused', array()), array($said, $GLOBALS['__flash']));

$evil = '"><script>alert(1)</script>';
$feed = "Ref,Headline,Details,\"" . str_replace('"', '""', $evil) . "\"\nC1,<img src=x onerror=1>,Good,\"' onmouseover='x\"\n";
$images = new FakeImages();
$images->bodies['https://a.example/f.csv'] = $feed;
Params::$request = array('s_url' => 'https://a.example/f.csv', 's_format' => 'json', 's_mapping' => 'Keep = fields.keep');
FieldPanel::read($images);
pin('reading sets the format and writes the guesses', array('csv', "Keep = fields.keep\nRef = external_id\nHeadline = title\nDetails = description"), array(Params::$request['s_format'], Params::$request['s_mapping']));
ob_start();
FieldPanel::render(array('values' => array('s_mapping' => Params::$request['s_mapping'])));
$html = (string)ob_get_clean();
check('hostile names and values are escaped', !str_contains($html, '<script>alert') && !str_contains($html, '<img src=x') && !str_contains($html, "' onmouseover='") && str_contains($html, '&lt;script&gt;alert(1)'));
$dom = new DOMDocument();
@$dom->loadHTML($html);
$xpath  = new DOMXPath($dom);
$labels = 0;
foreach ($xpath->query('//table//select') as $select) {
    $labels += $xpath->query('//label[@for="' . $select->getAttribute('id') . '"]')->length;
}
pin('a labelled select per field', array(count(MappingTable::fields()), count(MappingTable::fields())), array($xpath->query('//table//select')->length, $labels));
pin('preselected, with its example beside it', '<img src=x onerror=1>', $xpath->query('//select[@id="li_map_title"]/ancestor::tr//output')->item(0)->textContent);

// Post the table back as a browser would, with the title cleared.
$post = static function (array $change) use ($xpath): array {
    $out = array();
    foreach ($xpath->query('//input[@type="hidden"]') as $input) {
        $name = $input->getAttribute('name');
        if (preg_match('/^li_was\[(.+)\]$/', $name, $m)) {
            $out['li_was'][$m[1]] = $input->getAttribute('value');
            $out['li_map'][$m[1]] = $input->getAttribute('value');
        } else {
            $out[$name] = $input->getAttribute('value');
        }
    }
    $out['li_map'] = $change + $out['li_map'];

    return $out;
};
Params::$request = array('s_format' => 'csv', 's_mapping' => "Keep = fields.keep\nRef = external_id\nHeadline = title\nDetails = description") + $post(array('title' => ''));
pin('a required field with no name is reported', array('Title'), FieldPanel::applyChoices());
FieldPanel::restore();
ob_start();
FieldPanel::render(array('values' => array('s_mapping' => Params::$request['s_mapping'])));
check('and the table comes back with the entries', str_contains((string)ob_get_clean(), 'name="li_map[title]"'));
Params::$request = array('s_format' => 'csv', 's_mapping' => "Keep = fields.keep\nRef = external_id\nHeadline = title\nDetails = description") + $post(array('title' => $evil));
FieldPanel::applyChoices();
$row = FeedReader::read($file($feed), 'csv', Params::$request['s_mapping'])['records'][0];
pin('a chosen name, however odd, reads that column', "' onmouseover='x", $row['title']);
Params::$request = array('s_format' => 'csv', 's_mapping' => '', 'li_sample' => '../../etc/passwd', 'li_keep' => '1', 's_url' => '');
$GLOBALS['__flash'] = array();
file_put_contents($dir . 'uploads/temp/import_sample_other', $feed);
Params::$request['li_sample'] = 'other';
FieldPanel::read($images);
pin('a made-up sample name opens nothing', array('error: The feed could not be read: Enter the feed address, or choose a sample file.'), $GLOBALS['__flash']);

array_map('unlink', glob($dir . 'uploads/temp/*') ?: array());
array_map('unlink', glob($dir . 'feed') ?: array());
@rmdir($dir . 'uploads/temp');
@rmdir($dir . 'uploads');
@rmdir($dir);

exit(harness_result());
