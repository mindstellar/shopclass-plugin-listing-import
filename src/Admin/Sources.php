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

use mindstellar\listingimport\Import\DbStore;
use mindstellar\listingimport\Import\Pull;
use mindstellar\listingimport\Plugin;
use mindstellar\settings\SettingsPageRegistry;
use Params;

/**
 * The import sources screens: the list, the declared editor, and a preview of a feed.
 * Only an administrator reaches them.
 */
final class Sources
{
    public const ROUTE = 'listing-import-sources';

    public const EDIT_ROUTE = 'listing-import-sources-edit';

    public const PREVIEW_ROUTE = 'listing-import-sources-preview';

    /** @var array<string,mixed>|null a refused save's values, for the editor to show again */
    public static ?array $retry = null;

    /** The source the edit screen is for, or null for an add: the route's id, if that row exists. */
    public static function editId(): ?int
    {
        $id = Params::getParamInt('id') ?: null;
        if ($id !== null && osc_db_scalar('SELECT 1 FROM ' . DB_TABLE_PREFIX . SourceForm::TABLE . ' WHERE pk_i_id = ?', array($id)) === null) {
            return null;
        }

        return $id;
    }

    /** The edit screen's title: Edit for a source that exists, else Add. */
    public static function editTitle(): string
    {
        return self::editId() === null ? __('Add import source', 'listing-import') : __('Edit import source', 'listing-import');
    }

    /**
     * Act on a post to one of the screens.
     *
     * @return void
     */
    public static function handlePost(): void
    {
        $route = Params::getParamString('route');
        if (!in_array($route, array(self::ROUTE, self::EDIT_ROUTE), true)
            || Params::getServerParam('REQUEST_METHOD') !== 'POST'
            || Params::getParamString('li_do') === ''
        ) {
            return;
        }
        osc_csrf_check();
        Guard::post(__('Only an administrator can manage import sources.', 'listing-import'));

        $id = Params::getParamInt('id') ?: null;
        if ($route === self::EDIT_ROUTE && Params::getParamString('li_read') !== '') {
            FieldPanel::read();
            // No redirect: the editor draws what was posted, with the table.
            self::$retry = self::posted(SourceForm::register($id));

            return;
        }
        switch (Params::getParamString('li_do')) {
            case 'save':
                // A saved feed address is fetched every hour.
                if (Guard::demo()) {
                    break;
                }
                self::save($id);

                return;
            case 'fetch':
                if (Guard::demo()) {
                    break;
                }
                $source = $id === null ? null : (new DbStore())->source($id);
                if ($source === null || $source->kind !== 'pull') {
                    osc_add_flash_error_message(__('That source has no feed to fetch.', 'listing-import'), 'admin');
                    break;
                }
                osc_job_enqueue(Pull::JOB, array('source_id' => $source->id));
                osc_add_flash_ok_message(__('The fetch is queued. It runs with the next background jobs.', 'listing-import'), 'admin');
                break;
            case 'delete':
                self::delete((int)$id);
                break;
        }
        osc_redirect_to(osc_route_admin_url(self::ROUTE));
    }

    /**
     * Every source, for the list.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function all(): array
    {
        return osc_db_select(
            'SELECT s.*, (SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . 't_listing_import_item i WHERE i.fk_i_source_id = s.pk_i_id'
            . " AND i.e_status = 'active' AND i.fk_i_item_id IS NOT NULL) AS i_listings,"
            . " (CASE WHEN s.s_key_ids = '' THEN 0 ELSE LENGTH(s.s_key_ids) - LENGTH(REPLACE(s.s_key_ids, ',', '')) + 1 END) AS i_keys"
            . ' FROM ' . DB_TABLE_PREFIX . 't_listing_import_source s ORDER BY s.pk_i_id'
        );
    }

    /**
     * @param int|null $id
     *
     * @return void
     */
    private static function save(?int $id): void
    {
        $page    = SourceForm::register($id);
        $missing = FieldPanel::applyChoices();
        if ($missing !== array() && Params::getParamString('e_kind') === 'pull') {
            Guard::error(sprintf(__('Not saved. Choose what these come from in the feed: %s', 'listing-import'), implode(', ', $missing)));
            self::$retry = self::posted($page);
            FieldPanel::restore();

            return;
        }
        $result = osc_settings_save($page, $id);
        if ($result['errors'] !== array()) {
            FieldPanel::restore();
            foreach ($result['errors'] as $error) {
                Guard::error((string)$error);
            }
            // No redirect: the editor draws this request's values again.
            self::$retry = $result['values'];

            return;
        }
        FieldPanel::forget();
        Plugin::notifier()->setMail((int)($result['id'] ?? $id), !empty($result['values']['b_mail_on_fail']));
        osc_add_flash_ok_message(__('The source is saved.', 'listing-import'), 'admin');
        osc_redirect_to(osc_route_admin_url(self::ROUTE));
    }

    /**
     * The posted values as core reads them for a save, to draw the form again.
     *
     * @return array<string,mixed>
     */
    private static function posted(string $page): array
    {
        $values = array();
        foreach (SettingsPageRegistry::getInstance()->fields($page) as $name => $field) {
            if ($field['type'] !== 'custom') {
                $values[$name] = osc_settings_sanitize($field);
            }
        }

        return $values;
    }

    /**
     * Delete a source. Its listings stay; only the record of where they came from goes. The
     * last push source cannot be deleted.
     *
     * @param int $id
     *
     * @return void
     */
    private static function delete(int $id): void
    {
        $p      = DB_TABLE_PREFIX . 't_listing_import_';
        $kind   = osc_db_scalar('SELECT e_kind FROM ' . $p . 'source WHERE pk_i_id = ?', array($id));
        $pushes = (int)osc_db_scalar('SELECT COUNT(*) FROM ' . $p . "source WHERE e_kind = 'push'");
        if ($kind === 'push' && $pushes === 1) {
            osc_add_flash_error_message(__('The last push source cannot be deleted.', 'listing-import'), 'admin');

            return;
        }
        foreach (array('item', 'log', 'run') as $table) {
            osc_db_execute('DELETE FROM ' . $p . $table . ' WHERE fk_i_source_id = ?', array($id));
        }
        osc_db_execute('DELETE FROM ' . $p . 'source WHERE pk_i_id = ?', array($id));
        Plugin::notifier()->forget($id);
        osc_add_flash_ok_message(__('The source is deleted. Its listings stay on the site.', 'listing-import'), 'admin');
    }
}
