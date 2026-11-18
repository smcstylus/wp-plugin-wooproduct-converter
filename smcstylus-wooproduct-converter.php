<?php
/**
 * Plugin Name:       SMCStylus WooProduct Converter
 * Plugin URI:        https://github.com/smcstylus/wp-plugin-wooproduct-converter
 * Description:       Converts variable WooCommerce products into simple products, one per colour, with WPML (EN/RO) support, an internal products-only backup and linked translations.
 * Version:           1.1.1
 * Requires at least: 6.5
 * Tested up to:      7.1
 * Requires PHP:      7.4
 * Author:            Mihai Calin Simion
 * Author URI:        https://smcstylus.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smcstylus-wooproduct-converter
 * Domain Path:       /languages
 *
 * @package   SMCStylusWooProductConverter
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-wooproduct-converter
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
	load_plugin_textdomain( 'smcstylus-wooproduct-converter', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

// Add the main menu and its submenus
add_action('admin_menu', function () {
	add_menu_page(
		__( 'SMCStylus WooProduct Converter', 'smcstylus-wooproduct-converter' ),
		__( 'SMC Products', 'smcstylus-wooproduct-converter' ),
		'manage_woocommerce',
		'smcstylus-wooproduct-converter',
		'smc__product_converter_page',
		'dashicons-products',
		56
	);

	add_submenu_page(
		'smcstylus-wooproduct-converter',
		__( 'Converted product links', 'smcstylus-wooproduct-converter' ),
		'🔗 ' . __( 'Product links', 'smcstylus-wooproduct-converter' ),
		'manage_woocommerce',
		'smcstylus-product-links',
		'smc__render_conversion_links_tab'
	);

	add_submenu_page(
		'smcstylus-wooproduct-converter',
		__( 'Already converted products', 'smcstylus-wooproduct-converter' ),
		'📄 ' . __( 'Existing converted', 'smcstylus-wooproduct-converter' ),
		'manage_woocommerce',
		'smcstylus-existing-converted',
		'smc__render_existing_converted_tab'
	);
});

// Main screen with tabs
/**
 * One long operation at a time (a double click, a second tab, a refresh of the POST): an atomic option, not a transient.
 *
 * @return bool True when the lock was taken.
 */
function smc__lock( $name ) {
	$key = 'smc__lock_' . sanitize_key( $name );
	if ( add_option( $key, time(), '', 'no' ) ) {
		return true;
	}
	if ( time() - (int) get_option( $key ) > 15 * MINUTE_IN_SECONDS ) { // A run that died: take over.
		update_option( $key, time(), false );
		return true;
	}
	return false;
}

function smc__unlock( $name ) {
	delete_option( 'smc__lock_' . sanitize_key( $name ) );
}

function smc__busy_notice() {
	echo '<div class="notice notice-warning"><p>⏳ ' . esc_html__( 'Another conversion or restore is still running. Wait for it to finish.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
}

/**
 * The translation of a product in another language, or 0. Without the WPML plugin the filter hands back the same ID,
 * which must not be read as "a translation exists".
 */
function smc__translation_id( $post_id, $language = 'ro' ) {
	if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
		return 0;
	}
	$translated = apply_filters( 'wpml_object_id', $post_id, 'product', false, $language );
	return $translated && (int) $translated !== (int) $post_id ? (int) $translated : 0;
}

function smc__product_converter_page() {
	if ( ! current_user_can('manage_woocommerce') ) {
		return;
	}

	// Backups made by older versions sat in wp-content/ where the web server serves them: move them away.
	smc__secure_legacy_backups();

	// Handle actions
	if ( isset($_POST['smc__create_backup']) && check_admin_referer('smc__backup_action') ) {
		smc__create_sql_backup();
	}
	if ( isset($_POST['smc__restore_db']) && check_admin_referer('smc__restore_db_action') ) {
		smc__restore_sql_backup();
	}
	if ( isset($_POST['smc__mark_draft_again']) && check_admin_referer('smc__mark_draft_action') ) {
		$changed = [];
		foreach ( (array) get_option('smc__converted_from_ids', []) as $id ) {
			$post = get_post($id);
			if ( $post && 'product' === $post->post_type && 'draft' !== $post->post_status ) {
				wp_update_post([ 'ID' => $id, 'post_status' => 'draft' ]);
				$changed[] = '<a href="' . esc_url( (string) get_edit_post_link($id)) . '" target="_blank">' . esc_html($post->post_title) . ' (ID: ' . (int) $id . ')</a>';
			}
		}
		if ( ! empty($changed) ) {
			echo '<div class="notice notice-success"><p>🔄 ' . esc_html__( 'Products marked as draft again:', 'smcstylus-wooproduct-converter' ) . '</p><ul><li>' . implode('</li><li>', $changed) . '</li></ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every list item is built with esc_url()/esc_html() above.
		} else {
			echo '<div class="notice notice-info"><p>ℹ️ ' . esc_html__( 'No products to mark as draft.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		}
	}
	if ( isset($_POST['smc__delete_duplicates']) && check_admin_referer('smc__delete_duplicates_action') ) {
		$seen = [];
		$deleted = [];
		$products = get_posts([
			'post_type' => 'product',
			'posts_per_page' => -1,
			'post_status' => [ 'publish', 'draft' ],
			'meta_query' => [
				[ 'key' => '_smc_created_from_variable_id', 'compare' => 'EXISTS' ],
				[ 'key' => '_smc_color_value', 'compare' => 'EXISTS' ],
			],
			// Oldest first: the original is the one that may already have orders and reviews, a later copy is the duplicate.
			'orderby' => 'ID',
			'order' => 'ASC',
			'suppress_filters' => true,
		]);
		foreach ( $products as $p ) {
			$parent_id = get_post_meta($p->ID, '_smc_created_from_variable_id', true);
			$color = get_post_meta($p->ID, '_smc_color_value', true);
			$details = apply_filters('wpml_post_language_details', null, $p->ID);
			$lang = is_array($details) && ! empty($details['language_code']) ? $details['language_code'] : '';
			if ( '' === $lang ) {
				continue; // Language unknown (WPML off, links missing): an EN and an RO product would look like duplicates.
			}
			$key = $parent_id . '::' . strtolower($color) . '::' . $lang;
			if ( isset($seen[ $key ]) ) {
				wp_delete_post($p->ID, true);
				$deleted[] = $p->post_title . ' (ID: ' . $p->ID . ', ' . $lang . ')';
			} else {
				$seen[ $key ] = $p->ID;
			}
		}
		if ( $deleted ) {
			echo '<div class="notice notice-success"><p>🧹 ' . esc_html__( 'Duplicate products deleted:', 'smcstylus-wooproduct-converter' ) . '</p><ul><li>' . implode('</li><li>', array_map('esc_html', $deleted)) . '</li></ul></div>';
		} else {
			echo '<div class="notice notice-info"><p>✅ ' . esc_html__( 'No duplicates found.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		}
	}
	if ( isset($_POST['smc__publish_drafted']) && check_admin_referer('smc__publish_drafted_action') ) {
		// Only the variable products this plugin converted (EN and their RO translations), not every draft of the shop.
		$published = [];
		foreach ( (array) get_option('smc__converted_from_ids', []) as $id ) {
			$post = get_post($id);
			if ( $post && 'product' === $post->post_type && 'publish' !== $post->post_status ) {
				wp_update_post([ 'ID' => $id, 'post_status' => 'publish' ]);
				$published[] = '<a href="' . esc_url( (string) get_edit_post_link($id)) . '" target="_blank">' . esc_html($post->post_title) . ' (ID: ' . (int) $id . ')</a>';
			}
		}
		if ( ! empty($published) ) {
			echo '<div class="notice notice-success"><p>✅ ' . esc_html__( 'Variable products published:', 'smcstylus-wooproduct-converter' ) . '</p><ul><li>' . implode('</li><li>', $published) . '</li></ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every list item is built with esc_url()/esc_html() above.
		} else {
			echo '<div class="notice notice-warning"><p>⚠️ ' . esc_html__( 'No draft variable product found to publish.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		}
	}
	if ( isset($_POST['smc__delete_drafted']) && check_admin_referer('smc__delete_drafted_action') ) {
		smc__delete_drafted_variable_products();
	}
	if ( isset($_POST['smc__delete_derived']) && check_admin_referer('smc__delete_derived_action') ) {
		smc__delete_derived_simple_products();
	}
	if ( ( isset($_POST['smc__run_converter']) || isset($_POST['smc__run_dryrun']) || isset($_POST['smc__run_dryrun_debug']) || isset($_POST['smc__run_list']) ) && check_admin_referer('smc__convert_action') ) {
		if ( isset($_POST['smc__run_list']) ) {
			smc__list_all_variable_products();
			return;
		}
		$dry_run = isset($_POST['smc__run_dryrun']) || isset($_POST['smc__run_dryrun_debug']);
		$debug_mode = isset($_POST['smc__run_dryrun_debug']);
		smc__run_conversion($dry_run, $debug_mode);
		return;
	}

	// Tabbed interface
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'SMCStylus WooProduct Converter', 'smcstylus-wooproduct-converter' ); ?></h1>
		<nav class="nav-tab-wrapper">
			<a href="#test" class="nav-tab nav-tab-active"><?php echo esc_html__( 'Test', 'smcstylus-wooproduct-converter' ); ?></a>
			<a href="#conversie" class="nav-tab"><?php echo esc_html__( 'Conversion', 'smcstylus-wooproduct-converter' ); ?></a>
			<a href="#altele" class="nav-tab"><?php echo esc_html__( 'Other', 'smcstylus-wooproduct-converter' ); ?></a>
		</nav>
		<div class="tab-content">
			<!-- Test tab -->
			<div id="test" class="tab-pane active">
				<h2><?php echo esc_html__( 'Testing and simulation', 'smcstylus-wooproduct-converter' ); ?></h2>
				<form method="post" style="margin-bottom: 1em;">
					<?php wp_nonce_field('smc__convert_action'); ?>
					<input type="submit" name="smc__run_list" class="button button-secondary" value="🔍 <?php echo esc_attr__( 'List variable products (EN + RO)', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<form method="post" style="margin-bottom: 1em;">
					<?php wp_nonce_field('smc__convert_action'); ?>
					<input type="submit" name="smc__run_dryrun" class="button button-secondary" value="🧪 <?php echo esc_attr__( 'Dry run (simulation)', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<form method="post" style="margin-bottom: 1em;">
					<?php wp_nonce_field('smc__convert_action'); ?>
					<input type="submit" name="smc__run_dryrun_debug" class="button button-secondary" value="🔍 <?php echo esc_attr__( 'Dry run with debug output', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<p><em><?php echo esc_html__( 'Note: both dry runs simulate the conversion without changing any data.', 'smcstylus-wooproduct-converter' ); ?></em></p>
			</div>
			<!-- Conversion tab -->
			<div id="conversie" class="tab-pane">
				<h2><?php echo esc_html__( 'Conversion actions', 'smcstylus-wooproduct-converter' ); ?></h2>
				<form method="post" style="margin-bottom: 1em;">
					<?php wp_nonce_field('smc__convert_action'); ?>
					<input type="submit" name="smc__run_converter" class="button button-primary" value="✅ <?php echo esc_attr__( 'Run the conversion', 'smcstylus-wooproduct-converter' ); ?>" onclick="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Are you sure you want to run the conversion? Make sure you have a backup!', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
				</form>
				<form method="post" style="margin-bottom: 1em;" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Are you sure you want to delete the duplicate simple products (same colour and same parent)?', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
					<?php wp_nonce_field('smc__delete_duplicates_action'); ?>
					<input type="submit" name="smc__delete_duplicates" class="button button-secondary" value="🧹 <?php echo esc_attr__( 'Delete duplicate simple products', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<form method="post" style="margin-bottom: 1em;" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Are you sure you want to delete all derived simple products (EN and RO)?', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
					<?php wp_nonce_field('smc__delete_derived_action'); ?>
					<input type="submit" name="smc__delete_derived" class="button button-secondary" value="🗑️ <?php echo esc_attr__( 'Delete derived simple products (EN and RO)', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<form method="post" style="margin-bottom: 1em;" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Are you sure you want to publish all converted variable products, EN and RO (now drafts)?', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
					<?php wp_nonce_field('smc__publish_drafted_action'); ?>
					<input type="submit" name="smc__publish_drafted" class="button button-secondary" value="📤 <?php echo esc_attr__( 'Publish variable products EN + RO (draft)', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
			</div>
			<!-- Other tab -->
			<div id="altele" class="tab-pane">
				<h2><?php echo esc_html__( 'Other actions', 'smcstylus-wooproduct-converter' ); ?></h2>
				<form method="post" style="margin-bottom: 1em;">
					<?php wp_nonce_field('smc__backup_action'); ?>
					<input type="submit" name="smc__create_backup" class="button button-secondary" value="💾 <?php echo esc_attr__( 'Create a products backup', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<form method="post" style="margin-bottom: 1em;" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Restore the latest products backup? Every product (with its meta, categories and translation links) goes back to the state in the file; products created after the backup disappear. A copy of the current state is saved first.', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
					<?php wp_nonce_field('smc__restore_db_action'); ?>
					<input type="submit" name="smc__restore_db" class="button button-secondary" value="🗂️ <?php echo esc_attr__( 'Restore SQL backup (products only)', 'smcstylus-wooproduct-converter' ); ?>">
					<?php $smc_latest = smc__latest_backup(); ?>
					<p><em>📎 <?php echo wp_kses( __( 'Backups are kept in <strong>wp-content/uploads/smc-wooproduct-converter-backups/</strong>, a folder closed to the web. If the automatic restore fails, import the latest file by hand (for example with wp db import).', 'smcstylus-wooproduct-converter' ), array( 'strong' => array() ) ); ?></em></p>
					<p><em><?php echo $smc_latest ? esc_html( sprintf( /* translators: 1: file name, 2: size */ __( 'Latest backup: %1$s (%2$s)', 'smcstylus-wooproduct-converter' ), basename( $smc_latest ), size_format( filesize( $smc_latest ) ) ) ) : esc_html__( 'There is no backup yet.', 'smcstylus-wooproduct-converter' ); ?></em></p>
				</form>
				<form method="post" style="margin-bottom: 1em;" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Are you sure you want to mark all original variable products, EN and RO, as draft again?', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
					<?php wp_nonce_field('smc__mark_draft_action'); ?>
					<input type="submit" name="smc__mark_draft_again" class="button button-secondary" value="🔒 <?php echo esc_attr__( 'Mark all converted variable products as draft', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
				<form method="post" style="margin-bottom: 1em;" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Are you sure you want to delete all variable products, EN and RO, that were set to draft?', 'smcstylus-wooproduct-converter' ) ) ); ?>);">
					<?php wp_nonce_field('smc__delete_drafted_action'); ?>
					<input type="submit" name="smc__delete_drafted" class="button button-secondary" value="🗑️ <?php echo esc_attr__( 'Delete variable products EN + RO (draft)', 'smcstylus-wooproduct-converter' ); ?>">
				</form>
			</div>
		</div>
	</div>
	<script>
		jQuery(document).ready(function($) {
			$('.nav-tab').click(function(e) {
				e.preventDefault();
				$('.nav-tab').removeClass('nav-tab-active');
				$(this).addClass('nav-tab-active');
				$('.tab-pane').removeClass('active');
				$($(this).attr('href')).addClass('active');
			});
		});
	</script>
	<style>
		.tab-content { margin-top: 20px; }
		.tab-pane { display: none; }
		.tab-pane.active { display: block; }
		.nav-tab { cursor: pointer; }
	</style>
	<?php
}

/**
 * Folder for the backup files, closed to the web (the files hold product content and meta).
 *
 * @return string Absolute path with a trailing slash, or '' when it cannot be created.
 */
function smc__backup_dir() {
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( apply_filters( 'smc__wooproduct_converter_backup_dir', trailingslashit( $uploads['basedir'] ) . 'smc-wooproduct-converter-backups' ) );
	if ( ! wp_mkdir_p( $dir ) ) {
		return '';
	}
	// Apache and nginx-with-htaccess servers refuse every request; the random part of each file name covers the rest.
	if ( ! file_exists( $dir . '.htaccess' ) ) {
		file_put_contents( $dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
	}
	if ( ! file_exists( $dir . 'index.php' ) ) {
		file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
	}
	return $dir;
}

/**
 * Backups written by version 1.0.1 and before sit in wp-content/, where the web server serves them, with a guessable
 * name. Move them (nothing is deleted) into the closed folder.
 */
function smc__secure_legacy_backups() {
	$dir = smc__backup_dir();
	if ( '' === $dir ) {
		return;
	}
	$stuck = 0;
	foreach ( (array) glob( WP_CONTENT_DIR . '/smc-products-backup-*.sql' ) as $file ) {
		if ( ! rename( $file, $dir . 'legacy-' . wp_generate_password( 12, false ) . '-' . basename( $file ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			++$stuck;
		}
	}
	if ( $stuck ) {
		/* translators: %d: number of files */
		echo '<div class="notice notice-error"><p>' . sprintf( esc_html__( '%d old backup file(s) in wp-content/ could not be moved and can be downloaded from the web. Move or delete them by hand.', 'smcstylus-wooproduct-converter' ), (int) $stuck ) . '</p></div>';
	}
}

/** Does the file end with the marker a finished backup gets? */
function smc__backup_is_complete( $file ) {
	$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $handle ) {
		return false;
	}
	fseek( $handle, -64, SEEK_END );
	$tail = (string) fread( $handle, 64 );
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return false !== strpos( $tail, '-- END OF BACKUP' );
}

/** @return string|null Newest backup of the current format, or null. */
function smc__latest_backup() {
	$dir = smc__backup_dir();
	if ( '' === $dir ) {
		return null;
	}
	$latest = null;
	foreach ( (array) glob( $dir . 'products-*.sql' ) as $file ) {
		if ( ! smc__backup_is_complete( $file ) ) {
			continue; // A backup that was cut short (killed request, full disk) is never "the latest".
		}
		if ( ! $latest || filemtime( $file ) > filemtime( $latest ) ) {
			$latest = $file;
		}
	}
	return $latest;
}

/** The statement that selects the product posts every backup statement is scoped to. */
function smc__product_ids_sql() {
	global $wpdb;
	return "SELECT ID FROM `{$wpdb->posts}` WHERE post_type IN ('product','product_variation')";
}

/** Tables a backup covers and their scoping: [ table, delete where, select where, order columns ]. */
function smc__backup_scopes() {
	global $wpdb;
	$ids    = smc__product_ids_sql();
	$scopes = array(
		array( 'table' => $wpdb->postmeta, 'where' => "post_id IN ($ids)", 'key' => array( 'meta_id' ) ),
		array( 'table' => $wpdb->term_relationships, 'where' => "object_id IN ($ids)", 'key' => array( 'object_id', 'term_taxonomy_id' ) ),
	);
	$icl = $wpdb->prefix . 'icl_translations';
	if ( $icl === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $icl ) ) ) ) {
		$scopes[] = array( 'table' => $icl, 'where' => "element_type IN ('post_product','post_product_variation')", 'key' => array( 'translation_id' ) );
	}
	$scopes[] = array( 'table' => $wpdb->posts, 'where' => "post_type IN ('product','product_variation')", 'key' => array( 'ID' ) );
	return $scopes;
}

/** One INSERT statement per row, on one line (values escaped, newlines as \n). */
function smc__insert_line( $table, array $row ) {
	global $wpdb;
	$columns = array();
	$values  = array();
	foreach ( $row as $column => $value ) {
		$columns[] = '`' . str_replace( '`', '', $column ) . '`';
		$values[]  = null === $value ? 'NULL' : "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $value ) ) . "'";
	}
	return "INSERT INTO `$table` (" . implode( ',', $columns ) . ') VALUES (' . implode( ',', $values ) . ");\n";
}

/**
 * Create the products backup: the product posts (products and variations, every status), their meta, their term links
 * and the WPML links of those products. Row by row from the database to the file, so a big catalogue does not need big
 * memory. The file is plain SQL that can also be imported by hand; restoring it replaces exactly these rows.
 *
 * @param bool   $quiet  Print no notice (used by the restore for its safety copy).
 * @param string $prefix File name prefix: 'products' for a backup, 'safety' for the copy a restore makes first.
 * @return string|false Path of the file, false on failure.
 */
function smc__create_sql_backup( $quiet = false, $prefix = 'products' ) {
	global $wpdb;

	$dir = smc__backup_dir();
	if ( '' === $dir ) {
		if ( ! $quiet ) {
			echo '<div class="notice notice-error"><p><strong>❌ ' . esc_html__( 'Backup error:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . esc_html__( 'Could not create the backup folder.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		}
		return false;
	}

	$file   = $dir . sanitize_key( $prefix ) . '-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 16, false ) . '.sql';
	$old_umask = umask( 0177 ); // Owner-only from the first byte, not after a chmod.
	$handle    = fopen( $file, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	umask( $old_umask );
	if ( ! $handle ) {
		if ( ! $quiet ) {
			echo '<div class="notice notice-error"><p><strong>❌ ' . esc_html__( 'Backup error:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . esc_html__( 'Could not write the backup file.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		}
		return false;
	}
	chmod( $file, 0600 );

	$ok = true;
	try {
		fwrite( $handle, "-- SMCStylus WooProduct Converter backup v2\n" );
		fwrite( $handle, '-- created: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n" );
		fwrite( $handle, "-- posts-table: {$wpdb->posts}\n" );
		fwrite( $handle, "-- scope: product and product_variation posts, their meta, term links and WPML links. Importing replaces exactly these rows.\n" );
		fwrite( $handle, "START TRANSACTION;\n" );

		$scopes = smc__backup_scopes();
		foreach ( $scopes as $scope ) {
			fwrite( $handle, "DELETE FROM `{$scope['table']}` WHERE {$scope['where']};\n" );
		}

		// Parents before their meta is not needed (no foreign keys), but posts last keeps the file readable top to bottom.
		foreach ( array_reverse( $scopes ) as $scope ) {
			$table = $scope['table'];
			$keys  = $scope['key'];
			$last  = array_fill_keys( $keys, 0 );
			do {
				$conditions = array();
				if ( 1 === count( $keys ) ) {
					$conditions[] = $wpdb->prepare( '`' . $keys[0] . '` > %d', $last[ $keys[0] ] );
				} else {
					$conditions[] = $wpdb->prepare( '(`' . $keys[0] . '` > %d OR (`' . $keys[0] . '` = %d AND `' . $keys[1] . '` > %d))', $last[ $keys[0] ], $last[ $keys[0] ], $last[ $keys[1] ] );
				}
				$order = '`' . implode( '`, `', $keys ) . '`';
				$rows  = $wpdb->get_results( "SELECT * FROM `$table` WHERE {$scope['where']} AND " . implode( ' AND ', $conditions ) . " ORDER BY $order LIMIT 500", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( null === $rows ) {
					throw new Exception( $wpdb->last_error ? $wpdb->last_error : 'query failed' );
				}
				foreach ( $rows as $row ) {
					if ( false === fwrite( $handle, smc__insert_line( $table, $row ) ) ) {
						throw new Exception( __( 'Could not write the backup file.', 'smcstylus-wooproduct-converter' ) );
					}
				}
				if ( $rows ) {
					$end = end( $rows );
					foreach ( $keys as $key ) {
						$last[ $key ] = (int) $end[ $key ];
					}
				}
			} while ( 500 === count( $rows ) );
		}
		fwrite( $handle, "COMMIT;\n-- END OF BACKUP\n" );
	} catch ( Exception $e ) {
		$ok = false;
		error_log( 'SMC Backup Error: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		if ( ! $quiet ) {
			echo '<div class="notice notice-error"><p><strong>❌ ' . esc_html__( 'Backup error:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . esc_html( $e->getMessage() ) . '</p></div>';
		}
	}
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

	if ( ! $ok ) {
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The unfinished file this call created.
		return false;
	}
	if ( ! $quiet ) {
		echo '<div class="notice notice-success"><p><strong>✅ ' . esc_html__( 'Products backup saved:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . esc_html( basename( $file ) ) . ' (' . esc_html( size_format( filesize( $file ) ) ) . ')</p></div>';
	}
	return $file;
}

/** The enabled variations of a variable product that carry one colour (a colour can come in several sizes). */
function smc__colour_variations( $product, $colour_key, $colour ) {
	$found = array();
	foreach ( $product->get_children() as $child_id ) {
		$variation = wc_get_product( $child_id );
		if ( $variation && 'publish' === $variation->get_status() && 0 === strcasecmp( (string) $variation->get_attribute( $colour_key ), (string) $colour ) ) {
			$found[] = $variation;
		}
	}
	return $found;
}

/**
 * Price and stock of a simple product made from a variable one. A variable product keeps no price of its own (its
 * variations do): an empty price is taken from the colour's variations (the lowest one), and the stock is the stock of
 * that colour (summed when every variation manages it, "in stock" when any is), never the parent's aggregate.
 *
 * @param WC_Product   $simple     The new product.
 * @param WC_Product   $source     Variable product it comes from.
 * @param WC_Product[] $variations Enabled variations of the colour (may be empty).
 * @param array        $fallback   Regular and sale price to use when neither the source nor a variation has one.
 */
function smc__apply_price_and_stock( $simple, $source, array $variations, array $fallback = array() ) {
	$regular = $source->get_regular_price();
	$sale    = $source->get_sale_price();
	if ( '' === (string) $regular ) {
		foreach ( $variations as $variation ) {
			$price = $variation->get_regular_price();
			if ( '' !== (string) $price && ( '' === (string) $regular || (float) $price < (float) $regular ) ) {
				$regular = $price;
				$sale    = $variation->get_sale_price();
			}
		}
	}
	if ( '' === (string) $regular && isset( $fallback['regular'] ) ) {
		$regular = $fallback['regular'];
		$sale    = isset( $fallback['sale'] ) ? $fallback['sale'] : '';
	}
	$simple->set_regular_price( $regular );
	$simple->set_sale_price( $sale );

	if ( ! $variations ) {
		$simple->set_manage_stock( $source->get_manage_stock() );
		$simple->set_stock_quantity( $source->get_stock_quantity() );
		$simple->set_stock_status( $source->get_stock_status() );
		return;
	}

	$statuses = array_map( static function ( $variation ) {
		return $variation->get_stock_status();
	}, $variations );
	$managed  = array_filter( $variations, static function ( $variation ) {
		return true === $variation->get_manage_stock( 'edit' );
	} );
	if ( in_array( 'instock', $statuses, true ) ) {
		$status = 'instock';
	} elseif ( in_array( 'onbackorder', $statuses, true ) ) {
		$status = 'onbackorder';
	} else {
		$status = 'outofstock';
	}
	if ( count( $managed ) === count( $variations ) ) {
		$simple->set_manage_stock( true );
		$simple->set_stock_quantity( array_sum( array_map( static function ( $variation ) {
			return (int) $variation->get_stock_quantity();
		}, $variations ) ) );
	} else {
		$simple->set_manage_stock( false );
	}
	$simple->set_stock_status( $status );
}

/** Meta keys that must NOT be copied from the variable product to the simple one it is split into. */
function smc__excluded_meta_keys() {
	return apply_filters( 'smc__wooproduct_converter_excluded_meta', [
		'_sku', '_price', '_stock', '_stock_status', '_thumbnail_id', '_product_image_gallery',
		// Describe the variable product itself: its attributes (all colours, flagged for variations) would overwrite
		// the single-colour attributes just built, and the variation prices, ratings and edit state mean nothing here.
		'_product_attributes', '_default_attributes', '_children',
		'_min_variation_price', '_max_variation_price', '_min_variation_regular_price', '_max_variation_regular_price',
		'_min_variation_sale_price', '_max_variation_sale_price', '_min_price_variation_id', '_max_price_variation_id',
		'_min_regular_price_variation_id', '_max_regular_price_variation_id', '_min_sale_price_variation_id', '_max_sale_price_variation_id',
		'_wc_average_rating', '_wc_review_count', '_wc_rating_count', 'total_sales', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date',
		'_smc_created_from_variable_id', '_smc_color_value',
	] );
}

/** Shipping class, brands and every other product taxonomy that is not handled one by one (categories, tags, attributes, type, visibility). */
function smc__copy_other_taxonomies( $from_id, $to_id ) {
	foreach ( get_object_taxonomies('product') as $taxonomy ) {
		if ( in_array($taxonomy, [ 'product_type', 'product_cat', 'product_tag', 'product_visibility' ], true) || 0 === strpos($taxonomy, 'pa_') ) {
			continue;
		}
		$ids = wp_get_object_terms($from_id, $taxonomy, [ 'fields' => 'ids' ]);
		if ( ! is_wp_error($ids) && $ids ) {
			wp_set_object_terms($to_id, array_map('intval', $ids), $taxonomy);
		}
	}
}

/** The WPML translation group of a product; a new one when it has none. 0 when it cannot be determined. */
function smc__trid_for( $post_id ) {
	global $wpdb;
	$trid = apply_filters('wpml_element_trid', null, $post_id, 'post_product');
	if ( $trid ) {
		return (int) $trid;
	}
	$table = $wpdb->prefix . 'icl_translations';
	if ( $table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) ) {
		return 0;
	}
	$max = $wpdb->get_var("SELECT MAX(trid) FROM `$table`"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return null === $max ? 0 : (int) $max + 1;
}

/** Copy the other post meta of one product to another; slashed, because update_post_meta() unslashes (backslashes survive). */
function smc__copy_post_meta( $from_id, $to_id ) {
	$excluded = smc__excluded_meta_keys();
	foreach ( get_post_meta( $from_id ) as $key => $values ) {
		if ( in_array( $key, $excluded, true ) || 0 === strpos( $key, '_icl_' ) || 0 === strpos( $key, '_wpml_' ) ) {
			continue;
		}
		$values = array_map( 'maybe_unserialize', $values );
		if ( 1 === count( $values ) ) {
			update_post_meta( $to_id, $key, wp_slash( $values[0] ) );
		} else {
			delete_post_meta( $to_id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $to_id, $key, wp_slash( $value ) );
			}
		}
	}
}

// Convert the products
function smc__run_conversion( $dry_run = false, $debug_mode = false ) {
	global $wpdb;
	$created_ids = [];
	$drafted_ids = [];
	$planned     = 0;

	wp_raise_memory_limit('admin');
	if ( function_exists('set_time_limit') ) {
		set_time_limit(0); // A big catalogue takes minutes; one transaction either completes or is rolled back.
	}

	if ( ! $dry_run && ! smc__lock('run') ) {
		smc__busy_notice();
		return;
	}

	try {
		if ( ! $dry_run ) {
			$wpdb->query('START TRANSACTION');
		}

		$attribute_positions = array(
			'pa_color' => 0,
			'weight' => 5,
			'pa_coverage-per-box' => 4,
			'pa_dimensions' => 1,
			'pa_thickness' => 2,
			'pa_pieces-per-box' => 3,
			'pa_reaction-to-fire' => 7,
			'pa_material' => 6,
			'pa_m-classification' => 8,
			'pa_installation' => 9,
		);

		$products = get_posts([
			'post_type' => 'product',
			'posts_per_page' => -1,
			'post_status' => 'publish',
			'suppress_filters' => true,
			'tax_query' => [
				[
					'taxonomy' => 'product_type',
					'field' => 'slug',
					'terms' => 'variable',
				],
			],
		]);

		if ( $dry_run ) {
			echo '<div class="wrap"><h2>🧪 ' . esc_html__( 'Dry run: products that will be created', 'smcstylus-wooproduct-converter' ) . '</h2>';
			echo '<div id="smc-dry-run-accordion" class="accordion">';
		}

		foreach ( $products as $product_post ) {
			$lang_info = apply_filters('wpml_post_language_details', null, $product_post->ID);
			if ( $dry_run && $debug_mode ) {
				/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
				echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: detected language for %1$s: %2$s', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title), esc_html($lang_info['language_code'] ?? __( 'undefined', 'smcstylus-wooproduct-converter' )) ) . '</p></div>';
			}
			if ( ( $lang_info['language_code'] ?? '' ) !== 'en' ) {
				if ( $dry_run && $debug_mode ) {
					/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
					echo '<div class="notice notice-warning"><p>❌ ' . sprintf( esc_html__( 'Skipped: %s — language is not EN', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title) ) . '</p></div>';
				}
				continue;
			}

			$product = wc_get_product($product_post->ID);
			$attributes = $product->get_attributes();
			$color_key = null;
			$color_attribute = null;

			if ( $dry_run && $debug_mode ) {
				$attr_names = array_keys($attributes);
				/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
				echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: available attributes for product %1$s: %2$s', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title), ( empty($attr_names) ? esc_html__( 'No attribute', 'smcstylus-wooproduct-converter' ) : esc_html(implode(', ', $attr_names)) ) ) . '</p></div>';
			}

			// The attribute called "color" (or "pa_color") wins over one that only contains the word (pa_frame-color).
			foreach ( $attributes as $key => $attr ) {
				if ( in_array(strtolower($key), [ 'color', 'pa_color', 'colour', 'pa_colour' ], true) ) {
					$color_key = $key;
					$color_attribute = $attr;
					break;
				}
			}
			if ( ! $color_key ) {
				foreach ( $attributes as $key => $attr ) {
					if ( stripos($key, 'color') !== false || stripos($attr->get_name(), 'color') !== false ) {
						$color_key = $key;
						$color_attribute = $attr;
						break;
					}
				}
			}

			if ( ! $color_key ) {
				if ( $dry_run && $debug_mode ) {
					/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
					echo '<div class="notice notice-warning"><p>❌ ' . sprintf( esc_html__( 'Skipped: %s — no colour attribute', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title) ) . '</p></div>';
				}
				continue;
			}

			if ( $dry_run && $debug_mode ) {
				/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
				echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: colour key for product %1$s: %2$s (taxonomy: %3$s)', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title), esc_html($color_key), ( $color_attribute->is_taxonomy() ? esc_html__( 'Yes', 'smcstylus-wooproduct-converter' ) : esc_html__( 'No', 'smcstylus-wooproduct-converter' ) ) ) . '</p></div>';
			}

			$terms_en = [];
			if ( $color_attribute->is_taxonomy() ) {
				$terms_en = wc_get_product_terms($product->get_id(), $color_key, [ 'fields' => 'names' ]);
			} else {
				foreach ( $product->get_children() as $child_id ) {
					$variation = wc_get_product($child_id);
					if ( ! $variation ) {
						continue;
					}
					$color_val = $variation->get_attribute($color_key);
					if ( $color_val && ! in_array($color_val, $terms_en, true) ) {
						$terms_en[] = $color_val;
					}
				}
			}

			if ( $dry_run && $debug_mode ) {
				/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
				echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: colour terms for product %1$s: %2$s', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title), ( empty($terms_en) ? esc_html__( 'No term', 'smcstylus-wooproduct-converter' ) : esc_html(implode(', ', $terms_en)) ) ) . '</p></div>';
			}

			if ( empty($terms_en) ) {
				if ( $dry_run && $debug_mode ) {
					$reasons = [];
					/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
					$reasons[] = sprintf( __( 'no value in attribute %s', 'smcstylus-wooproduct-converter' ), $color_key );
					$variations = $product->get_children();
					if ( empty($variations) ) {
						$reasons[] = __( 'it has no variations', 'smcstylus-wooproduct-converter' );
					} else {
						/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
						$reasons[] = sprintf( __( 'the variations have no values for %s', 'smcstylus-wooproduct-converter' ), $color_key );
					}
					/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
					echo '<div class="notice notice-warning"><p>❌ ' . sprintf( esc_html__( 'Skipped: %1$s — %2$s', 'smcstylus-wooproduct-converter' ), esc_html($product_post->post_title), esc_html(implode('; ', $reasons)) ) . '</p></div>';
				}
				continue;
			}

			$ro_id = smc__translation_id($product_post->ID, 'ro');
			$ro_product = $ro_id ? wc_get_product($ro_id) : null;

			$existing_products = [];
			$existing_query = get_posts([
				'post_type' => 'product',
				'posts_per_page' => -1,
				'post_status' => [ 'publish', 'draft' ],
				'meta_query' => [
					[ 'key' => '_smc_created_from_variable_id', 'value' => $product_post->ID ],
					[ 'key' => '_smc_color_value', 'compare' => 'EXISTS' ],
				],
				'fields' => 'ids',
				'suppress_filters' => true,
			]);
			foreach ( $existing_query as $existing_id ) {
				$color = get_post_meta($existing_id, '_smc_color_value', true);
				$lang = apply_filters('wpml_post_language_details', null, $existing_id)['language_code'] ?? 'en';
				$existing_products[ $color . '::' . $lang ] = $existing_id;
				if ( $dry_run && $debug_mode ) {
					/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
					echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: existing product found - colour: %1$s, language: %2$s, ID: %3$d', 'smcstylus-wooproduct-converter' ), esc_html($color), esc_html($lang), (int) $existing_id ) . '</p></div>';
				}
			}

			foreach ( array_unique($terms_en) as $index => $term_en ) {
				if ( $dry_run && $debug_mode ) {
					/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
					echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: processing term %1$s for product %2$s', 'smcstylus-wooproduct-converter' ), esc_html($term_en), esc_html($product_post->post_title) ) . '</p></div>';
				}

				if ( isset($existing_products[ $term_en . '::en' ]) ) {
					if ( $dry_run && $debug_mode ) {
						/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
						echo '<div class="notice notice-warning"><p>⚠️ ' . sprintf( esc_html__( 'Skipped (EN already exists): %s', 'smcstylus-wooproduct-converter' ), esc_html($product->get_name() . ' ' . $term_en) ) . '</p></div>';
					}
					continue;
				}

				$title = $product->get_name() . ' ' . $term_en;
				$slug = sanitize_title($product->get_name() . '-' . $term_en);
				if ( get_page_by_path($slug, OBJECT, 'product') ) {
					$slug .= '-' . uniqid();
				}

				$image_id = $product->get_image_id();
				$image_source = __( 'variable product', 'smcstylus-wooproduct-converter' );
				$swatch_image_id = null;

				if ( $color_attribute->is_taxonomy() ) {
					$term = get_term_by('name', $term_en, $color_key);

					if ( $dry_run && $debug_mode ) {
						if ( $term && ! is_wp_error($term) ) {
							/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
							echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: term found for %1$s (ID: %2$d, taxonomy: %3$s)', 'smcstylus-wooproduct-converter' ), esc_html($term_en), (int) $term->term_id, esc_html($color_key) ) . '</p></div>';
						} else {
							/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
							echo '<div class="notice notice-error"><p>' . sprintf( esc_html__( 'Debug: term %1$s was NOT found in taxonomy %2$s', 'smcstylus-wooproduct-converter' ), esc_html($term_en), esc_html($color_key) ) . '</p></div>';
						}
					}

					if ( $term && ! is_wp_error($term) ) {
						if ( $dry_run && $debug_mode ) {
							$term_meta = get_term_meta($term->term_id);
							/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
							echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: term meta for %1$s (ID: %2$d):', 'smcstylus-wooproduct-converter' ), esc_html($term_en), (int) $term->term_id ) . ' <pre>' . esc_html(print_r($term_meta, true)) . '</pre></p></div>';
						}

						$possible_meta_keys = [
							'product_attribute_image',
							'swatch_options',
							'woo_variation_swatches_image',
							'image',
							'thumbnail_id',
						];
						foreach ( $possible_meta_keys as $meta_key ) {
							$meta_value = get_term_meta($term->term_id, $meta_key, true);
							if ( $meta_value ) {
								if ( $meta_key === 'swatch_options' && is_array($meta_value) ) {
									foreach ( $meta_value as $option ) {
										if ( isset($option['attributes']) && is_array($option['attributes']) ) {
											foreach ( $option['attributes'] as $attr ) {
												if ( isset($attr['image']) && wp_attachment_is_image($attr['image']) ) {
													$swatch_image_id = $attr['image'];
													break 2;
												}
											}
										}
									}
								} elseif ( wp_attachment_is_image($meta_value) ) {
									$swatch_image_id = $meta_value;
									break;
								}
							}
						}
					}
				} else {
					foreach ( $product->get_children() as $child_id ) {
						$variation = wc_get_product($child_id);
						if ( $variation && $variation->get_attribute($color_key) === $term_en ) {
							if ( $dry_run && $debug_mode ) {
								$variation_meta = get_post_meta($child_id);
								/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
								echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: variation meta for %1$s (variation ID: %2$d):', 'smcstylus-wooproduct-converter' ), esc_html($term_en), (int) $child_id ) . ' <pre>' . esc_html(print_r($variation_meta, true)) . '</pre></p></div>';
							}

							$swatch_image_id = get_post_meta($child_id, '_thumbnail_id', true);

							if ( $dry_run && $debug_mode ) {
								/* translators: the placeholders are product names, attribute keys, IDs or counts shown in the report. */
								echo '<div class="notice notice-info"><p>' . sprintf( esc_html__( 'Debug: image selected for %1$s: ID %2$s', 'smcstylus-wooproduct-converter' ), esc_html($term_en), esc_html($swatch_image_id ?: __( 'None', 'smcstylus-wooproduct-converter' )) ) . '</p></div>';
							}
							break;
						}
					}
				}

				if ( $swatch_image_id && wp_attachment_is_image($swatch_image_id) ) {
					$image_id = $swatch_image_id;
					$image_source = 'swatch';
				}

				$image_url = wp_get_attachment_image_src($image_id, 'thumbnail')[0] ?? '';
				$image_preview = $image_url ? '<img src="' . esc_url($image_url) . '" style="max-width:50px; vertical-align:middle; margin-left:10px;" />' : '(' . esc_html__( 'no image', 'smcstylus-wooproduct-converter' ) . ')';

				$all_attributes = [];
				$adjusted_attributes = [];
				foreach ( $attributes as $attr_key => $attr ) {
					$taxonomy_key = 'pa_' . preg_replace('/^pa_/', '', $attr_key);
					$is_taxonomy = taxonomy_exists($taxonomy_key);

					if ( $is_taxonomy ) {
						$adjusted_key = $taxonomy_key;
					} else {
						$adjusted_key = $attr_key;
					}

					if ( $attr->is_taxonomy() ) {
						$terms = wc_get_product_terms($product->get_id(), $attr_key, [ 'fields' => 'names' ]);
						$value = $attr_key === $color_key ? $term_en : implode(' | ', $terms);
					} else {
						$value = $attr_key === $color_key ? $term_en : $attr->get_options();
						$value = is_array($value) ? implode(' | ', $value) : $value;
					}

					$adjusted_attributes[ $adjusted_key ] = [
						'attribute' => $attr,
						'value' => $value,
						'is_taxonomy' => $is_taxonomy,
						'taxonomy_key' => $taxonomy_key,
					];

					$all_attributes[] = '<strong>' . esc_html($adjusted_key) . ':</strong> ' . esc_html($value) . ' (' . esc_html__( 'Visible', 'smcstylus-wooproduct-converter' ) . ': ' . ( $attr->get_visible() ? esc_html__( 'Yes', 'smcstylus-wooproduct-converter' ) : esc_html__( 'No', 'smcstylus-wooproduct-converter' ) ) . ', ' . esc_html__( 'Taxonomy', 'smcstylus-wooproduct-converter' ) . ': ' . ( $is_taxonomy ? esc_html__( 'Yes', 'smcstylus-wooproduct-converter' ) : esc_html__( 'No', 'smcstylus-wooproduct-converter' ) ) . ')';
				}

				$tags = wp_get_post_terms($product->get_id(), 'product_tag', [ 'fields' => 'names' ]);
				$tags_list = $tags ? implode(', ', array_map('esc_html', $tags)) : '(' . esc_html__( 'no tags', 'smcstylus-wooproduct-converter' ) . ')';
				$categories = wp_get_post_terms($product->get_id(), 'product_cat', [ 'fields' => 'names' ]);
				$categories_list = $categories ? implode(', ', array_map('esc_html', $categories)) : '(' . esc_html__( 'no categories', 'smcstylus-wooproduct-converter' ) . ')';

				if ( $dry_run ) {
					++$planned;
					$accordion_id = 'smc-dry-run-' . $product_post->ID . '-' . $index;
					echo '<div class="card">';
					echo '<div class="card-header" id="heading-' . esc_attr($accordion_id) . '">';
					echo '<h5 class="mb-0">';
					echo '<button class="btn btn-link" type="button" data-toggle="collapse" data-target="#collapse-' . esc_attr($accordion_id) . '" aria-expanded="true" aria-controls="collapse-' . esc_attr($accordion_id) . '">';
					echo esc_html($title);
					echo '</button>';
					echo '</h5>';
					echo '</div>';

					echo '<div id="collapse-' . esc_attr($accordion_id) . '" class="collapse" aria-labelledby="heading-' . esc_attr($accordion_id) . '" data-parent="#smc-dry-run-accordion">';
					echo '<div class="card-body">';
					echo '<p><strong>' . esc_html__( 'Image:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . esc_html($image_source) . ' (ID: ' . (int) $image_id . ') ' . $image_preview . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $image_preview is built with esc_url() above.
					echo '<p><strong>' . esc_html__( 'Attributes:', 'smcstylus-wooproduct-converter' ) . '</strong><br>' . ( empty($all_attributes) ? '(' . esc_html__( 'no attributes', 'smcstylus-wooproduct-converter' ) . ')' : '<ul><li>' . implode('</li><li>', $all_attributes) . '</li></ul>' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- items are built with esc_html() above.
					echo '<p><strong>' . esc_html__( 'Tags:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . $tags_list . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() names above.
					echo '<p><strong>' . esc_html__( 'Categories:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . $categories_list . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() names above.
					echo '</div>';
					echo '</div>';
					echo '</div>';
					continue;
				}

				// Create the simple product (EN)
				$new_en = new WC_Product_Simple();
				$new_en->set_name($title);
				$new_en->set_slug($slug);
				$new_en->set_status('publish');
				$colour_variations = smc__colour_variations($product, $color_key, $term_en);
				smc__apply_price_and_stock($new_en, $product, $colour_variations);
				$new_en->set_description($product->get_description());
				$new_en->set_short_description($product->get_short_description());
				$new_en->set_tag_ids(wp_get_post_terms($product->get_id(), 'product_tag', [ 'fields' => 'ids' ]));
				$new_en->set_category_ids(wp_get_post_terms($product->get_id(), 'product_cat', [ 'fields' => 'ids' ]));
				$new_en->set_featured($product->get_featured());
				$new_en->set_catalog_visibility($product->get_catalog_visibility());
				$new_en->set_image_id($image_id);
				$new_en->set_gallery_image_ids(count($terms_en) === 1 ? $product->get_gallery_image_ids() : []);

				// Set attributes with order and visibility
				$new_attributes = [];
				foreach ( $adjusted_attributes as $attr_key => $attr_data ) {
					$attr = $attr_data['attribute'];
					$value = $attr_data['value'];
					$is_taxonomy = $attr_data['is_taxonomy'];
					$taxonomy_key = $attr_data['taxonomy_key'];

					$attribute = new WC_Product_Attribute();
					if ( $is_taxonomy ) {
						$attribute->set_name($taxonomy_key);
						$attribute->set_id(wc_attribute_taxonomy_id_by_name($taxonomy_key));
					} else {
						$attribute->set_name($attr->get_name());
					}
					$attribute->set_visible(true);
					$attribute->set_variation(false);

					if ( $is_taxonomy ) {
						$terms = wc_get_product_terms($product->get_id(), $attr_key, [ 'fields' => 'names' ]);
						$value = $attr_key === $color_key ? $term_en : implode(' | ', $terms);
						$attribute->set_options($terms);
					} else {
						$attribute->set_options([ $value ]);
					}

					$position = isset($attribute_positions[ $attr_key ]) ? $attribute_positions[ $attr_key ] : 10;
					$attribute->set_position($position);

					$attribute_key = $is_taxonomy ? 'attribute_' . $taxonomy_key : $attr_key;
					$new_attributes[ $attribute_key ] = $attribute;
					$debug_attributes[] = $attr->get_name() . ': ' . $value . ' (taxonomy: ' . ( $is_taxonomy ? 'yes' : 'no' ) . ', key: ' . $attribute_key . ', position: ' . $position . ')';
				}

				$new_en->set_attributes($new_attributes);
				$new_en_id = $new_en->save();

				foreach ( $adjusted_attributes as $attr_key => $attr_data ) {
					if ( $attr_data['is_taxonomy'] ) {
						$terms = wc_get_product_terms($product->get_id(), $attr_key, [ 'fields' => 'slugs' ]);
						if ( $attr_key === $color_key ) {
							$term_obj = get_term_by('name', $term_en, $attr_key);
							if ( $term_obj && ! is_wp_error($term_obj) ) {
								$terms = [ $term_obj->slug ];
							}
						}
						wp_set_object_terms($new_en_id, $terms, $attr_key);
					}
				}

				$new_en->save();

				smc__copy_post_meta($product_post->ID, $new_en_id);
				smc__copy_other_taxonomies($product_post->ID, $new_en_id);
				update_post_meta($new_en_id, '_smc_created_from_variable_id', $product_post->ID);
				update_post_meta($new_en_id, '_smc_color_value', $term_en);
				$created_ids[] = $new_en_id;

				// Create or update the simple product (RO)
				if ( $ro_product ) {
					$existing_ro_id = isset($existing_products[ $term_en . '::ro' ]) ? $existing_products[ $term_en . '::ro' ] : null;

					// Look for an existing RO product with the same slug (exact match)
					$base_slug = sanitize_title($ro_product->get_name() . '-' . $term_en);
					$existing_ro_by_slug = get_posts([
						'post_type' => 'product',
						'post_status' => [ 'publish', 'draft' ],
						'name' => $base_slug,
						'posts_per_page' => 1,
						'fields' => 'ids',
						'suppress_filters' => true,
					]);

					if ( $existing_ro_by_slug ) {
						$existing_lang = apply_filters('wpml_post_language_details', null, $existing_ro_by_slug[0])['language_code'] ?? 'en';
						// A product with that slug that this plugin did not make (or in another language) is not ours to overwrite.
						$existing_ro_id = 'ro' === $existing_lang && metadata_exists('post', $existing_ro_by_slug[0], '_smc_created_from_variable_id') ? $existing_ro_by_slug[0] : null;
					}

					if ( $existing_ro_id ) {
						$new_ro = wc_get_product($existing_ro_id);
					} else {
						$new_ro = new WC_Product_Simple();
						$new_ro->set_name($title);
						$new_ro->set_slug($base_slug); // Force the original slug
					}

					$new_ro->set_status('publish');
					// The colour's variations of the English product are the source of its stock and price (the Romanian ones carry translated colour names).
					smc__apply_price_and_stock($new_ro, $ro_product, $colour_variations, [ 'regular' => $new_en->get_regular_price(), 'sale' => $new_en->get_sale_price() ]);
					$new_ro->set_description($ro_product->get_description());
					$new_ro->set_short_description($ro_product->get_short_description());
					$new_ro->set_tag_ids(wp_get_post_terms($ro_product->get_id(), 'product_tag', [ 'fields' => 'ids' ]));
					$new_ro->set_category_ids(wp_get_post_terms($ro_product->get_id(), 'product_cat', [ 'fields' => 'ids' ]));
					$new_ro->set_featured($ro_product->get_featured());
					$new_ro->set_catalog_visibility($ro_product->get_catalog_visibility());
					$new_ro->set_image_id($image_id);
					$new_ro->set_gallery_image_ids(count($terms_en) === 1 ? $ro_product->get_gallery_image_ids() : []);

					$ro_attributes = $ro_product->get_attributes();
					$adjusted_attributes_ro = [];
					$debug_attributes_ro = [];
					foreach ( $ro_attributes as $attr_key => $attr ) {
						$taxonomy_key = 'pa_' . preg_replace('/^pa_/', '', $attr_key);
						$is_taxonomy = taxonomy_exists($taxonomy_key);

						if ( $is_taxonomy ) {
							$adjusted_key = $taxonomy_key;
						} else {
							$adjusted_key = $attr_key;
						}

						if ( $attr->is_taxonomy() ) {
							$terms = wc_get_product_terms($ro_product->get_id(), $attr_key, [ 'fields' => 'names' ]);
							$value = $attr_key === $color_key ? $term_en : implode(' | ', $terms);
						} else {
							$value = $attr_key === $color_key ? $term_en : $attr->get_options();
							$value = is_array($value) ? implode(' | ', $value) : $value;
						}

						$adjusted_attributes_ro[ $adjusted_key ] = [
							'attribute' => $attr,
							'value' => $value,
							'is_taxonomy' => $is_taxonomy,
							'taxonomy_key' => $taxonomy_key,
						];

						$debug_attributes_ro[] = $attr->get_name() . ': ' . $value . ' (taxonomy: ' . ( $is_taxonomy ? 'yes' : 'no' ) . ')';
					}

					$new_attributes_ro = [];
					foreach ( $adjusted_attributes_ro as $attr_key => $attr_data ) {
						$attr = $attr_data['attribute'];
						$value = $attr_data['value'];
						$is_taxonomy = $attr_data['is_taxonomy'];
						$taxonomy_key = $attr_data['taxonomy_key'];

						$attribute = new WC_Product_Attribute();
						if ( $is_taxonomy ) {
							$attribute->set_name($taxonomy_key);
							$attribute->set_id(wc_attribute_taxonomy_id_by_name($taxonomy_key));
						} else {
							$attribute->set_name($attr->get_name());
						}
						$attribute->set_visible(true);
						$attribute->set_variation(false);

						if ( $is_taxonomy ) {
							$terms = wc_get_product_terms($ro_product->get_id(), $attr_key, [ 'fields' => 'names' ]);
							$value = $attr_key === $color_key ? $term_en : implode(' | ', $terms);
							$attribute->set_options($terms);
						} else {
							$attribute->set_options([ $value ]);
						}

						$position = isset($attribute_positions[ $attr_key ]) ? $attribute_positions[ $attr_key ] : 10;
						$attribute->set_position($position);

						$attribute_key = $is_taxonomy ? 'attribute_' . $taxonomy_key : $attr_key;
						$new_attributes_ro[ $attribute_key ] = $attribute;
					}

					$new_ro->set_attributes($new_attributes_ro);
					$new_ro_id = $new_ro->save();

					foreach ( $adjusted_attributes_ro as $attr_key => $attr_data ) {
						if ( $attr_data['is_taxonomy'] ) {
							$terms = wc_get_product_terms($ro_product->get_id(), $attr_key, [ 'fields' => 'slugs' ]);
							if ( $attr_key === $color_key ) {
								$term_obj = get_term_by('name', $term_en, $attr_key);
								if ( $term_obj && ! is_wp_error($term_obj) ) {
									$terms = [ $term_obj->slug ];
								}
							}
							wp_set_object_terms($new_ro_id, $terms, $attr_key);
						}
					}

					$new_ro->save();

					smc__copy_post_meta($ro_product->get_id(), $new_ro_id);
					smc__copy_other_taxonomies($ro_product->get_id(), $new_ro_id);
					update_post_meta($new_ro_id, '_smc_created_from_variable_id', $product_post->ID);
					update_post_meta($new_ro_id, '_smc_color_value', $term_en);
					$created_ids[] = $new_ro_id;

					// The WPML plugin itself: Polylang defines icl_object_id() too, but has no icl_translations table.
					$trid = defined('ICL_SITEPRESS_VERSION') && function_exists('icl_object_id') ? smc__trid_for($new_en_id) : 0;
					if ( $trid ) {
						do_action('wpml_set_element_language_details', [
							'element_id' => $new_en_id,
							'element_type' => 'post_product',
							'trid' => $trid,
							'language_code' => 'en',
							'source_language_code' => null,
						]);

						do_action('wpml_set_element_language_details', [
							'element_id' => $new_ro_id,
							'element_type' => 'post_product',
							'trid' => $trid,
							'language_code' => 'ro',
							'source_language_code' => 'en',
						]);
					}
				}

				// The English product always carries its language, also when there is no Romanian translation to link.
				if ( ! $ro_product && defined('ICL_SITEPRESS_VERSION') && function_exists('icl_object_id') ) {
					$en_trid = smc__trid_for($new_en_id);
					if ( $en_trid ) {
						do_action('wpml_set_element_language_details', [
							'element_id' => $new_en_id,
							'element_type' => 'post_product',
							'trid' => $en_trid,
							'language_code' => 'en',
							'source_language_code' => null,
						]);
					}
				}

				// (A dry run never gets here: it continued above.) The variable product and its translation become drafts.
				wp_update_post([ 'ID' => $product_post->ID, 'post_status' => 'draft' ]);
				update_post_meta($product_post->ID, '_smc_converted_original', 1);
				$drafted_ids[] = $product_post->ID;
				if ( $ro_id ) {
					wp_update_post([ 'ID' => $ro_id, 'post_status' => 'draft' ]);
					update_post_meta($ro_id, '_smc_converted_original', 1);
					$drafted_ids[] = $ro_id;
				}
			}
		}

		if ( $dry_run ) {
			echo '</div>';
			echo '</div>';
		}

		if ( ! $dry_run ) {
			// Earlier runs stay tracked: publish / delete / mark-as-draft must still reach them.
			update_option('smc__converted_from_ids', array_values(array_unique(array_merge( (array) get_option('smc__converted_from_ids', []), $drafted_ids))));
			update_option('smc__converted_derived_ids', array_values(array_unique(array_merge( (array) get_option('smc__converted_derived_ids', []), $created_ids))));
			$wpdb->query('COMMIT');
		}

		echo '<div class="notice notice-success"><p><strong>🎯 ';
		echo $dry_run ? esc_html__( 'Dry run completed', 'smcstylus-wooproduct-converter' ) : esc_html__( 'Conversion finished', 'smcstylus-wooproduct-converter' );
		echo ':</strong> ' . sprintf( /* translators: %d: number of products */ esc_html__( '%d products converted.', 'smcstylus-wooproduct-converter' ), (int) ( $dry_run ? $planned : count($created_ids) ) ) . '</p></div>';

	} catch ( Throwable $e ) {
		if ( ! $dry_run ) {
			$wpdb->query('ROLLBACK');
			wp_cache_flush(); // Objects cached during the rolled-back run no longer exist.
		}
		echo '<div class="notice notice-error"><p><strong>❌ ' . esc_html__( 'Conversion error:', 'smcstylus-wooproduct-converter' ) . '</strong> ' . esc_html($e->getMessage()) . '</p></div>';
		error_log('SMC WooProduct Converter Error: ' . $e->getMessage() . ' — Stack: ' . $e->getTraceAsString()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	} finally {
		if ( ! $dry_run ) {
			smc__unlock('run');
		}
	}
}

// Helper functions
/** Was this variable product turned into simple ones by this plugin? (its marker, or derived products that point at it) */
function smc__is_converted_original( $id ) {
	global $wpdb;
	if ( metadata_exists('post', $id, '_smc_converted_original') ) {
		return true;
	}
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_smc_created_from_variable_id' AND meta_value = %d LIMIT 1", $id ) );
}

function smc__delete_drafted_variable_products() {
	// Only the converted variable products that are STILL drafts: after "publish" they are live again and must stay.
	$deleted = [];
	foreach ( (array) get_option('smc__converted_from_ids', []) as $id ) {
		$post = get_post($id);
		if ( $post && 'product' === $post->post_type && 'draft' === $post->post_status && smc__is_converted_original($id) && wp_delete_post($id, true) ) {
			$deleted[] = $id;
		}
	}
	update_option('smc__converted_from_ids', array_values(array_diff( (array) get_option('smc__converted_from_ids', []), $deleted)));
	if ( $deleted ) {
		/* translators: %d: number of products */
		echo '<div class="notice notice-success"><p>✅ ' . sprintf( esc_html__( 'EN and RO variable products deleted: %d', 'smcstylus-wooproduct-converter' ), count($deleted) ) . '</p></div>';
	} else {
		echo '<div class="notice notice-info"><p>ℹ️ ' . esc_html__( 'No variable product to delete.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
	}
}

function smc__delete_derived_simple_products() {
	$deleted = 0;
	$kept    = [];
	foreach ( (array) get_option('smc__converted_derived_ids', []) as $id ) {
		if ( 'product' !== get_post_type($id) || ! metadata_exists('post', $id, '_smc_created_from_variable_id') ) {
			continue; // Gone, or not ours any more: nothing to track.
		}
		// A product that has been sold keeps its history (orders, reviews, URL): it is never deleted from here.
		if ( (int) get_post_meta($id, 'total_sales', true) > 0 ) {
			$kept[] = $id;
			continue;
		}
		if ( wp_delete_post($id, true) ) {
			++$deleted;
		} else {
			$kept[] = $id; // Still tracked, so it can be tried again.
		}
	}
	update_option('smc__converted_derived_ids', $kept);
	/* translators: 1: deleted products, 2: products kept because they were sold or could not be deleted */
	echo '<div class="notice notice-success"><p>✅ ' . sprintf( esc_html__( 'Derived products deleted: %1$d. Kept: %2$d.', 'smcstylus-wooproduct-converter' ), (int) $deleted, count($kept) ) . '</p></div>';
}

/**
 * Restore the latest backup: the product rows of the backup replace the product rows now in the database, in one
 * transaction (nothing changes when a statement fails). A copy of the current state is saved first, so the restore can
 * itself be undone.
 */
/**
 * Read a backup file line by line and check (and, when asked, run) every statement. Only the exact DELETE statements a
 * backup writes and INSERTs into the backed-up tables are accepted: a file that was swapped or edited cannot touch any
 * other table.
 *
 * @param string $file    Backup file.
 * @param bool   $execute Run the statements (inside the caller's transaction) instead of only checking them.
 * @return int Number of statements.
 * @throws Exception When the file is not a complete, valid backup of this site, or a statement fails.
 */
function smc__scan_backup( $file, $execute = false ) {
	global $wpdb;

	$tables  = array();
	$deletes = array();
	foreach ( smc__backup_scopes() as $scope ) {
		$tables[]  = $scope['table'];
		$deletes[] = "DELETE FROM `{$scope['table']}` WHERE {$scope['where']};";
	}
	$insert_pattern = '/^INSERT INTO `(' . implode( '|', array_map( 'preg_quote', $tables ) ) . ')` \(`[A-Za-z0-9_]+`(?:,`[A-Za-z0-9_]+`)*\) VALUES \(.*\);$/s';

	$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $handle ) {
		throw new Exception( __( 'Could not read the backup file.', 'smcstylus-wooproduct-converter' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shown through esc_html() in the catch of the caller.
	}
	try {
		$count    = 0;
		$line_no  = 0;
		$complete = false;
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			++$line_no;
			$line = rtrim( $line, "\r\n" );
			if ( 1 === $line_no ) {
				if ( '-- SMCStylus WooProduct Converter backup v2' !== $line ) {
					throw new Exception( __( 'The backup file is not in the format of this version.', 'smcstylus-wooproduct-converter' ) );
				}
				continue;
			}
			if ( '' === $line || 'START TRANSACTION;' === $line || 'COMMIT;' === $line ) {
				continue;
			}
			if ( 0 === strpos( $line, '-- posts-table: ' ) ) {
				if ( substr( $line, strlen( '-- posts-table: ' ) ) !== $wpdb->posts ) {
					throw new Exception( __( 'The backup belongs to a site with another table prefix.', 'smcstylus-wooproduct-converter' ) );
				}
				continue;
			}
			if ( '-- END OF BACKUP' === $line ) {
				$complete = true;
				continue;
			}
			if ( 0 === strpos( $line, '--' ) ) {
				continue;
			}
			if ( ! in_array( $line, $deletes, true ) && ! preg_match( $insert_pattern, $line ) ) {
				throw new Exception( __( 'The backup file contains a statement that is not allowed.', 'smcstylus-wooproduct-converter' ) );
			}
			if ( $execute && false === $wpdb->query( $line ) ) {
				/* translators: %d: statement number */
				throw new Exception( sprintf( __( 'Statement %d failed.', 'smcstylus-wooproduct-converter' ), $count + 1 ) . ' ' . $wpdb->last_error );
			}
			++$count;
		}
		if ( ! $complete || $count < 1 ) {
			throw new Exception( __( 'The backup file looks incomplete.', 'smcstylus-wooproduct-converter' ) );
		}
		return $count;
	} finally {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}

/**
 * Restore the latest complete backup: the product rows of the backup replace the product rows now in the database, in
 * one transaction (nothing changes when a statement fails). A copy of the current state is saved first, so the restore
 * can itself be undone.
 */
function smc__restore_sql_backup() {
	global $wpdb;

	$latest = smc__latest_backup();
	if ( ! $latest ) {
		echo '<div class="notice notice-warning"><p>⚠️ ' . esc_html__( 'No backup file found.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		return;
	}
	if ( ! smc__lock( 'run' ) ) {
		smc__busy_notice();
		return;
	}

	$started = false;
	try {
		smc__scan_backup( $latest ); // The whole file is checked before the database is touched.

		// Safety copy of the state that is about to be replaced.
		if ( ! smc__create_sql_backup( true, 'safety' ) ) {
			throw new Exception( __( 'Could not save a copy of the current products before restoring.', 'smcstylus-wooproduct-converter' ) );
		}

		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		$wpdb->query( 'START TRANSACTION' );
		$started = true;
		smc__scan_backup( $latest, true );
		$wpdb->query( 'COMMIT' );
		smc__after_restore();
		echo '<div class="notice notice-success"><p>✅ ' . esc_html__( 'Backup restored:', 'smcstylus-wooproduct-converter' ) . ' ' . esc_html( basename( $latest ) ) . '</p></div>';
	} catch ( Exception $e ) {
		if ( $started ) {
			$wpdb->query( 'ROLLBACK' );
		}
		echo '<div class="notice notice-error"><p>❌ ' . esc_html__( 'Backup restore error:', 'smcstylus-wooproduct-converter' ) . ' ' . esc_html( $e->getMessage() ) . ' ' . esc_html__( 'Nothing was changed.', 'smcstylus-wooproduct-converter' ) . '</p></div>';
		error_log( 'SMC Backup Restore Error: ' . $e->getMessage() . ' in file: ' . basename( $latest ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	} finally {
		smc__unlock( 'run' );
	}
}

/** Caches and counters that a restore of rows behind WordPress' back leaves stale. */
function smc__after_restore() {
	global $wpdb;
	wp_cache_flush();
	if ( function_exists( 'wc_delete_product_transients' ) ) {
		wc_delete_product_transients( 0 );
	}
	foreach ( array( 'wc_product_meta_lookup' => 'product_id', 'wc_product_attributes_lookup' => 'product_id' ) as $table => $column ) {
		$full = $wpdb->prefix . $table;
		if ( $full === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $full ) ) ) ) {
			$wpdb->query( "DELETE FROM `$full` WHERE `$column` NOT IN (SELECT ID FROM `{$wpdb->posts}`)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
	// WooCommerce rebuilds its lookup tables (price, stock, attributes) of the restored products in the background.
	if ( function_exists( 'wc_update_product_lookup_tables' ) ) {
		wc_update_product_lookup_tables();
	}
	foreach ( get_object_taxonomies( 'product' ) as $taxonomy ) {
		$ids = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'tt_ids', 'suppress_filters' => true ) );
		if ( is_array( $ids ) && $ids ) {
			wp_update_term_count_now( $ids, $taxonomy );
		}
	}
}

function smc__render_conversion_links_tab() {
	if ( ! current_user_can('manage_woocommerce') ) {
		return;
	}

	$converted = get_posts([
		'post_type' => 'product',
		'posts_per_page' => -1,
		'post_status' => [ 'publish', 'draft' ],
		'meta_query' => [
			[ 'key' => '_smc_created_from_variable_id', 'compare' => 'EXISTS' ],
		],
		'suppress_filters' => true,
	]);

	$map = [];
	foreach ( $converted as $p ) {
		if ( $p->post_type !== 'product' ) {
			continue;
		}
		$parent_id = get_post_meta($p->ID, '_smc_created_from_variable_id', true);
		if ( ! isset($map[ $parent_id ]) ) {
			$map[ $parent_id ] = [];
		}
		$lang = apply_filters('wpml_post_language_details', null, $p->ID)['language_code'] ?? 'en';
		$map[ $parent_id ][] = [ 'post' => $p, 'lang' => $lang ];
	}

	echo '<div class="wrap">';
	echo '<h1>🔗 ' . esc_html__( 'Simple products derived from variable products', 'smcstylus-wooproduct-converter' ) . '</h1>';

	if ( empty($map) ) {
		echo '<p><em>' . esc_html__( 'No saved links.', 'smcstylus-wooproduct-converter' ) . '</em></p>';
	} else {
		foreach ( $map as $parent_id => $children ) {
			$parent_title = get_the_title($parent_id);
			$parent_edit = (string) get_edit_post_link($parent_id);
			echo '<h2 style="margin-top:30px;">🧱 ' . esc_html($parent_title) . ' <a href="' . esc_url($parent_edit) . '" class="button small">' . esc_html__( 'Edit', 'smcstylus-wooproduct-converter' ) . '</a></h2>';
			echo '<ul>';
			foreach ( $children as $child ) {
				$edit = (string) get_edit_post_link($child['post']->ID);
				echo '<li><a href="' . esc_url($edit) . '" target="_blank">' . esc_html($child['post']->post_title) . '</a> (ID: ' . (int) $child['post']->ID . ', ' . esc_html($child['lang']) . ')</li>';
			}
			echo '</ul>';
		}
	}
	echo '</div>';
}

function smc__render_existing_converted_tab() {
	if ( ! current_user_can('manage_woocommerce') ) {
		return;
	}

	$existing = get_posts([
		'post_type' => 'product',
		'posts_per_page' => -1,
		'post_status' => [ 'publish', 'draft' ],
		'meta_query' => [
			[ 'key' => '_smc_created_from_variable_id', 'compare' => 'EXISTS' ],
			[ 'key' => '_smc_color_value', 'compare' => 'EXISTS' ],
		],
		'orderby' => 'date',
		'order' => 'DESC',
		'suppress_filters' => true,
	]);

	echo '<div class="wrap">';
	echo '<h1>📄 ' . esc_html__( 'Already converted products', 'smcstylus-wooproduct-converter' ) . '</h1>';

	if ( empty($existing) ) {
		echo '<p><em>' . esc_html__( 'There are no simple products converted yet.', 'smcstylus-wooproduct-converter' ) . '</em></p>';
	} else {
		echo '<table class="widefat fixed striped"><thead><tr><th>ID</th><th>' . esc_html__( 'Title', 'smcstylus-wooproduct-converter' ) . '</th><th>' . esc_html__( 'Colour', 'smcstylus-wooproduct-converter' ) . '</th><th>' . esc_html__( 'Language', 'smcstylus-wooproduct-converter' ) . '</th><th>' . esc_html__( 'Parent', 'smcstylus-wooproduct-converter' ) . '</th><th>' . esc_html__( 'Date', 'smcstylus-wooproduct-converter' ) . '</th></tr></thead><tbody>';
		foreach ( $existing as $p ) {
			$color = get_post_meta($p->ID, '_smc_color_value', true);
			$parent_id = get_post_meta($p->ID, '_smc_created_from_variable_id', true);
			$lang = apply_filters('wpml_post_language_details', null, $p->ID)['language_code'] ?? 'en';
			$edit_link = (string) get_edit_post_link($p->ID);
			$parent_link = (string) get_edit_post_link( (int) $parent_id);
			echo '<tr>';
			echo '<td>' . (int) $p->ID . '</td>';
			echo '<td><a href="' . esc_url($edit_link) . '" target="_blank">' . esc_html($p->post_title) . '</a></td>';
			echo '<td>' . esc_html($color) . '</td>';
			echo '<td>' . esc_html($lang) . '</td>';
			echo '<td><a href="' . esc_url($parent_link) . '" target="_blank">' . esc_html($parent_id) . '</a></td>';
			echo '<td>' . esc_html(get_the_date('', $p)) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
	echo '</div>';
}

function smc__list_all_variable_products() {
	$products = get_posts([
		'post_type' => 'product',
		'posts_per_page' => -1,
		'post_status' => 'publish',
		'suppress_filters' => true,
		'tax_query' => [
			[
				'taxonomy' => 'product_type',
				'field' => 'slug',
				'terms' => 'variable',
			],
		],
	]);

	echo '<div class="wrap"><h2>🔍 ' . esc_html__( 'Variable products found (EN + RO)', 'smcstylus-wooproduct-converter' ) . '</h2>';

	$found = false;
	echo '<ul>';
	foreach ( $products as $product_post ) {
		$lang_info = apply_filters('wpml_post_language_details', null, $product_post->ID);
		$lang_code = $lang_info['language_code'] ?? '??';
		echo '<li>' . esc_html($product_post->post_title) . ' (ID: ' . (int) $product_post->ID . ', lang: ' . esc_html($lang_code) . ')</li>';
		$found = true;
	}
	echo '</ul>';

	if ( ! $found ) {
		echo '<p>' . esc_html__( 'No variable product found.', 'smcstylus-wooproduct-converter' ) . '</p>';
	}

	echo '</div>';
}
