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
    // As core's: an entity already written is left as it is.
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8', false);
}
function osc_content_path()
{
    return $GLOBALS['dir'];
}
function osc_add_flash_error_message($message, $section = '')
{
    $GLOBALS['__flash'][] = 'error: ' . $message;
}
function osc_add_flash_warning_message($message, $section = '')
{
    $GLOBALS['__flash'][] = 'warning: ' . $message;
}
function osc_add_flash_info_message($message, $section = '')
{
    $GLOBALS['__flash'][] = 'info: ' . $message;
}
function osc_is_moderator()
{
    return false;
}
function osc_route_admin_url($route, $args = array())
{
    return $route;
}
function osc_redirect_to($url)
{
    $GLOBALS['__redirect'] = $url;
}
function osc_csrf_check()
{
    if (!empty($GLOBALS['__token'])) {
        return;
    }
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
$record = (new Mapping("id = external_id\n+seller.name = contact.name\n+media.url = images"))->apply(FeedReader::read($file($json), 'json')['records'][0]);
pin('and the mapping reads them', array(7, 'Sam', array('https://a.example/1.jpg', 'https://a.example/2.jpg')), array($record['external_id'], $record['contact']['name'] ?? null, $record['images'] ?? null));
pin('one source may fill two fields', array('external_id' => 'u', 'source_url' => 'u'), (new Mapping("url = external_id\n+url = source_url"))->apply(array('url' => 'u')));
pin('"name = -" drops a field', array('external_id' => '1'), (new Mapping('title = -'))->apply(array('external_id' => '1', 'title' => 'T')));
pin('the format is read from the file', array('xml', 'json', 'ndjson', 'csv'), array(
    Detector::format($file($xml), 'json'), Detector::format($file($json), 'csv'),
    Detector::format($file("{\"a\":1}\n{\"a\":2}\n"), 'json'), Detector::format($file($csv), 'json'),
));

harness_section('the table and the text');

$names = array('Ref', 'Headline', 'Details', 'title', 'Extra');
$text  = "Extra = fields.colour\nodd line\nDetails = title.de_DE";
$base  = MappingTable::propose($text, 'csv', $names, null);
pin('guesses are added, other lines kept', "Extra = fields.colour\nodd line\nDetails = title.de_DE\nRef = external_id\n+Details = description", $base);
$was = MappingTable::current($base, 'csv', $names);
pin('a field the feed names as we do needs no line', array('Ref', 'title'), array($was['external_id'], $was['title']));
$saved = MappingTable::merge($base, $base, 'csv', array('title' => 'Headline', 'description' => 'Details') + $was, $was, $names);
pin('choices are written as lines', "Extra = fields.colour\nodd line\nDetails = title.de_DE\nRef = external_id\n+Details = description\nHeadline = title\ntitle = -", $saved);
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

$evil = '"\'&><';
$odd  = 'a"\'&b';
$feed = "Ref,Headline,Details,\"" . str_replace('"', '""', $odd) . "\"\nC1,<img src=x onerror=1>,Good,\"' onmouseover='x &amp;\"\n";
$images = new FakeImages();
$images->bodies['https://a.example/f.csv'] = $feed;
Params::$request = array('s_url' => 'https://a.example/f.csv', 's_format' => 'json', 's_mapping' => 'Keep = fields.keep');
FieldPanel::read($images);
pin('reading sets the format and writes the guesses', array('csv', "Keep = fields.keep\nRef = external_id\nHeadline = title\nDetails = description"), array(Params::$request['s_format'], Params::$request['s_mapping']));
ob_start();
FieldPanel::render(array('values' => array('s_mapping' => Params::$request['s_mapping'])));
$html = (string)ob_get_clean();
check('hostile names and values are escaped', str_contains($html, 'a&quot;&#039;&amp;b') && str_contains($html, '&amp;amp;') && !str_contains($html, '<img src=x') && !str_contains($html, "' onmouseover='"));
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
Params::$request = array('s_format' => 'csv', 's_mapping' => "Keep = fields.keep\nRef = external_id\nHeadline = title\nDetails = description") + $post(array('title' => $odd));
FieldPanel::applyChoices();
$row = FeedReader::read($file($feed), 'csv', Params::$request['s_mapping'])['records'][0];
pin('a chosen name, however odd, reads that column', "' onmouseover='x &amp;", $row['title']);
Params::$request = array('s_format' => 'csv', 's_mapping' => '', 'li_sample' => '../../etc/passwd', 'li_keep' => '1', 's_url' => '');
$GLOBALS['__flash'] = array();
file_put_contents($dir . 'uploads/temp/import_sample_other', $feed);
Params::$request['li_sample'] = 'other';
FieldPanel::read($images);
pin('a made-up sample name opens nothing', array('error: The feed could not be read: Enter the feed address, or choose a sample file.'), $GLOBALS['__flash']);

harness_section('a source saved before the table');

require __DIR__ . '/lib/Mapping033.php';
$saved = array(
    "Headline = title\nName = title"                  => array('Name' => 'N', 'Headline' => 'H'),
    'Headline = title'                                => array('Headline' => 'H', 'title' => 'T'),
    "id = external_id\nid = source_url"               => array('id' => '7'),
    "seller.name = contact.name\nseller = contact"    => array('seller' => array('name' => 'Sam')),
    "a.b = title\nPrice = price.amount"               => array('a' => array('b' => 'nested'), 'title' => 'T', ' price ' => '5'),
    "TOWN = location.city\nbad line\n= x\nPics = images" => array('town' => 'Moga', 'pics' => 'a|b c', 'empty' => ''),
    ''                                                => array('external_id' => 0, 'images' => array('a', 'b')),
);
foreach ($saved as $text => $row) {
    pin('as 0.3.3 read it: ' . str_replace("\n", '; ', (string)$text), (new \old\Mapping((string)$text))->apply($row), (new Mapping((string)$text))->apply($row));
}
// XML, as the version before the table read these lines.
$old = "s:product = record\ns:code = external_id\ns:title = title\ns:title = description\nphoto = images";
$x   = '<s:shop xmlns:s="urn:x"><s:product><s:code>C1</s:code><s:id>900</s:id><s:title>A</s:title><photo>u1</photo><photo>u2</photo></s:product></s:shop>';
pin('an XML mapping reads as before', array(array('external_id' => 'C1', 'title' => 'A', 'description' => 'A', 'images' => array('u1', 'u2'))), FeedReader::read($file($x), 'xml', $old)['records']);
$bare = "product = record\ncode = external_id\ntitle = title";
pin('an XML mapping without prefixes too', array('C1'), array_column(FeedReader::read($file($x), 'xml', $bare)['records'], 'external_id'));

harness_section('Read the feed on a saved source');

$read = static function (string $body, string $format, string $mapping, array $more = array()) {
    $images = new FakeImages();
    $images->bodies['https://a.example/f'] = $body;
    $GLOBALS['__flash'] = array();
    Params::$request = $more + array('s_url' => 'https://a.example/f', 's_format' => $format, 's_mapping' => $mapping);
    FieldPanel::read($images);

    return Params::$request;
};
$said = $read($x, 'xml', $bare);
check('names without prefixes keep their lines', str_starts_with($said['s_mapping'], $bare));
pin('and the same ids', array('C1'), array_column(FeedReader::read($file($x), 'xml', $said['s_mapping'])['records'], 'external_id'));
$gone = "product = record\nnumber = external_id\ntitle = title";
$said = $read($x, 'xml', $gone);
check('an id name the feed lacks is kept', str_contains($said['s_mapping'], 'number = external_id') && !str_contains($said['s_mapping'], 's:id = external_id') && !str_contains($said['s_mapping'], 's:code = external_id'));
check('with a warning', preg_grep('/^warning: .*number/', $GLOBALS['__flash']) !== array());
$said = $read($x, 'xml', "offer = record\nnumber = external_id");
pin('a record element the sample lacks leaves the text alone', "offer = record\nnumber = external_id", $said['s_mapping']);
$rss  = '<rss version="2.0"><channel><item><title>A</title><guid>1</guid><pubDate>Mon, 28 Dec 2026 10:00:00 +0000</pubDate><expires>Mon, 28 Dec 2026 10:00:00 +0000</expires></item></channel></rss>';
$said = $read($rss, 'shopclass-rss', '');
pin('a Shopclass RSS source stays one', array('shopclass-rss', ''), array($said['s_format'], $said['s_mapping']));
$said = $read(str_replace('Mon, 28 Dec 2026 10:00:00 +0000', '28/12/2026', $rss), 'xml', '');
check('a date the check refuses is not guessed', !str_contains($said['s_mapping'], 'expires_at') && str_contains($said['s_mapping'], 'guid = external_id'));
check('a date it takes is', str_contains($read(str_replace('Mon, 28 Dec 2026 10:00:00 +0000', '2026-12-28', $rss), 'xml', '')['s_mapping'], 'expires = expires_at'));
check('a published date is not offered, as nothing uses it', !isset(MappingTable::fields()['published_at']) && !str_contains($said['s_mapping'], 'pubDate'));

harness_section('one name, two fields');

foreach (array(array('title', 'description', "external_id,title,price\n1,Bike,5\n"), array('source_url', 'external_id', "source_url,title\nu,Bike\n")) as [$column, $field, $body]) {
    $names = array_column(Detector::detect($file($body), 'csv')['paths'], 'path');
    $base  = MappingTable::propose('', 'csv', $names, null);
    $was   = MappingTable::current($base, 'csv', $names);
    $text  = MappingTable::merge($base, $base, 'csv', array($field => $column) + $was, $was, $names);
    $row   = FeedReader::read($file($body), 'csv', $text)['records'][0];
    pin($column . ' fills ' . $field . ' and keeps its own', array($row[$column] ?? null, false), array($row[$field] ?? null, ($row[$column] ?? null) === null));
}

harness_section('record elements and names');

$cars = '<feed><dealer><name>D</name><cars><car><id>1</id><title>A</title></car><car><id>2</id><title>B</title></car></cars></dealer><dealer><name>E</name><cars><car><id>3</id><title>C</title></car></cars></dealer></feed>';
$found = Detector::detect($file($cars), 'xml');
pin('the cars in the dealers are the listings, all counted', array('feed/dealer/cars/car', 3), array($found['record'], $found['counts']['feed/dealer/cars/car'] ?? null));
$read($cars, 'xml', '');
ob_start();
FieldPanel::render(array('values' => array('s_mapping' => Params::$request['s_mapping'])));
check('and the number is shown', str_contains((string)ob_get_clean(), 'feed/dealer/cars/car (3 found)'));
pin('"-" leaves a field out of XML too', array(array('external_id' => '1')), FeedReader::read($file('<r><p><id>1</id><t>A</t></p></r>'), 'xml', "r/p = record\nid = external_id\nt = -")['records']);
pin('a category id is not the ID', array(), array_intersect_key(MappingTable::guess(array('category.id', 'seller/id')), array('external_id' => 1)));

harness_section('hostile feeds');

$bad   = array('<script>x</script>:title', 'evil&#10;contact&#61;owner&#10;x:title', 'a&NewLine;b:description', 'c&equals;d', "e\tf:title");
$body  = '"' . implode('","', $bad) . "\",ok\n1,2,3,4,5,6\n";
$found = Detector::detect($file($body), 'csv');
pin('names that read as markup or a new line are not offered', array('ok'), array_column($found['paths'], 'path'));
pin('nor guessed', array(), MappingTable::guess($bad));
pin('nor written when posted', 'a = title', MappingTable::merge('a = title', 'a = title', 'csv', array('title' => $bad[1]), array('title' => 'a'), array()));
$found = Detector::detect($file('{"<b>":1,"ok":2}'), 'json');
pin('a JSON key too', array('ok'), array_column($found['paths'], 'path'));
$entities = array('evil&#13;zz', 'a&amp;#10;contact&amp;#61;owner&amp;#10;x', 'b&#x3d;c', "d\u{2028}e", "f\rg");
pin('nor entities, however nested, nor line breaks', array(), array_values(array_filter($entities, array(MappingTable::class, 'writable'))));
pin('a plain "&" still works', array('Bed & Bath', 'M&S'), array_values(array_filter(array('Bed & Bath', 'M&S'), array(MappingTable::class, 'writable'))));
$GLOBALS['__flash'] = array();
\mindstellar\listingimport\Admin\Guard::error('Not a path: <script>x</script>');
pin('an error message is escaped', array('error: Not a path: &lt;script&gt;x&lt;/script&gt;'), $GLOBALS['__flash']);
$read($x, 'xml', "<img/> = record");
check('so is what Read the feed says', preg_grep('/<img/', $GLOBALS['__flash']) === array() && $GLOBALS['__flash'] !== array());

harness_section('empty feeds');

pin('an XML feed with nothing in it says so', 'The feed holds no records.', Detector::detect($file('<shop></shop>'), 'xml')['error']);
pin('so does an empty JSON list', array('The file holds no records.', 'The file holds no records.'), array(
    FeedReader::read($file('[]'), 'json')['error'], FeedReader::read($file('{"records":[]}'), 'json')['error'],
));
$warned = null;
set_error_handler(static function ($no, $message) use (&$warned) {
    $warned = $message;

    return true;
});
$said = FeedReader::read($file(''), 'csv')['error'];
restore_error_handler();
pin('and an empty file, quietly', array('The file is empty.', null), array($said, $warned));

harness_section('what the screen and the preview say');

$said = $read("Ref,Headline\n1,Bike\n", 'csv', "headline = title\nRef = external_id");
ob_start();
FieldPanel::render(array('values' => array('s_mapping' => $said['s_mapping'])));
$shown = (string)ob_get_clean();
check('a saved name in another case is found', !str_contains($shown, 'headline (not in this sample)') && str_contains($shown, 'value="headline" data-example="Bike" selected'));
pin('the first field takes the focus', array(1, true), array(substr_count($shown, ' autofocus'), (bool)preg_match('/id="li_map_external_id"[^>]* autofocus>/', $shown)));
$date = static fn (string $value) => !isset(\mindstellar\listingimport\Record\Validator::check(array('published_at' => $value))['errors']['published_at']);
pin('RSS dates are dates', array(true, true, true), array_map($date, array('Mon, 28 Dec 2026 10:00:00 +0000', 'Mon, 28 Dec 2026 10:00:00 GMT', 'Fri, 1 Jan 2027 00:00:00 +0530')));
pin('wrong ones are not', array(false, false, false, false), array_map($date, array('Tue, 28 Dec 2026 10:00:00 +0000', 'Mon, 32 Dec 2026 10:00:00 +0000', 'next monday', 'Mon, 28 Dec 2026')));
$nest = (new Mapping("+pricing.amount = price.amount\n+Seller.name = contact.name\n+address.city = location.city\n+photos.url = images"))->apply(array(
    'pricing' => array('amount' => 5), 'seller' => array('name' => 'Sam'), 'address' => array('city' => 'Moga'), 'photos' => array(array('url' => 'https://a.example/1.jpg')), 'other' => array('x' => 1),
));
pin('data the mapping reads is not called ignored', array('other'), array_keys(array_diff_key(\mindstellar\listingimport\Record\Validator::check($nest)['warnings'], array('external_id' => 1))));

harness_section('limits');

$start = microtime(true);
$found = Detector::detect($file('<r>' . str_repeat('<b/>', 1000000) . '</r>'), 'xml');
check('a huge element list is refused quickly', $found['error'] === Detector::TOO_LARGE && microtime(true) - $start < 5, (string)$found['error']);
pin('the time cap stops a sample', Detector::TOO_LARGE, \mindstellar\listingimport\Feed\XmlFeed::sample($file('<r><p>' . str_repeat('<b/>', 5000) . '</p></r>'), "r/p = record\nb = x", 5, 0.0)['error']);
pin('a large JSON sample is refused', Detector::TOO_LARGE, Detector::detect($file('[' . str_repeat('{"a":1},', 300000) . '{"a":1}]'), 'json')['error']);
pin('a CSV header of endless columns too', Detector::TOO_LARGE, Detector::detect($file(str_repeat('a,', 20000) . "\n1\n"), 'csv')['error']);
$long  = "id,title\n" . str_repeat('1,' . str_repeat('x', 1000) . "\n", 2000) . "2,\"cut";
$found = Detector::detect($file($long), 'csv');
pin('a long CSV is read from its start', array(null, array('id', 'title')), array($found['error'], array_column($found['paths'], 'path')));
check('and the cut copy goes', !is_file($dir . 'feed.start'));

$big = '[' . str_repeat('{"a":1},', 100000) . '{"a":1}]';
pin('JSON over half a megabyte is refused', Detector::TOO_LARGE, Detector::detect($file($big), 'json')['error']);
$lines = str_repeat('{"a":"' . str_repeat('x', 1000) . '"}' . "\n", 600) . '{"late":1}' . "\n";
pin('NDJSON is read no further than that', array('a'), array_column(Detector::detect($file($lines), 'ndjson')['paths'], 'path'));

harness_section('samples');

$samples = static fn () => count(glob($dir . 'uploads/temp/import_sample_[0-9a-f]*') ?: array());
array_map('unlink', glob($dir . 'uploads/temp/*') ?: array());
$said  = $read($csv, 'csv', '');
ob_start();
FieldPanel::render(array('values' => array('s_mapping' => $said['s_mapping'])));
preg_match('/name="li_sample" value="([0-9a-f]{32})"/', (string)ob_get_clean(), $token);
$read($csv, 'csv', '', array('li_sample' => $token[1] ?? ''));
pin('reading again keeps one sample', 1, $samples());
Params::$request = array('li_sample' => basename((string)(glob($dir . 'uploads/temp/*')[0] ?? ''), ''));
Params::$request['li_sample'] = substr(Params::$request['li_sample'], -32);
FieldPanel::forget();
pin('and a save deletes it', 0, $samples());

define('DEMO', true);
$read($csv, 'csv', '');
pin('a demo site fetches nothing', array(0, array('warning: This action cannot be done because it is a demo site')), array($samples(), $GLOBALS['__flash']));
$GLOBALS['__token'] = true;
$GLOBALS['__flash'] = array();
Params::$request    = array('route' => Sources::EDIT_ROUTE, 'li_do' => 'save', 's_url' => 'https://a.example/f');
try {
    Sources::handlePost();
    $said = $GLOBALS['__redirect'] ?? null;
} catch (\Throwable $e) {
    $said = $e->getMessage();
}
pin('and saves no source', array(Sources::ROUTE, 1), array($said, count($GLOBALS['__flash'])));

array_map('unlink', glob($dir . 'uploads/temp/*') ?: array());
array_map('unlink', glob($dir . 'feed') ?: array());
@rmdir($dir . 'uploads/temp');
@rmdir($dir . 'uploads');
@rmdir($dir);

exit(harness_result());
