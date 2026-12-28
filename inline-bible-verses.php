<?php
/**
 * Plugin Name: Inline Bible Verses
 * Description: Preview Bible passages in posts and pages using translations you import. Export your library before deleting the plugin. Deletion removes verified imports and settings.
 * Version: 1.1.0
 * Author: Joseph Beckman
 * Author URI: https://github.com/jbeckman1974/inline-bible-verses
 * Requires at least: 6.7
 * Requires PHP: 8.0
 * Update URI: https://github.com/jbeckman1974/inline-bible-verses
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * SPDX-License-Identifier: GPL-3.0-only
 * Text Domain: inline-bible-verses
 * Domain Path: /languages
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '1.1.0';

require_once __DIR__ . '/includes/Storage/class-preflightfailure.php';
require_once __DIR__ . '/includes/Storage/class-catalog.php';
require_once __DIR__ . '/includes/Storage/class-registry.php';
require_once __DIR__ . '/includes/Storage/class-passagetable.php';
require_once __DIR__ . '/includes/Storage/class-inventory.php';
require_once __DIR__ . '/includes/Storage/class-inspectionreport.php';
require_once __DIR__ . '/includes/class-inspection.php';
require_once __DIR__ . '/includes/Storage/class-removal.php';
require_once __DIR__ . '/includes/Storage/class-switcher.php';
require_once __DIR__ . '/includes/Storage/class-passagereader.php';
require_once __DIR__ . '/includes/Storage/class-passagecache.php';
require_once __DIR__ . '/includes/class-library.php';
require_once __DIR__ . '/includes/References/class-booknames.php';
require_once __DIR__ . '/includes/References/class-parser.php';
require_once __DIR__ . '/includes/References/class-resolver.php';
require_once __DIR__ . '/includes/References/class-labels.php';
require_once __DIR__ . '/includes/class-references.php';
require_once __DIR__ . '/includes/Content/class-textnodes.php';
require_once __DIR__ . '/includes/Content/class-appearance.php';
require_once __DIR__ . '/includes/Content/class-article.php';
require_once __DIR__ . '/includes/Content/class-postfilter.php';
require_once __DIR__ . '/includes/Content/class-editor.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-vocabulary.php';
require_once __DIR__ . '/includes/class-booklist.php';
require_once __DIR__ . '/includes/class-bookreview.php';
require_once __DIR__ . '/includes/class-referencedemo.php';
require_once __DIR__ . '/includes/class-cachepolicy.php';
require_once __DIR__ . '/includes/class-preferences.php';
require_once __DIR__ . '/includes/class-management.php';
require_once __DIR__ . '/includes/class-librarypanel.php';
require_once __DIR__ . '/includes/Storage/class-transferrows.php';
require_once __DIR__ . '/includes/Storage/class-transfer.php';
require_once __DIR__ . '/includes/class-transferspanel.php';
require_once __DIR__ . '/includes/class-editionbrowser.php';
require_once __DIR__ . '/includes/class-admin.php';

// WordPress 6.8+ registers Domain Path from the header. On 6.7 register the
// same fallback for local installs, preserving language packs and lazy loading.
if ( isset( $GLOBALS['wp_textdomain_registry'] ) && version_compare( $GLOBALS['wp_version'], '6.8', '<' ) ) {
	$GLOBALS['wp_textdomain_registry']->set_custom_path( 'inline-bible-verses', __DIR__ . '/languages' );
}

register_activation_hook( __FILE__, array( Admin::class, 'activate' ) );
register_activation_hook( __FILE__, array( CachePolicy::class, 'activated' ) );
register_deactivation_hook( __FILE__, array( CachePolicy::class, 'deactivated' ) );
add_action( 'admin_init', array( CachePolicy::class, 'check_build' ) );
add_action( 'upgrader_process_complete', array( CachePolicy::class, 'upgraded' ), 10, 2 );
add_action( 'add_option_' . Settings::OPTION, array( CachePolicy::class, 'settings' ) );
add_action( 'update_option_' . Settings::OPTION, array( CachePolicy::class, 'settings' ) );
add_action( 'delete_option_' . Settings::OPTION, array( CachePolicy::class, 'settings' ) );
add_action( 'ibverses_source_changed', array( CachePolicy::class, 'source' ) );

add_action( 'admin_init', array( Settings::class, 'register' ) );
add_filter( 'ibverses_reference_settings', array( Settings::class, 'references' ), 1 );
add_action( 'ibverses_inspect_storage', array( Inspection::class, 'maintenance' ) );
add_action( 'wp_site_health_scheduled_check', array( Inspection::class, 'site_health' ) );
add_action( 'admin_notices', array( Inspection::class, 'notice' ) );
add_action( 'admin_menu', array( Admin::class, 'register' ) );
add_action( 'admin_post_ibverses_library', array( Admin::class, 'submit' ) );
add_action( 'rest_api_init', array( Storage\Transfer::class, 'register' ) );
add_action( 'admin_post_ibverses_manage', array( Management::class, 'submit' ) );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( LibraryPanel::class, 'links' ) );

add_filter( 'the_content', array( Content\PostFilter::class, 'begin' ), 1 );
add_filter( 'the_content', array( Content\PostFilter::class, 'apply' ), 10 );

add_action( 'admin_enqueue_scripts', array( Content\Editor::class, 'enqueue' ) );
