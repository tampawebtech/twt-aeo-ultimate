<?php
/**
 * Plugin Uninstall
 *
 * Runs automatically when the user clicks "Delete" on the Plugins page.
 * Removes the data created by TWT AEO Ultimate:
 *   - Options and transients (settings, saved keys and tokens, logs, caches)
 *   - Database tables
 *   - Post meta (scan results, schema, PR Bridge, OG tags)
 *   - User meta (author entity profile fields)
 *   - Customer reviews (they hold names and email addresses)
 *   - Scheduled tasks, and files in /.well-known/ and the uploads folder
 *
 * Left in place on purpose:
 *   - Hubs (post type twtaeo_hub): pages the site owner wrote.
 *   - Image alt text, and descriptions written into another SEO plugin's fields.
 *   - Application Passwords made for Claude: they belong to the user and can be
 *     revoked on the profile screen.
 *   - Anything named twtaeo_ac_*: it belongs to the separate TWT AEO Agency
 *     Connector plugin, which shares this prefix and cleans up after itself.
 *
 * Options and meta are found by prefix instead of being listed one by one. The
 * list this replaced fell behind the plugin and left saved credentials behind.
 *
 * @package TWTAEO_Connector
 */

// WordPress sets this constant before calling uninstall.php.
// Exit immediately if called directly.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove everything stored for the current site.
 */
function twtaeo_uninstall_site() {
	global $wpdb;

	// Read before the options go: it decides which /.well-known/ files are ours.
	$ai_ready = get_option( 'twtaeo_ai_ready', array() );
	twtaeo_uninstall_files( ! empty( $ai_ready['oauth_discovery'] ) );

	// ── Scheduled tasks ──────────────────────────────────────────────────────
	foreach ( (array) _get_cron_array() as $hooks ) {
		foreach ( array_keys( (array) $hooks ) as $hook ) {
			if ( 0 === strpos( $hook, 'twtaeo_' ) && 0 !== strpos( $hook, 'twtaeo_ac_' ) ) {
				wp_unschedule_hook( $hook );
			}
		}
	}
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'twt-aeo-merchant-sync' );
		as_unschedule_all_actions( '', array(), 'twt-aeo-pricing-refresh' );
		as_unschedule_all_actions( '', array(), 'twt-aeo-stale-claims' );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time cleanup; table names are fixed strings behind $wpdb->prefix.

	// ── Tables ───────────────────────────────────────────────────────────────
	foreach ( array( 'merchant_feed', 'cge_chunks', 'cge_docs', 'gbp_reviews', 'leads', 'prices', 'stale_matches', 'visibility_checks', 'visibility_runs', 'yt_comments', 'yt_videos', 'yt_questions' ) as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}twtaeo_{$table}" );
	}

	// ── Reviews ──────────────────────────────────────────────────────────────
	// By query, because get_posts( 'any' ) skips the trash. Before the post meta
	// sweep, so nothing is left to find if this is cut short.
	$review_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'twtaeo_review'" );
	foreach ( $review_ids as $review_id ) {
		wp_delete_post( (int) $review_id, true );
	}

	// ── Post meta ────────────────────────────────────────────────────────────
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_twtaeo\_%' AND meta_key NOT LIKE '\_twtaeo\_ac\_%'" );

	// ── Options and transients ───────────────────────────────────────────────
	// Names first, then delete_option() on each, so the object cache is cleared too.
	$names = $wpdb->get_col(
		"SELECT option_name FROM {$wpdb->options}
		  WHERE ( option_name LIKE 'twtaeo\_%' AND option_name NOT LIKE 'twtaeo\_ac\_%' )
		     OR ( option_name LIKE '\_transient\_twtaeo\_%' AND option_name NOT LIKE '\_transient\_twtaeo\_ac\_%' )
		     OR ( option_name LIKE '\_transient\_timeout\_twtaeo\_%' AND option_name NOT LIKE '\_transient\_timeout\_twtaeo\_ac\_%' )"
	);
	foreach ( $names as $name ) {
		delete_option( $name );
	}

	// phpcs:enable
}

/**
 * Remove files: documents still waiting to be read, and the discovery files in
 * /.well-known/ (normally gone since deactivation; older versions left them).
 *
 * @param bool $oauth Whether this plugin's OAuth discovery was on. Those two
 *                    files have generic names that another tool could own.
 */
function twtaeo_uninstall_files( $oauth ) {
	$uploads = wp_upload_dir( null, false );
	$docs    = trailingslashit( $uploads['basedir'] ) . 'twtaeo-docs';
	if ( is_dir( $docs ) ) {
		foreach ( (array) scandir( $docs ) as $file ) {
			if ( is_file( $docs . '/' . $file ) ) {
				wp_delete_file( $docs . '/' . $file );
			}
		}
	}

	$well_known = rtrim( ABSPATH, '/\\' ) . '/.well-known';
	$files      = array( 'api-catalog', 'agent-skills/index.json', 'mcp/server-card.json' );
	if ( $oauth ) {
		$files[] = 'oauth-authorization-server';
		$files[] = 'openid-configuration';
	}
	foreach ( $files as $file ) {
		if ( is_file( $well_known . '/' . $file ) ) {
			wp_delete_file( $well_known . '/' . $file );
		}
	}

	// Folders only when nothing else is in them.
	foreach ( array( $docs, $well_known . '/agent-skills', $well_known . '/mcp', $well_known ) as $dir ) {
		if ( is_dir( $dir ) && 2 === count( (array) scandir( $dir ) ) ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- an empty folder of ours; a host that refuses loses nothing.
		}
	}
}

/**
 * Remove everything, on every site of a network.
 */
function twtaeo_uninstall_cleanup() {
	global $wpdb;

	if ( is_multisite() ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
			switch_to_blog( $site_id );
			twtaeo_uninstall_site();
			restore_current_blog();
		}
	} else {
		twtaeo_uninstall_site();
	}

	// User meta is shared by the whole network.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'twtaeo\_%' AND meta_key NOT LIKE 'twtaeo\_ac\_%'" );

	// Saved rules and .htaccess. The plugin is not loaded here, so this writes them without its URLs.
	flush_rewrite_rules();
	wp_cache_flush();
}

twtaeo_uninstall_cleanup();
