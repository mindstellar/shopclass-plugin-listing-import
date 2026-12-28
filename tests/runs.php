<?php
/*
 * This file is part of the Listing Import plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The end of a run: the webhook event, the failure mail, and the dashboard panel.
 */

require __DIR__ . '/lib/harness.php';
harness_plugin();

function __($text, $domain = '')
{
    return $text;
}
function osc_esc_html($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES);
}
function osc_format_date($date)
{
    return substr((string)$date, 0, 10);
}
function osc_route_admin_url($route)
{
    return 'https://site.example/admin?route=' . $route;
}
function osc_admin_status($state, $word)
{
    echo '[' . $state . ':' . $word . ']';
}

use mindstellar\listingimport\Admin\RunsWidget;
use mindstellar\listingimport\Import\Batch;
use mindstellar\listingimport\Import\Notifier;
use mindstellar\listingimport\Import\Pull;
use mindstellar\listingimport\Import\Source;

$mails  = array();
$events = array();
$stored = array();
$now    = 1000000;
$send   = static function (string $subject, array $lines) use (&$mails) {
    $mails[] = array($subject, $lines);
};
$notifier = new Notifier(
    $send,
    static function (string $type, array $data) use (&$events) {
        $events[] = array($type, $data);
    },
    static function (string $name) use (&$stored) {
        return $stored[$name] ?? '';
    },
    static function (string $name, ?string $value) use (&$stored) {
        if ($value === null) {
            unset($stored[$name]);
        } else {
            $stored[$name] = $value;
        }
    },
    static function () use (&$now) {
        return $now;
    }
);

$store    = new MemoryStore();
$listings = new MemoryListings();
$GLOBALS['__store']    = $store;
$GLOBALS['__listings'] = $listings;
$images = new FakeImages();
$batch  = new Batch(fake_importer($images), $store, $listings, static function () {
}, $notifier);
$pull   = new Pull($images, $batch, $store, static function () {
}, $notifier);
$source      = new Source(3, 'Partner');
$source->url = 'https://partner.example/feed.json';

$good = static fn (string $id) => array('external_id' => $id, 'title' => 'Item', 'description' => 'Text.', 'category' => 'bikes');
$bad  = array('external_id' => 'bad');

harness_section('the webhook event');

$batch->runNow($source, array($good('A'), $bad, $good('B')), 'cli');
pin('one event per finished run, with its counts', array(array(Notifier::EVENT, array(
    'run_id' => 1, 'source_id' => 3, 'source' => 'Partner', 'trigger' => 'cli', 'status' => 'finished',
    'records' => 3, 'created' => 2, 'updated' => 0, 'unchanged' => 0, 'retired' => 0, 'failed' => 1,
))), $events);
$events = array();
$batch->runNow($source, array($good('C')), 'cli', true);
pin('a dry run says nothing', array(), $events);

harness_section('the failure mail');

$batch->runNow($source, array($bad), 'push');
pin('off until the source asks for it', array(), $mails);
$notifier->setMail(3, true);
$batch->runNow($source, array($good('D'), $bad), 'push');
pin('half failing is not a failed run', array(), $mails);
$batch->runNow($source, array($bad), 'push');
pin('a failed run mails', 'Listing import failed: Partner', $mails[0][0] ?? null);
check('and names the failed records', in_array('bad - title: Required.; description: Required.', $mails[0][1], true), json_encode($mails[0][1] ?? null));
$many = array_fill(0, 9, array('external_id' => 'X', 'errors' => array('listing' => "<b>No</b>\n" . str_repeat('y', 500))));
$before = count($mails);
$lines = new Notifier(
    $send,
    null,
    static fn (string $name) => str_starts_with($name, 'mail_on_') ? '1' : '',
    static function () {
    },
    static fn () => 1000000
);
$lines->runFinished($source, array('pk_i_id' => 9, 'b_dry_run' => 0, 's_trigger' => 'push', 'i_total' => 9, 'i_created' => 0, 'i_updated' => 0,
    'i_unchanged' => 0, 'i_retired' => 0, 'i_failed' => 9), $many);
$body = $mails[$before][1] ?? array();
pin('three at most, as short plain lines', array(5, 200, false), array(count($body), mb_strlen($body[1] ?? ''), str_contains($body[1] ?? '<', '<')));
array_pop($mails);
$now += 3600;
$images->bodies[$source->url] = 500;
$pull->fetch($source);
pin('once a day while it keeps failing', 1, count($mails));
$now += 86400;
$pull->fetch($source);
pin('a feed that cannot be fetched mails too', 'The feed could not be read: The server answered 500.', $mails[1][1][0] ?? null);
$other = new Source(4, 'Other');
$notifier->setMail(4, true);
$batch->runNow($other, array($bad), 'push');
pin('each source has its own day', 3, count($mails));
$notifier->forget(3);
pin('a deleted source leaves nothing stored', array('mail_on_4', 'mail_sent_4'), array_keys($stored));

$throws = new Notifier(
    static function () {
        throw new \RuntimeException('no mail server');
    },
    static function () {
        throw new \RuntimeException('no queue');
    },
    static fn () => '1',
    static function () {
    },
    static fn () => 1000000
);
ini_set('error_log', '/dev/null');
$caught = new Batch(fake_importer($images), $store, $listings, static function () {
}, $throws);
$id = $caught->runNow($source, array($bad), 'cli');
check('a notice that throws does not fail the import', $store->run($id)['dt_finished'] !== null);

harness_section('the dashboard panel');

$run  = array('s_name' => '<b>Feed</b>', 'b_dry_run' => 0, 'dt_started' => '2026-12-28 10:00:00', 'dt_finished' => '2026-12-28 10:01:00',
    'i_total' => 3, 'i_created' => 2, 'i_updated' => 0, 'i_failed' => 1);
$html = static function (array $runs): string {
    ob_start();
    RunsWidget::render($runs);

    return (string)ob_get_clean();
};
$out = $html(array($run, array('s_name' => 'Trial', 'b_dry_run' => 1) + $run, array('dt_finished' => null) + $run));
check('escapes the source name', str_contains($out, '&lt;b&gt;Feed') && !str_contains($out, '<b>Feed'));
check('shows failed and running runs, not dry runs', str_contains($out, '[error:1 failed]') && str_contains($out, '[pending:Running]') && !str_contains($out, 'Trial'));
pin('five at most', 5, substr_count($html(array_fill(0, 9, $run)), '<tr>'));
check('says so when there are none', str_contains($html(array()), 'No imports yet.'));

$core = rtrim((string)(getenv('OSC_CORE') ?: dirname(__DIR__, 2) . '/shopclass'), '/') . '/oc-includes/';
if (is_file($core . 'classes/admin/dashboard/event/DashboardWidgetsCollecting.php')) {
    require $core . 'vendor/autoload.php';
    $event = new \mindstellar\admin\dashboard\event\DashboardWidgetsCollecting();
    RunsWidget::add($event);
    pin('core accepts the panel', array(1, null), array(count($event->widgets()), $event->widgets()[0]->pluginProblem()));
}

exit(harness_result());
