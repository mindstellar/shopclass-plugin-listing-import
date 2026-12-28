<?php
/*
 * This file is part of the Listing Import plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A record still in its feed keeps its listing, however it is refused; one with no readable
 * id stops the run from deactivating anything.
 */

require __DIR__ . '/lib/harness.php';
harness_plugin();

use mindstellar\listingimport\Feed\FeedReader;
use mindstellar\listingimport\Import\Batch;
use mindstellar\listingimport\Import\Source;

$store    = new MemoryStore();
$listings = new class () extends MemoryListings {
    public bool $throws = false;

    public function update(int $itemId, array $fields, array $meta, array $photos = array())
    {
        if ($this->throws) {
            throw new \RuntimeException('database gone');
        }

        return parent::update($itemId, $fields, $meta, $photos);
    }
};
$GLOBALS['__store']    = $store;
$GLOBALS['__listings'] = $listings;
$images = new FakeImages();
$jobs   = array();
$batch  = new Batch(fake_importer($images), $store, $listings, static function (string $type, array $payload) use (&$jobs) {
    $jobs[] = $payload;
});
$source            = new Source(3, 'Partner');
$store->sources[3] = $source;
$good = static fn (string $id) => array('external_id' => $id, 'title' => 'Item ' . $id, 'description' => 'Text.', 'category' => 'bikes');

/** A feed run of these records over listings A to E; the ids it deactivated. */
$run = static function (array $records, ?callable $during = null) use ($batch, $store, $listings, $good, $source, &$jobs): array {
    $store->map    = array();
    $store->logs   = array();
    $listings->items    = array();
    $listings->inactive = array();
    $batch->runNow($source, array_map($good, array('A', 'B', 'C', 'D', 'E')), 'cli');
    $store->tick++;
    $jobs = array();
    $batch->queue($source, $records, 'pull');
    foreach ($jobs as $n => $job) {
        if ($during !== null) {
            $during($n);
        }
        $batch->work($job);
    }
    $gone = array();
    foreach ($store->map as $key => $row) {
        if (isset($listings->inactive[$row['fk_i_item_id']])) {
            $gone[] = substr($key, 2);
        }
    }

    return $gone;
};
$rest = array($good('A'), $good('B'), $good('C'));

harness_section('refused, but still in the feed');

pin('the one record that left is deactivated', array('E'), $run(array_merge($rest, array($good('D')))));
pin('invalid', array('E'), $run(array_merge($rest, array(array('external_id' => 'D')))));
pin('refused by the resolver', array('E'), $run(array_merge($rest, array(array('category' => 'nowhere') + $good('D')))));
pin('too large to queue', array('E'), $run(array_merge($rest, array(array('description' => str_repeat('x', 61000)) + $good('D')))));
pin('its job ran while the source was off', array('E'), $run(array_merge(array($good('D')), $rest), static function (int $n) use ($store, $source) {
    if ($n === 0) {
        unset($store->sources[3]);
    } else {
        $store->sources[3] = $source;
    }
}));

$store->map = $listings->items = array();
$batch->runNow($source, array($good('D')), 'cli');
$store->tick++;
$listings->throws = true;
try {
    fake_importer($images)->import($source, array('title' => 'Changed') + $good('D'), 0);
} catch (\RuntimeException $e) {
}
$listings->throws = false;
pin('a save that throws has already marked it', array(), $store->unseen(3, (string)$store->tick));

harness_section('a preview and the photo minimum');

$listings->photosMin = 1;
$store->map          = array();
$preview = static fn (array $record) => fake_importer($images)->import($source, $record, 0, true);
pin('a new record with no photo is shown as refused', array('failed', array('images' => 'Add at least 1 photo.')), array($preview($good('N'))['status'], $preview($good('N'))['errors']));
pin('one with a photo is not judged before downloading', 'created', $preview($good('N') + array('images' => array('https://a.example/1.jpg')))['status']);
$id = $listings->create(array('title' => array('en_US' => 'x')), array());
$listings->items[$id]['photos'] = array('jpg');
$store->map(3, 'H', $id, 'old');
pin('a listing that holds its photos may be updated without', 'updated', $preview($good('H'))['status']);
$listings->photosMin = 0;

harness_section('a record with no readable id');

foreach (array(
    'no id'      => array('title' => 'x'),
    'a list id'  => array('external_id' => array('D')) + $good('D'),
    'a long id'  => array('external_id' => str_repeat('d', 200)) + $good('D'),
) as $what => $record) {
    pin($what . ' stops all deactivation', array(), $run(array_merge($rest, array($record))));
}
pin('and one line says why', 1, count(array_keys(array_column($store->logs, 3), 'A record had no readable external_id, so no listing was deactivated.', true)));

$file = sys_get_temp_dir() . '/li-seen-' . getmypid();
file_put_contents($file, json_encode(array($good('A'), 'D', null)));
pin('a list entry that is no record is kept, to be reported', 3, count(FeedReader::read($file, 'json')['records']));
file_put_contents($file, '<rss><channel><item><guid>1</guid></item><item><title>no id</title></item></channel></rss>');
pin('so is an RSS item with no guid or link', array(), FeedReader::read($file, 'shopclass-rss')['records'][1] ?? null);
unlink($file);

exit(harness_result());
