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

namespace mindstellar\listingimport\Import;

/**
 * What happens when a run ends: the webhook event, and a mail to the admin when a source
 * that asks for it fails.
 */
final class Notifier
{
    public const EVENT = 'ext.listing-import.run_finished';

    /** A source that keeps failing mails once in this many seconds. */
    private const QUIET = 86400;

    /** Failed records a mail names, and the most one of their lines holds. */
    public const MAIL_ERRORS = 3;

    private const LINE = 200;

    /** @var callable(string, array<int,string>): mixed */
    private $mail;

    /** @var (callable(string, array<string,mixed>): mixed)|null */
    private $emit;

    /** @var callable(string): string */
    private $get;

    /** @var callable(string, ?string): void */
    private $set;

    /** @var callable(): int */
    private $clock;

    /**
     * @param callable      $mail  sends a subject and lines to the admin
     * @param callable|null $emit  queues a webhook event; null on a core without webhooks
     * @param callable      $get   reads a stored value, '' when there is none
     * @param callable      $set   stores a value, or removes it for null
     * @param callable|null $clock time() by default
     */
    public function __construct(callable $mail, ?callable $emit, callable $get, callable $set, ?callable $clock = null)
    {
        $this->mail  = $mail;
        $this->emit  = $emit;
        $this->get   = $get;
        $this->set   = $set;
        $this->clock = $clock ?? 'time';
    }

    /**
     * For the api_webhook_events filter.
     *
     * @return array<string,array{description: string, schema: string}>
     */
    public static function events(): array
    {
        return array(self::EVENT => array('description' => 'A listing import run finished. The data holds its source and counts.', 'schema' => ''));
    }

    /**
     * @param Source              $source
     * @param array<string,mixed> $run a finished run row
     * @param array<int,array{external_id: string, errors: array<string,string>}> $errors its first failed records
     */
    public function runFinished(Source $source, array $run, array $errors = array()): void
    {
        if ((int)$run['b_dry_run'] === 1) {
            return;
        }
        $counts = array();
        foreach (array('created', 'updated', 'unchanged', 'retired', 'failed') as $name) {
            $counts[$name] = (int)$run['i_' . $name];
        }
        $total  = (int)$run['i_total'];
        $failed = $counts['failed'] * 2 > $total;

        if ($this->emit !== null) {
            $this->safely(fn () => ($this->emit)(self::EVENT, array(
                'run_id'    => (int)$run['pk_i_id'],
                'source_id' => $source->id,
                'source'    => $source->name,
                'trigger'   => (string)$run['s_trigger'],
                'status'    => $failed ? 'failed' : 'finished',
                'records'   => $total,
            ) + $counts));
        }
        if ($failed) {
            $this->alert($source, sprintf(
                __('Run %1$d: %2$d of %3$d records could not be imported.', 'listing-import'),
                (int)$run['pk_i_id'],
                $counts['failed'],
                $total
            ), self::errorLines($errors));
        }
    }

    /** A feed that could not be fetched or read, so no run started. */
    public function fetchFailed(Source $source, string $error): void
    {
        $this->alert($source, sprintf(__('The feed could not be read: %s', 'listing-import'), $error));
    }

    /** Whether a source mails on failure. */
    public function mails(int $sourceId): bool
    {
        return ($this->get)('mail_on_' . $sourceId) === '1';
    }

    public function setMail(int $sourceId, bool $on): void
    {
        ($this->set)('mail_on_' . $sourceId, $on ? '1' : null);
    }

    /** Drop what is stored for a deleted source. */
    public function forget(int $sourceId): void
    {
        ($this->set)('mail_on_' . $sourceId, null);
        ($this->set)('mail_sent_' . $sourceId, null);
    }

    /**
     * @param array<int,array{external_id: string, errors: array<string,string>}> $errors
     *
     * @return array<int,string> one plain line per record
     */
    private static function errorLines(array $errors): array
    {
        $lines = array();
        foreach (array_slice($errors, 0, self::MAIL_ERRORS) as $error) {
            $why = array();
            foreach ($error['errors'] as $field => $message) {
                $why[] = $field . ': ' . (is_string($message) ? $message : '');
            }
            $line    = ($error['external_id'] === '' ? '?' : $error['external_id']) . ' - ' . implode('; ', $why);
            $lines[] = mb_substr(trim((string)preg_replace('/(<[^>]*>|\s)+/', ' ', $line)), 0, self::LINE);
        }

        return $lines;
    }

    /** @param array<int,string> $details */
    private function alert(Source $source, string $what, array $details = array()): void
    {
        $this->safely(function () use ($source, $what, $details) {
            $now = ($this->clock)();
            if (!$this->mails($source->id) || $now - (int)($this->get)('mail_sent_' . $source->id) < self::QUIET) {
                return;
            }
            // Marked before sending, so a mail server that fails is not tried on every run.
            ($this->set)('mail_sent_' . $source->id, (string)$now);
            ($this->mail)(
                sprintf(__('Listing import failed: %s', 'listing-import'), $source->name),
                array_merge(array($what), $details, array(__('See Plugins > Listing import > Sources. No more mail about this source for a day.', 'listing-import')))
            );
        });
    }

    /** A notice that fails must not fail the import, or its job would run again. */
    private function safely(callable $notify): void
    {
        try {
            $notify();
        } catch (\Throwable $e) {
            error_log('Listing Import: ' . $e->getMessage());
        }
    }
}
