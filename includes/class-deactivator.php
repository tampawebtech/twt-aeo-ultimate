<?php
/**
 * Runs on plugin deactivation.
 *
 * @package TWTAEO_Connector
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Deactivator {

	/**
	 * Fires when the plugin is deactivated via the Plugins screen.
	 *
	 * Settings and data are kept, so reactivating restores the previous state.
	 * What goes is everything that would keep acting on the site without the
	 * plugin: scheduled tasks, rewrite rules, and the discovery files in
	 * /.well-known/ that point AI agents at endpoints that no longer answer.
	 * Tasks, rules and files come back by themselves after reactivation. The extra
	 * .htaccess lines return the next time Settings > Permalinks is saved; they
	 * are only a fallback for the same URLs.
	 *
	 * @param bool $network_wide Whether it is being deactivated for a whole network.
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::stop_jobs();
				delete_option( 'rewrite_rules' ); // WordPress rebuilds it on that site's next request.
				restore_current_blog();
			}
		} else {
			self::stop_jobs();
		}

		self::remove_public_files();
		self::remove_rewrites();
	}

	/**
	 * Cancel every scheduled task of this plugin and settle any job that was
	 * part-way through. A job left marked "running" with nothing scheduled
	 * would refuse to start again after reactivation.
	 */
	private static function stop_jobs() {
		if ( class_exists( 'TWTAEO_AI_Description' ) ) {
			TWTAEO_AI_Description::stop_job();
		}
		if ( class_exists( 'TWTAEO_FAQ_Duplicates' ) ) {
			TWTAEO_FAQ_Duplicates::clear_schedule();
		}
		if ( class_exists( 'TWTAEO_Background_Scan' ) ) {
			TWTAEO_Background_Scan::stop();
		}
		if ( class_exists( 'TWTAEO_Visibility' ) ) {
			TWTAEO_Visibility::clear_schedule(); // Also releases its locks; runs stay resumable.
		}

		if ( class_exists( 'TWTAEO_Stale_Claims' ) ) {
			TWTAEO_Stale_Claims::stop();
		}
		if ( class_exists( 'TWTAEO_YouTube_Questions' ) ) {
			TWTAEO_YouTube_Questions::stop(); // Also deletes the stored comments.
		}

		// Found by prefix, not listed, so a task added later cannot be forgotten.
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				// twtaeo_ac_ belongs to the separate TWT AEO Agency Connector plugin.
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
	}

	/** Delete the /.well-known/ files, and stop this request from writing them again. */
	private static function remove_public_files() {
		if ( ! class_exists( 'TWTAEO_AI_Ready' ) ) {
			return;
		}
		foreach ( array( 'write_api_catalog_file', 'write_agent_skills_index', 'write_oauth_discovery_files', 'write_mcp_server_card_file' ) as $writer ) {
			remove_action( 'shutdown', array( 'TWTAEO_AI_Ready', $writer ) );
		}
		TWTAEO_AI_Ready::delete_wellknown_files();
	}

	/**
	 * Take the plugin's URLs out of the saved rewrite rules and .htaccess. The
	 * plugin is still loaded during this request, so its rules have to be
	 * withdrawn before the flush or they would simply be saved again.
	 */
	private static function remove_rewrites() {
		global $wp_rewrite;

		// Makes AI Ready flush again when the plugin is reactivated.
		delete_option( 'twtaeo_air_rules_flushed' );

		remove_filter( 'mod_rewrite_rules', array( 'TWTAEO_AI_Ready', 'inject_wellknown_htaccess_rules' ) );

		if ( $wp_rewrite instanceof WP_Rewrite ) {
			foreach ( (array) $wp_rewrite->extra_rules_top as $pattern => $query ) {
				if ( is_string( $query ) && false !== strpos( $query, 'twtaeo_' ) ) {
					unset( $wp_rewrite->extra_rules_top[ $pattern ] );
				}
			}
		}
		foreach ( array( 'twtaeo_hub', 'twtaeo_review' ) as $post_type ) {
			if ( post_type_exists( $post_type ) ) {
				unregister_post_type( $post_type );
			}
		}

		flush_rewrite_rules();
	}
}
