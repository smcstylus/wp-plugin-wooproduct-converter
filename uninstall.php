<?php
/**
 * SMCStylus WooProduct Converter – plugin uninstall.
 *
 * Removes the plugin's options. The products it created (and their markers), and the backup files, are NOT removed:
 * they are the shop's data and its safety net.
 *
 * @package SMCStylusWooProductConverter
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-wooproduct-converter
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'smc__converted_from_ids' );
delete_option( 'smc__converted_derived_ids' );
delete_option( 'smc__lock_run' );
