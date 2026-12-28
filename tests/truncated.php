<?php
/*
 * This file is part of the Listing Import plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A feed that ends early is unreadable, never a short feed: a short one would deactivate
 * every listing it lost.
 */

require __DIR__ . '/lib/harness.php';
harness_plugin();

use mindstellar\listingimport\Feed\FeedReader;
use mindstellar\listingimport\Images\CurlTransport;
use mindstellar\listingimport\Import\Batch;
use mindstellar\listingimport\Import\Pull;
use mindstellar\listingimport\Import\Source;

$dir = sys_get_temp_dir() . '/li-cut-' . getmypid() . '/';
@mkdir($dir);
$read = static function (string $text, string $format, string $mapping = '') use ($dir): array {
    file_put_contents($dir . 'f', $text);

    return FeedReader::read($dir . 'f', $format, $mapping);
};
/** The cut points at which a feed read without an error but lost records. */
$silent = static function (string $text, string $format, string $mapping = '') use ($read): array {
    $all = count($read($text, $format, $mapping)['records']);
    $bad = array();
    for ($n = 1; $n < strlen($text); $n++) {
        $got = $read(substr($text, 0, $n), $format, $mapping);
        if ($got['error'] === null && count($got['records']) < $all) {
            $bad[] = $n;
        }
    }

    return $bad;
};

harness_section('XML and JSON cut at every byte');

$items = '';
foreach (range(1, 40) as $i) {
    $items .= '<item><guid>g' . $i . '</guid><title>Item ' . $i . '</title><description>' . str_repeat('text ', 30) . '</description></item>';
}
$rss = '<?xml version="1.0"?><rss version="2.0"><channel>' . $items . '</channel></rss>';
pin('a whole RSS feed reads', 40, count($read($rss, 'shopclass-rss')['records']));
pin('RSS cut anywhere never reads as a shorter feed', array(), $silent($rss, 'shopclass-rss'));
pin('and says it is broken', FeedReader::BROKEN_XML, $read(substr($rss, 0, 3000), 'shopclass-rss')['error']);
pin('nor does XML', array(), $silent($rss, 'xml', "item = record\nguid = external_id"));

$list = array(array('external_id' => 'A', 'title' => 'a'), array('external_id' => 'B', 'title' => 'b'), array('external_id' => 'C', 'title' => 'c'));
pin('nor a JSON list', array(), $silent(json_encode($list), 'json'));
pin('nor a pretty-printed, wrapped one', array(), $silent(json_encode(array('records' => $list), JSON_PRETTY_PRINT), 'json'));

harness_section('CSV and NDJSON');

pin('NDJSON cut inside a line is refused', 'Line 2 is not a JSON record.', $read("{\"external_id\":\"A\"}\n{\"external_id\":\"B", 'ndjson')['error']);
$head = "external_id,title,description\n";
pin('CSV cut inside a quoted cell', FeedReader::CUT_OFF, $read($head . "A,a,\"one\"\nB,b,\"two\nlin", 'csv')['error']);
pin('even right after its line end', FeedReader::CUT_OFF, $read($head . "A,a,x\nB,b,\"two\n", 'csv')['error']);
$short = $read($head . "A,a,x\nB,b", 'csv');
pin('CSV whose last row may be cut reads, and is marked partial', array(null, 2, true), array($short['error'], count($short['records']), $short['partial'] ?? false));
$trail = $read("external_id,title,description,\nA,a,x\nB,b,y", 'csv');
pin('a header ending in a separator names no extra column', array(2, false), array(count($trail['records']), $trail['partial'] ?? false));
$whole = $read($head . "A,a,x\nB,b,\"y\"", 'csv');
pin('a whole file with no last line end reads, whole', array(2, false), array(count($whole['records']), isset($whole['partial'])));
pin('so does a short last row that has its line end', 2, count($read($head . "A,a,x\nB,b\n", 'csv')['records']));
pin('and a quote inside an unquoted cell', 2, count($read($head . "A,a,x\nB,12\" wheel,y\n", 'csv')['records']));

harness_section('XML that libxml stops reading half way');

$huge = str_repeat('x', 10500000);
$item = static fn (string $id, string $text) => '<item><guid>' . $id . '</guid><d>' . $text . '</d></item>';
foreach (array('a text node' => $huge, 'CDATA' => '<![CDATA[' . $huge . ']]>') as $what => $text) {
    $feed = '<rss><channel>' . $item('1', 'a') . $item('2', $text) . $item('3', 'c') . '</channel></rss>';
    pin('RSS with a huge ' . $what, FeedReader::BROKEN_XML, $read($feed, 'shopclass-rss')['error']);
    pin('XML with a huge ' . $what, FeedReader::BROKEN_XML, $read($feed, 'xml', "item = record\nguid = external_id")['error']);
}
pin('a huge node outside every record', FeedReader::BROKEN_XML, $read('<r><item><id>1</id></item><x>' . $huge . '</x><item><id>2</id></item></r>', 'xml', "item = record\nid = external_id")['error']);
pin('an undeclared prefix is read to the end all the same', null, $read('<r><item><id>1</id><g:x>y</g:x></item></r>', 'xml', "item = record\nid = external_id")['error']);

harness_section('a download that stops early');

/** One request answered by a child process with exactly these bytes, then the connection closed. */
function served(string $response, string $file): array
{
    $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
        . '$c = stream_socket_accept($s, 10); fread($c, 8192); fwrite($c, base64_decode($argv[1])); fclose($c);';
    $proc    = proc_open(array(PHP_BINARY, '-r', $code, '--', base64_encode($response)), array(1 => array('pipe', 'w')), $pipes);
    $address = trim((string)fgets($pipes[1]));
    $got     = (new CurlTransport(5))->get('http://' . $address . '/feed', '127.0.0.1', $file, 1000);
    fclose($pipes[1]);
    proc_close($proc);

    return $got;
}

if (function_exists('curl_init') && function_exists('proc_open')) {
    $ok = "HTTP/1.1 200 OK\r\nConnection: close\r\n";
    pin('fewer bytes than Content-Length', 'The download ended early.', served($ok . "Content-Length: 100\r\n\r\nA,b\n", $dir . 'd')['error'] ?? null);
    pin('a chunked body with no last chunk', 'The download ended early.', served($ok . "Transfer-Encoding: chunked\r\n\r\n4\r\nA,b\n\r\n", $dir . 'd')['error'] ?? null);
    pin('a whole one arrives', 200, served($ok . "Content-Length: 4\r\n\r\nA,b\n", $dir . 'd')['status'] ?? null);
}

harness_section('runs that must not deactivate');

$GLOBALS['__store']    = new MemoryStore();
$GLOBALS['__listings'] = new MemoryListings();
$images = new FakeImages();
$jobs   = array();
$queue  = static function (string $type, array $payload) use (&$jobs) {
    $jobs[] = $payload;
};
$batch       = new Batch(fake_importer($images), $GLOBALS['__store'], $GLOBALS['__listings'], $queue);
$pull        = new Pull($images, $batch, $GLOBALS['__store'], $queue);
$source      = new Source(3, 'Partner');
$source->url = 'https://partner.example/feed.xml';
$source->format = 'shopclass-rss';
$GLOBALS['__store']->sources[3] = $source;
$good = static fn (string $id) => array('external_id' => $id, 'title' => 'Item', 'description' => 'Text.', 'category' => 'bikes');
$batch->runNow($source, array($good('g1'), $good('g2'), $good('g40')), 'cli');

$GLOBALS['__store']->tick++;
$images->bodies[$source->url] = substr($rss, 0, 1500);
$got = $pull->fetch($source);
pin('a cut feed starts no run and deactivates nothing', array(null, array(), array()), array($got['run_id'], $jobs, $GLOBALS['__listings']->inactive));

$GLOBALS['__store']->tick++;
$source->format = 'csv';
$images->bodies[$source->url] = "external_id,title,description,category\ng1,a,x,bikes\ng2,b";
$got = $pull->fetch($source);
foreach ($jobs as $job) {
    $batch->work($job);
}
$jobs  = array();
$lines = array_keys(array_column($GLOBALS['__store']->logs, 3), Batch::CUT_ROW, true);
pin('a short last row imports the rest, deactivates nothing and warns once', array(2, array(), 1), array($got['records'], $GLOBALS['__listings']->inactive, count($lines)));
$source->format = 'shopclass-rss';

// Core gives up on the second record's job: it never runs, so the run never finishes.
$GLOBALS['__store']->tick++;
$run = $batch->queue($source, array($good('g1'), $good('g2')), 'pull');
$batch->work($jobs[0]);
pin('a run missing a job stays open and deactivates nothing', array(null, array()), array($GLOBALS['__store']->run($run)['dt_finished'], $GLOBALS['__listings']->inactive));

/** Taking a listing off the site fails, as a database error would. */
$failing = new class () extends MemoryListings {
    public function deactivate(int $itemId): void
    {
        throw new \RuntimeException('database gone');
    }
};
$failing->items = $GLOBALS['__listings']->items;
$batch = new Batch(fake_importer($images), $GLOBALS['__store'], $failing, $queue);
$jobs  = array();
$GLOBALS['__store']->tick++;
$batch->queue($source, array($good('g1')), 'pull');
ini_set('error_log', '/dev/null');
$threw = false;
try {
    $batch->work($jobs[0]);
} catch (\Throwable $e) {
    $threw = true;
}
check('a counted record never throws, so core does not run and count it again', !$threw);

array_map('unlink', glob($dir . '*'));
@rmdir($dir);

exit(harness_result());
