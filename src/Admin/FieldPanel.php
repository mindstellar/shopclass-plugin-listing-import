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

use mindstellar\listingimport\Feed\Detector;
use mindstellar\listingimport\Feed\XmlFeed;
use mindstellar\listingimport\Images\Downloader;
use mindstellar\listingimport\Images\Fetcher;
use mindstellar\listingimport\Plugin;
use Params;

/**
 * "Read the feed" on the source form, and the field table it draws. It works without script:
 * the table posts with the form and is written into the text box's lines when saved.
 */
final class FieldPanel
{
    private const MAX_BYTES = 20971520;

    /** @var array<string,mixed>|null what the last reading found, for the table */
    private static ?array $found = null;

    /**
     * Read the address or the chosen file, keep it as a sample, and put the guesses into the
     * posted text. The caller has checked the token and the administrator.
     *
     * @param Downloader|null $downloader
     */
    public static function read(?Downloader $downloader = null): void
    {
        self::applyChoices();
        if (Guard::demo()) {
            return;
        }
        $chosen = self::text('s_format');
        $sample = self::sampleFromUpload($error);
        $upload = $sample !== null;
        if ($sample === null && $error === null && Params::getParamString('li_keep') === '1') {
            $sample = self::samplePath(self::text('li_sample'));
            $upload = $sample !== null && is_file($sample);
            $sample = $upload ? $sample : null;
        }
        if ($sample === null && $error === null) {
            $url = trim(self::text('s_url'));
            if ($url === '') {
                $error = __('Enter the feed address, or choose a sample file.', 'listing-import');
            } else {
                // The same guard, size and time limits as a fetch.
                $got = ($downloader ?? Plugin::feedDownloader())->download($url);
                if ($got['ok']) {
                    $sample = self::samplePath(bin2hex(random_bytes(16)));
                    rename($got['path'], (string)$sample);
                } else {
                    $error = $got['error'];
                }
            }
        }
        if ($sample === null) {
            Guard::error(sprintf(__('The feed could not be read: %s', 'listing-import'), $error));

            return;
        }
        // One sample at a time: the one before goes.
        if ($sample !== self::samplePath(self::text('li_sample'))) {
            self::forget();
        }

        $format = Detector::format($sample, $chosen);
        // Core's own RSS has its own reader and ids; it takes no field names.
        if ($chosen === 'shopclass-rss' && $format === 'xml') {
            @unlink($sample);
            osc_add_flash_info_message(__('Shopclass RSS needs no field names. To name the fields yourself, choose XML as the format first.', 'listing-import'), 'admin');

            return;
        }
        $text   = self::text('s_mapping');
        $record = self::text('li_record');
        $picked = $record !== '' && $record !== self::text('li_record_was');
        $found  = Detector::detect($sample, $format, $picked ? $record : (MappingTable::record($text) ?? ($record !== '' ? $record : null)));
        if ($found['error'] !== null) {
            @unlink($sample);
            Guard::error(sprintf(__('The feed could not be read: %s', 'listing-import'), $found['error']));

            return;
        }
        if ($format !== $chosen) {
            Params::setParam('s_format', $format);
            osc_add_flash_info_message(sprintf(__('The format is set to %s.', 'listing-import'), strtoupper($format)), 'admin');
        }
        $paths = array_column($found['paths'], 'path');
        $saved = MappingTable::record($text);
        $text  = MappingTable::propose($text, $format, $paths, $found['record'], array_column($found['paths'], 'value', 'path'), $picked);
        self::warn($text, $format, $paths, $found['record'], $picked ? null : $saved);
        Params::setParam('s_mapping', $text);
        self::$found = $found + array(
            'format'   => $format,
            'token'    => substr(basename($sample), strlen(self::prefix())),
            'uploaded' => $upload,
        );
    }

    /**
     * Say what of the saved names the sample does not have; they are kept as they are.
     *
     * @param array<int,string> $paths
     */
    private static function warn(string $text, string $format, array $paths, ?string $record, ?string $saved): void
    {
        if ($format === 'xml' && $saved !== null && $record !== null && !XmlFeed::means($saved, $record, true)) {
            osc_add_flash_warning_message(self::esc(sprintf(__('The record element "%s" is not in what was read. The saved field names are kept.', 'listing-import'), $saved)), 'admin');

            return;
        }
        $id = MappingTable::current($text, $format, $paths)['external_id'];
        if ($id === '') {
            return;
        }
        foreach ($paths as $path) {
            if ($format === 'xml' ? XmlFeed::means($id, $path) : mb_strtolower($id) === mb_strtolower($path)) {
                return;
            }
        }
        osc_add_flash_warning_message(self::esc(sprintf(__('The ID field "%s" is not in what was read. It is kept: with another ID every listing would be imported again.', 'listing-import'), $id)), 'admin');
    }

    /**
     * Before a save: write the table's choices into the text box's lines.
     *
     * @return array<int,string> required fields left without a source
     */
    public static function applyChoices(): array
    {
        $choices = Params::getParam('li_map', false, false);
        if (!is_array($choices) || self::text('s_format') !== self::text('li_format')) {
            return array();
        }
        $was   = Params::getParam('li_was', false, false);
        $paths = json_decode(self::text('li_paths'), true);
        $paths = is_array($paths) ? array_values(array_filter($paths, 'is_string')) : array();
        $text  = MappingTable::merge(self::text('s_mapping'), self::text('li_base'), self::text('s_format'), $choices, is_array($was) ? $was : array(), $paths);
        Params::setParam('s_mapping', $text);

        return MappingTable::missing($text, $choices);
    }

    /** Delete the sample the form last read. */
    public static function forget(): void
    {
        $sample = self::samplePath(self::text('li_sample'));
        if ($sample !== null && is_file($sample)) {
            @unlink($sample);
        }
    }

    /**
     * After a refused save, draw the table again from the kept sample.
     */
    public static function restore(): void
    {
        $sample = self::samplePath(self::text('li_sample'));
        if ($sample === null || !is_file($sample)) {
            return;
        }
        $format = self::text('s_format');
        if ($format !== self::text('li_format')) {
            return;
        }
        $text  = self::text('s_mapping');
        $found = Detector::detect($sample, $format, MappingTable::record($text));
        if ($found['error'] === null) {
            self::$found = $found + array('format' => $format, 'token' => self::text('li_sample'), 'uploaded' => Params::getParamString('li_keep') === '1');
        }
    }

    /**
     * The panel inside the form: the custom field's render.
     *
     * @param array<string,mixed> $spec
     */
    public static function render(array $spec): void
    {
        $text = (string)($spec['values']['s_mapping'] ?? '');
        echo '<div class="li-read">'
            . '<p class="form-text mt-0">' . self::esc(__('Read the feed to see its field names and match them to ours. Nothing is saved until you save the source.', 'listing-import')) . '</p>'
            . '<label class="form-label" for="li_file">' . self::esc(__('Sample file (optional, instead of the address)', 'listing-import')) . '</label>'
            . '<input type="file" class="form-control mb-2" id="li_file" name="li_file" accept=".xml,.rss,.csv,.json,.ndjson,.jsonl,.txt">'
            . '<button type="submit" class="btn btn-secondary" name="li_read" value="1" formenctype="multipart/form-data" formnovalidate>'
            . self::esc(__('Read the feed', 'listing-import')) . '</button></div>';
        if (self::$found !== null) {
            self::table(self::$found, $text);
        }
        self::script();
    }

    /**
     * @param array<string,mixed> $found
     */
    public static function table(array $found, string $text): void
    {
        $paths   = array_column($found['paths'], 'path');
        $current = MappingTable::current($text, $found['format'], $paths);
        $hidden  = static function (string $name, string $value): void {
            echo '<input type="hidden" name="' . self::esc($name) . '" value="' . self::esc($value) . '">';
        };
        $hidden('li_sample', $found['token']);
        $hidden('li_format', $found['format']);
        $hidden('li_base', $text);
        $hidden('li_paths', (string)json_encode($paths, JSON_INVALID_UTF8_SUBSTITUTE));
        if (!empty($found['uploaded'])) {
            echo '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="li_keep" value="1" id="li_keep" checked>'
                . '<label class="form-check-label" for="li_keep">' . self::esc(__('Keep using the file I chose', 'listing-import')) . '</label></div>';
        }
        if ($found['record'] !== null) {
            $hidden('li_record_was', $found['record']);
            echo '<div class="mt-3"><label class="form-label" for="li_record">' . self::esc(__('One listing is one', 'listing-import')) . '</label>'
                . '<select class="form-select" id="li_record" name="li_record">';
            foreach ($found['records'] as $record) {
                echo '<option value="' . self::esc($record) . '"' . ($record === $found['record'] ? ' selected' : '') . '>'
                    . self::esc($record . ' ' . sprintf(__('(%d found)', 'listing-import'), $found['counts'][$record] ?? 0)) . '</option>';
            }
            echo '</select><div class="form-text">' . self::esc(__('Changed it? Press Read the feed again.', 'listing-import')) . '</div></div>';
        }

        $cols = array(
            'field'   => __('Our field', 'listing-import'),
            'source'  => __('In the feed', 'listing-import'),
            'example' => __('Example', 'listing-import'),
        );
        echo '<div class="table-contains-actions osc-table-stack mt-3"><table class="table li-fields"><thead><tr>';
        foreach ($cols as $label) {
            echo '<th scope="col">' . self::esc($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        // The page comes back at the table, clear of the sticky save bar.
        $focus = ' style="scroll-margin-block:5rem 8rem" autofocus';
        foreach (MappingTable::fields() as $field => $about) {
            $id       = 'li_map_' . str_replace('.', '_', $field);
            $selected = $current[$field];
            $options  = array('' => array(__('Not in the feed', 'listing-import'), ''));
            foreach ($found['paths'] as $path) {
                $label = $path['path'] . ($path['count'] > 1 ? ' ' . sprintf(__('(%d values)', 'listing-import'), $path['count']) : '');
                $options['p' . $path['path']] = array($label, $path['example'], $path['path']);
            }
            if ($selected !== '' && !isset($options['p' . $selected])) {
                $options['p' . $selected] = array(sprintf(__('%s (not in this sample)', 'listing-import'), $selected), '', $selected);
                // As the import reads it: any case, and an XML path may leave out the prefix.
                foreach ($paths as $path) {
                    if ($found['format'] === 'xml' ? XmlFeed::means($selected, $path) : mb_strtolower($selected) === mb_strtolower($path)) {
                        $options['p' . $selected] = array($path, $options['p' . $path][1], $selected);
                        unset($options['p' . $path]);
                        break;
                    }
                }
            }
            echo '<tr><td data-col-name="' . self::esc($cols['field']) . '"><label for="' . $id . '">' . self::esc($about['label']) . '</label>'
                . ($about['required'] ? ' <span class="badge text-bg-warning">' . self::esc(__('Required', 'listing-import')) . '</span>' : '')
                . '</td><td data-col-name="' . self::esc($cols['source']) . '">';
            $hidden('li_was[' . $field . ']', $selected);
            echo '<select class="form-select" id="' . $id . '" name="li_map[' . $field . ']"' . ($about['required'] ? ' aria-required="true"' : '') . $focus . '>';
            $focus = '';
            $example = '';
            foreach ($options as $key => $option) {
                $value = $option[2] ?? '';
                if ($value === $selected) {
                    $example = $option[1];
                }
                echo '<option value="' . self::esc($value) . '" data-example="' . self::esc($option[1]) . '"'
                    . ($value === $selected ? ' selected' : '') . '>' . self::esc($option[0]) . '</option>';
            }
            echo '</select></td><td data-col-name="' . self::esc($cols['example']) . '">'
                . '<output for="' . $id . '" class="text-break">' . self::esc($example) . '</output></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private static function script(): void
    {
        $summary = json_encode(__('Edit as text', 'listing-import'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        echo <<<HTML
<style>.li-fields td{vertical-align:middle}.li-fields select{min-width:12rem;max-width:100%}.li-fields output{display:block;max-width:24rem}
@media (max-width:767px){.li-fields select{min-width:0;width:100%}}</style>
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.li-fields select').forEach((select) => select.addEventListener('change', () => {
        select.closest('tr').querySelector('output').textContent = select.selectedOptions[0].dataset.example;
    }));
    const box = document.querySelector('textarea[name="s_mapping"]');
    if (box) {
        const details = document.createElement('details');
        const summary = document.createElement('summary');
        summary.textContent = $summary;
        box.before(details);
        details.append(summary, box);
    }
});
</script>
HTML;
    }

    /** Escape, entities too: a name such as "a&#10;b" must stay as text. */
    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function text(string $name): string
    {
        $value = Params::getParam($name, false, false);

        return is_string($value) ? $value : '';
    }

    private static function prefix(): string
    {
        // Under the fetcher's prefix, so the hourly sweep removes it.
        return Fetcher::PREFIX . 'sample_';
    }

    private static function samplePath(string $token): ?string
    {
        return preg_match('/^[0-9a-f]{32}$/', $token) ? Plugin::tempDir() . self::prefix() . $token : null;
    }

    private static function sampleFromUpload(?string &$error): ?string
    {
        $error = null;
        $file  = Params::getFiles('li_file');
        if (!isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($file['error'] !== UPLOAD_ERR_OK || (int)$file['size'] > self::MAX_BYTES || !is_uploaded_file((string)$file['tmp_name'])) {
            $error = __('The file did not arrive, or is larger than 20 MB.', 'listing-import');

            return null;
        }
        $path = (string)self::samplePath(bin2hex(random_bytes(16)));
        if (!@move_uploaded_file((string)$file['tmp_name'], $path)) {
            $error = __('The file could not be kept. Check that uploads/temp can be written.', 'listing-import');

            return null;
        }

        return $path;
    }
}
