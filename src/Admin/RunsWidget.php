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

use mindstellar\admin\dashboard\DashboardWidget;
use mindstellar\listingimport\Import\DbStore;

/**
 * The dashboard panel with the last import runs.
 */
final class RunsWidget
{
    private const ROWS = 5;

    /**
     * The admin_dashboard_widgets callback.
     *
     * @param \mindstellar\admin\dashboard\event\DashboardWidgetsCollecting $event
     */
    public static function add($event): void
    {
        $event->add(new DashboardWidget(
            'listing_import.runs',
            __('Listing import', 'listing-import'),
            static function (): void {
                self::render((new DbStore())->recentRuns(20));
            },
            'bi-box-arrow-in-down'
        ));
    }

    /**
     * @param array<int,array<string,mixed>> $runs newest first; dry runs are left out
     */
    public static function render(array $runs): void
    {
        $runs = array_slice(array_filter($runs, static fn ($run) => (int)$run['b_dry_run'] === 0), 0, self::ROWS);
        if ($runs === array()) {
            echo '<p class="text-muted">' . osc_esc_html(__('No imports yet.', 'listing-import')) . '</p>';

            return;
        }
        echo '<table class="table"><tbody>';
        foreach ($runs as $run) {
            $failed = (int)$run['i_failed'];
            $state  = $run['dt_finished'] === null
                ? array('pending', __('Running', 'listing-import'))
                : ($failed > 0 ? array('error', sprintf(__('%d failed', 'listing-import'), $failed)) : array('active', __('Done', 'listing-import')));
            echo '<tr><td>' . osc_esc_html((string)($run['s_name'] ?? ''))
                . '<br><small class="text-muted">' . osc_esc_html(osc_format_date($run['dt_started']) . ' ' . date('H:i', (int)strtotime($run['dt_started']))) . '</small></td>';
            echo '<td><small>' . osc_esc_html(sprintf(
                __('%1$d new, %2$d changed, %3$d of %4$d failed', 'listing-import'),
                (int)$run['i_created'],
                (int)$run['i_updated'],
                $failed,
                (int)$run['i_total']
            )) . '</small></td><td>';
            osc_admin_status($state[0], $state[1]);
            echo '</td></tr>';
        }
        echo '</tbody></table><p><a href="' . osc_esc_html(osc_route_admin_url(Sources::ROUTE)) . '">'
            . osc_esc_html(__('Import sources', 'listing-import')) . '</a></p>';
    }
}
