<?php
/**
 * Price Conflicts: the same product or plan with different prices on
 * different pages, and the owner's answer to "which one is correct?".
 *
 * TWTAEO_Price_Reader finds prices that belong to a name. This class keeps
 * them per page, compares them, and asks. A store's own price (WooCommerce,
 * Easy Digital Downloads) counts as one more place that states it.
 *
 * Once the owner picks a price, the others become old wording: they go into
 * the phrase index of TWTAEO_Stale_Claims, which lists every place that still
 * says them, in whatever words, until they are fixed or ignored.
 *
 * It works as the first job of a stale claim scan and again whenever a page is
 * saved. No AI, and nothing leaves the site.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Price_Conflicts {

	const TABLE      = 'twtaeo_prices';
	const DB_VERSION = '1';
	const OPTION_DB  = 'twtaeo_prices_db';
	const NAMES      = 'twtaeo_price_names';
	const BUILD      = 'twtaeo_price_build';   // Names and pages collected by the running scan.
	const ANSWERS    = 'twtaeo_price_answers';

	/** The job's name in the stale scan's queue. */
	const JOB = '@prices';

	const BATCH       = 100;
	const MAX_NAMES   = 5000;
	const MAX_AMOUNTS = 5;    // More prices than this for one name: it is not one thing.
	const MAX_ANSWERS = 300;

	private function __construct() {}

	// ── Table ────────────────────────────────────────────────────────────────

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function is_ready() {
		return get_option( self::OPTION_DB ) === self::DB_VERSION;
	}

	public static function maybe_create_table() {
		global $wpdb;
		if ( self::is_ready() ) {
			return;
		}
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			location varchar(30) NOT NULL DEFAULT '',
			field_key varchar(100) NOT NULL DEFAULT '',
			name_key varchar(100) NOT NULL DEFAULT '',
			name varchar(100) NOT NULL DEFAULT '',
			currency varchar(5) NOT NULL DEFAULT '',
			unit varchar(40) NOT NULL DEFAULT '',
			is_from tinyint(1) NOT NULL DEFAULT 0,
			amount decimal(16,2) NOT NULL DEFAULT 0,
			price varchar(40) NOT NULL DEFAULT '',
			snippet varchar(300) NOT NULL DEFAULT '',
			seen datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY object_id (object_id),
			KEY name_price (name_key,currency,amount)
		) {$charset};" );
		update_option( self::OPTION_DB, self::DB_VERSION, false );
	}

	// ── What a page says ─────────────────────────────────────────────────────

	/** @return array<string,array{0:string,1:int}> Key => name, and whether text must say "plan" with it. */
	private static function names() {
		$names = get_option( self::NAMES, array() );
		return is_array( $names ) ? $names : array();
	}

	/** The site's own names, which may stand in front of a plan's. */
	private static function brands() {
		$company = get_option( 'twtaeo_company', array() );
		$out     = array( TWTAEO_Price_Reader::key( get_bloginfo( 'name' ) ) );
		if ( is_array( $company ) && ! empty( $company['name'] ) && is_string( $company['name'] ) ) {
			$out[] = TWTAEO_Price_Reader::key( $company['name'] );
		}
		return array_filter( $out );
	}

	/**
	 * Every field of a post that can hold a price, as HTML that keeps what is a
	 * heading and what stands under it.
	 *
	 * @return array<int,array{0:string,1:string,2:string}> Location, field key, HTML.
	 */
	private static function fields( $post ) {
		$out = array();
		foreach ( TWTAEO_Stale_Claims::raw_fields( $post ) as $field ) {
			list( $location, $key, $html ) = $field;
			if ( ! TWTAEO_Price_Reader::may_have_price( $html ) && ! in_array( $location, array( 'schema', 'page_builder' ), true ) ) {
				continue;
			}
			if ( '' !== $key && in_array( $location, array( 'schema', 'faq_schema', 'page_builder', 'custom_field' ), true ) ) {
				if ( '_twtaeo_custom_schemas' === $key ) {
					continue; // Two locations in one field: below.
				}
				$html = self::data_html( get_post_meta( $post->ID, $key, true ) );
			}
			if ( 'content' === $location && preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script#is', $html, $all ) ) {
				$out[] = array( 'schema', '', self::data_html( array_map( 'trim', $all[1] ) ) );
			}
			$out[] = array( $location, $key, $html );
		}
		$custom = get_post_meta( $post->ID, '_twtaeo_custom_schemas', true );
		if ( $custom ) {
			$custom = is_string( $custom ) ? json_decode( $custom, true ) : $custom;
			if ( is_array( $custom ) ) {
				$out[] = array( 'faq_schema', '_twtaeo_custom_schemas', self::data_html( $custom['FAQPage'] ?? array() ) );
				unset( $custom['FAQPage'] );
				$out[] = array( 'schema', '_twtaeo_custom_schemas', self::data_html( $custom ) );
			}
		}
		return $out;
	}

	/** Stored data (schema, FAQs, Elementor) as simple HTML. */
	private static function data_html( $value ) {
		if ( is_string( $value ) ) {
			$first = substr( ltrim( $value ), 0, 1 );
			$json  = '{' === $first || '[' === $first ? json_decode( $value, true ) : null;
			if ( ! is_array( $json ) ) {
				return '<p>' . $value . '</p>';
			}
			$value = $json;
		}
		$value = is_object( $value ) ? get_object_vars( $value ) : $value;
		if ( ! is_array( $value ) ) {
			return '';
		}
		$text = static function ( $v ) {
			return is_scalar( $v ) ? trim( (string) $v ) : '';
		};
		$html = '';

		// A question and its answer.
		$q = $text( $value['question'] ?? ( isset( $value['acceptedAnswer'] ) ? ( $value['name'] ?? '' ) : '' ) );
		$a = $value['acceptedAnswer'] ?? ( $value['answer'] ?? '' );
		$a = $text( is_array( $a ) ? ( $a['text'] ?? '' ) : $a );
		if ( '' !== $q && '' !== $a ) {
			return '<h3>' . $q . '</h3><p>' . $a . '</p>';
		}

		// Something with a name and an offer.
		$name = $text( $value['name'] ?? ( $value['title'] ?? ( $value['heading'] ?? '' ) ) );
		if ( '' !== $name ) {
			$offers = $value['offers'] ?? array( $value );
			$offers = is_array( $offers ) ? ( isset( $offers[0] ) ? $offers : array( $offers ) ) : array();
			foreach ( $offers as $offer ) {
				if ( ! is_array( $offer ) ) {
					continue;
				}
				$low   = $text( $offer['lowPrice'] ?? '' );
				$price = '' !== $low ? $low : $text( $offer['price'] ?? '' );
				if ( ! preg_match( '/^\D{0,4}\d[\d.,]*$/u', $price ) ) {
					continue;
				}
				$sign = '';
				if ( is_numeric( $price ) ) {
					$sign = isset( $offer['currency_symbol'] ) ? TWTAEO_Stale_Claims::elementor_symbol( $offer ) : self::home_sign( $text( $offer['priceCurrency'] ?? ( $offer['currency'] ?? '' ) ) );
				}
				$html .= '<h3>' . $name . '</h3><p>' . ( '' !== $low ? 'from ' : '' ) . $sign . ( preg_match( '/^[A-Z]{3}$/', $sign ) ? ' ' : '' ) . $price . ' ' . $text( $offer['period'] ?? '' ) . '</p><h3></h3>';
			}
		}

		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) || is_object( $item ) ) {
				if ( 'offers' !== $key || '' === $name ) {
					$html .= self::data_html( $item );
				}
			} elseif ( is_string( $item ) && '' !== $item ) {
				$first = substr( ltrim( $item ), 0, 1 );
				if ( '{' === $first || '[' === $first ) {
					$html .= self::data_html( $item );
				} elseif ( preg_match( '/\s|\p{Sc}|</u', $item ) ) {
					$html .= '<p>' . $item . '</p>';
				}
			}
			// The kind of an Elementor widget is beside its settings, not in them.
			if ( 'settings' === $key && is_array( $item ) && 'heading' === ( $value['widgetType'] ?? '' ) && '' !== $text( $item['title'] ?? '' ) ) {
				$html .= '<h3>' . $text( $item['title'] ) . '</h3>';
			}
		}
		return $html;
	}

	/** The sign for a code; the site's own dollar is written $, as in its text. */
	private static function home_sign( $code ) {
		$code = strtoupper( $code );
		$home = '';
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$home = get_woocommerce_currency();
		} elseif ( function_exists( 'edd_get_currency' ) ) {
			$home = edd_get_currency();
		}
		$sign = TWTAEO_Price_Reader::sign( '' === $code ? ( '' === $home ? 'USD' : $home ) : $code );
		return '$' === substr( $sign, -1 ) && 'R$' !== $sign && ( '' === $home || $home === $code || '' === $code ) ? '$' : $sign;
	}

	/**
	 * What the store charges for a product, by the shop plugin itself.
	 *
	 * @return array{sign:string,amounts:float[]}|null
	 */
	private static function store_prices( $post ) {
		$amounts = array();
		if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product && ! $product->is_type( 'grouped' ) ) {
				if ( $product->is_type( 'variable' ) ) {
					foreach ( array( false, true ) as $display ) {
						$all     = (array) $product->get_variation_prices( $display );
						$amounts = array_merge( $amounts, array_values( (array) ( $all['price'] ?? array() ) ), array_values( (array) ( $all['regular_price'] ?? array() ) ) );
					}
				} else {
					foreach ( array( $product->get_price(), $product->get_regular_price(), $product->get_sale_price() ) as $price ) {
						if ( '' !== (string) $price ) {
							$amounts[] = $price;
							$amounts[] = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product, array( 'price' => $price ) ) : $price;
						}
					}
				}
			}
		} elseif ( 'download' === $post->post_type && function_exists( 'edd_get_download_price' ) ) {
			if ( function_exists( 'edd_has_variable_prices' ) && edd_has_variable_prices( $post->ID ) ) {
				$amounts = array_column( (array) edd_get_variable_prices( $post->ID ), 'amount' );
			} else {
				$amounts = array( edd_get_download_price( $post->ID ) );
			}
		}
		$amounts = array_filter( array_map( 'floatval', $amounts ) );

		/**
		 * Prices a shop plugin charges for a product. Return amounts to have
		 * another shop's prices compared with what the pages say.
		 *
		 * @param float[] $amounts
		 * @param WP_Post $post
		 */
		$amounts = array_values( array_unique( array_map( 'floatval', (array) apply_filters( 'twtaeo_store_prices', array_values( $amounts ), $post ) ) ) );
		return $amounts ? array(
			'sign'    => self::home_sign( '' ),
			'amounts' => $amounts,
		) : null;
	}

	private static function is_public( $post ) {
		return $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password && in_array( $post->post_type, TWTAEO_Stale_Claims::scan_types(), true );
	}

	/** Names one post brings: its title, if it can be sold, and those its text prices. */
	private static function names_of( $post, array $fields, $store ) {
		$out = array();
		if ( ! in_array( $post->post_type, array( 'post', 'wp_block' ), true ) ) {
			$n = TWTAEO_Price_Reader::name( preg_replace( '/\s+[|–—]\s.*$/u', '', $post->post_title ), (bool) $store );
			if ( $n ) {
				$out[ $n[0] ] = array( $n[1], $n[2] );
			}
		}
		foreach ( $fields as $field ) {
			$out += TWTAEO_Price_Reader::discover( $field[2] );
		}
		return $out;
	}

	/**
	 * Read one post again and store what it says things cost.
	 *
	 * @param int $post_id
	 */
	public static function check_post( $post_id ) {
		global $wpdb;
		self::maybe_create_table();
		$post = get_post( $post_id );
		if ( ! self::is_public( $post ) ) {
			self::forget( $post_id );
			return;
		}
		$fields = self::fields( $post );
		$store  = self::store_prices( $post );
		$names  = self::names();
		$new    = array_diff_key( self::names_of( $post, $fields, $store ), $names );
		if ( $new && ( $fields || $store ) && count( $names ) < self::MAX_NAMES ) {
			$names += $new;
			update_option( self::NAMES, $names, false );
		}

		$title = TWTAEO_Price_Reader::name( $post->post_title, true );
		$rows  = array();
		foreach ( $fields as $field ) {
			$found = TWTAEO_Price_Reader::read( $field[2], $names, self::brands() );
			if ( ! $found && $store && $title && in_array( $field[0], array( 'meta_description', 'og_description', 'seo_title', 'og_title' ), true ) ) {
				// "Yours for $45" in a product's own description is about that product.
				$prices = TWTAEO_Price_Reader::prices( TWTAEO_Stale_Matcher::normalize( $field[2] ) );
				if ( 1 === count( $prices ) ) {
					$found[] = array(
						'key'     => $title[0],
						'name'    => $title[1],
						'price'   => $prices[0]['raw'],
						'snippet' => mb_substr( TWTAEO_Stale_Matcher::normalize( $field[2] ), 0, 300 ),
					) + $prices[0];
				}
			}
			foreach ( $found as $m ) {
				$rows[ implode( '|', array( $field[0], $field[1], $m['key'], $m['currency'], $m['unit'], $m['from'], $m['amount'] ) ) ] = array( $field[0], $field[1], $m );
			}
		}
		if ( $store && $title ) {
			$amounts = $store['amounts'];
			foreach ( array_merge( array( array( min( $amounts ), 1 ) ), array_map( static fn( $a ) => array( $a, 0 ), $amounts ) ) as $a ) {
				$text   = self::money( $store['sign'], $a[0] );
				$rows[] = array(
					'store',
					'',
					array(
						'key'      => $title[0],
						'name'     => $title[1],
						'currency' => $store['sign'],
						'unit'     => '',
						'from'     => $a[1],
						'amount'   => $a[0],
						'price'    => $text,
						'snippet'  => $title[1] . ': ' . $text,
					),
				);
			}
		}

		self::forget( $post_id );
		$now = current_time( 'mysql', true );
		foreach ( array_slice( $rows, 0, 300 ) as $row ) {
			list( $location, $key, $m ) = $row;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->insert(
				self::table(),
				array(
					'object_id' => (int) $post_id,
					'location'  => $location,
					'field_key' => mb_substr( $key, 0, 100 ),
					'name_key'  => mb_substr( $m['key'], 0, 100 ),
					'name'      => mb_substr( $m['name'], 0, 100 ),
					'currency'  => $m['currency'],
					'unit'      => mb_substr( $m['unit'], 0, 40 ),
					'is_from'   => (int) $m['from'],
					'amount'    => $m['amount'],
					'price'     => mb_substr( $m['price'], 0, 40 ),
					'snippet'   => mb_substr( $m['snippet'], 0, 300 ),
					'seen'      => $now,
				)
			);
		}
		self::$conflicts = null;
	}

	public static function forget( $post_id ) {
		global $wpdb;
		if ( self::is_ready() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->delete( self::table(), array( 'object_id' => (int) $post_id ) );
			self::$conflicts = null;
		}
	}

	// ── The scan's first job ─────────────────────────────────────────────────

	/**
	 * One step: first the names on every page, then the prices beside them.
	 *
	 * @param array    $state The stale scan's state.
	 * @param callable $stop
	 * @return array State.
	 */
	public static function step( array $state, $stop ) {
		global $wpdb;
		self::maybe_create_table();
		if ( 0 === $state['stage'] ) {
			if ( 0 === $state['cursor'] ) {
				$state['began'] = current_time( 'mysql', true );
				$build          = array( 'names' => array(), 'ids' => array() );
			} else {
				$build = get_option( self::BUILD, array() ) + array( 'names' => array(), 'ids' => array() );
			}
			$types = TWTAEO_Stale_Claims::scan_types();
			$marks = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $marks is generated to match the values.
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ( {$marks} ) ORDER BY ID LIMIT %d", array_merge( array( $state['cursor'] ), $types, array( self::BATCH ) ) ) ) );
			_prime_post_caches( $ids, false, true );
			$seen = 0;
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( self::is_public( $post ) ) {
					$fields = self::fields( $post );
					$store  = self::store_prices( $post );
					$names  = self::names_of( $post, $fields, $store );
					if ( count( $build['names'] ) < self::MAX_NAMES ) {
						$build['names'] = $names + $build['names'];
					}
					if ( $fields || $store ) {
						$build['ids'][] = $id;
					}
				}
				$state['cursor'] = $id;
				++$state['objects'];
				++$seen;
				if ( $stop() ) {
					break;
				}
			}
			if ( $seen === count( $ids ) && count( $ids ) < self::BATCH ) {
				update_option( self::NAMES, $build['names'], false );
				$state['stage']  = 1;
				$state['cursor'] = 0;
			}
			update_option( self::BUILD, $build, false );
			return $state;
		}

		$ids   = (array) ( get_option( self::BUILD, array() )['ids'] ?? array() );
		$slice = array_slice( $ids, $state['cursor'], self::BATCH );
		_prime_post_caches( $slice, false, true );
		foreach ( $slice as $id ) {
			self::check_post( $id );
			++$state['cursor'];
			if ( $stop() ) {
				break;
			}
		}
		if ( $state['cursor'] >= count( $ids ) ) {
			// What this scan did not see is gone.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE seen < %s', $state['began'] ) );
			delete_option( self::BUILD );
			self::$conflicts = null;
			$state['stage']  = 0;
			$state['cursor'] = 0;
			++$state['pos'];
		}
		return $state;
	}

	// ── Comparing ────────────────────────────────────────────────────────────

	/** @var array|null */
	private static $conflicts = null;

	/** "a month" and nothing said can be the same price; "a month" and "a year" can't. */
	private static function same_unit( $a, $b ) {
		return $a === $b || '' === $a || '' === $b;
	}

	/**
	 * Names whose places disagree, and the owner hasn't settled.
	 *
	 * @return array<string,array> Id => key, name, currency, unit, from, amounts (each with its rows).
	 */
	public static function open() {
		global $wpdb;
		if ( null !== self::$conflicts ) {
			return self::$conflicts;
		}
		self::$conflicts = array();
		if ( ! self::is_ready() ) {
			return array();
		}
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; placeholders match the values.
		$keys = $wpdb->get_col( "SELECT name_key FROM {$table} GROUP BY name_key, currency, is_from HAVING COUNT( DISTINCT amount ) > 1 AND SUM( location <> 'store' ) > 0 ORDER BY name_key LIMIT 1000" );
		$rows = array();
		foreach ( array_chunk( array_unique( $keys ), 200 ) as $chunk ) {
			$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE name_key IN ( " . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ' ) ORDER BY object_id, id', $chunk ) ) );
		}
		// phpcs:enable
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row->name_key . '|' . $row->currency . '|' . $row->is_from ][ $row->unit ][] = $row;
		}
		foreach ( $groups as $id => $units ) {
			$plain = $units[''] ?? array();
			unset( $units[''] );
			if ( ! $units ) {
				$units = array( '' => array() );
			}
			foreach ( $units as $unit => $list ) {
				if ( 1 === count( $units ) ) {
					// An amount without "a month" belongs here unless it is far off, like a yearly price.
					$ref  = $list ? (float) $list[0]->amount : 0;
					$list = array_merge(
						$list,
						array_filter(
							$plain,
							static function ( $r ) use ( $ref ) {
								return ! $ref || ( $r->amount <= 4 * $ref && $r->amount >= $ref / 4 );
							}
						)
					);
				}
				$c = self::compare( $list, (string) $unit );
				if ( $c ) {
					self::$conflicts[ substr( md5( $id . '|' . $unit ), 0, 11 ) ] = $c;
				}
			}
		}
		return self::$conflicts;
	}

	/** One name, one currency, one unit: do its places disagree? */
	private static function compare( array $rows, $unit ) {
		if ( ! $rows ) {
			return null;
		}
		$answer  = self::answer_for( $rows[0]->name_key, $rows[0]->currency, $unit, (int) $rows[0]->is_from );
		$places  = array();
		$amounts = array();
		foreach ( $rows as $row ) {
			$amount = self::cents( $row->amount );
			if ( $answer && in_array( $amount, $answer['wrong'], true ) ) {
				continue; // Settled: the stale claim check has it.
			}
			$places[ $row->object_id . '|' . $row->location . '|' . $row->field_key ][ $amount ] = true;
			$amounts[ $amount ][] = $row;
		}
		$written = array_filter( array_keys( $amounts ), static fn( $a ) => (bool) array_filter( $amounts[ $a ], static fn( $r ) => 'store' !== $r->location ) );
		if ( count( $amounts ) < 2 || count( $written ) > self::MAX_AMOUNTS ) {
			return null;
		}
		if ( $answer && ! array_diff( array_map( 'strval', array_keys( $amounts ) ), $answer['both'] ) ) {
			return null; // The owner said these are all right.
		}
		// A page that lists both prices agrees with a page that has one of them.
		$clash = array();
		$sets  = array();
		foreach ( $places as $set ) {
			ksort( $set );
			$sets[ implode( '|', array_keys( $set ) ) ] = $set; // Thousands of pages, a handful of combinations.
		}
		$sets = array_values( $sets );
		foreach ( $sets as $i => $a ) {
			for ( $n = $i + 1, $count = count( $sets ); $n < $count; $n++ ) {
				if ( ! array_intersect_key( $a, $sets[ $n ] ) ) {
					$clash += $a + $sets[ $n ];
				}
			}
		}
		$amounts = array_intersect_key( $amounts, $clash );
		if ( count( $amounts ) < 2 ) {
			return null;
		}
		ksort( $amounts );
		return array(
			'key'      => $rows[0]->name_key,
			'name'     => $rows[0]->name,
			'currency' => $rows[0]->currency,
			'unit'     => $unit,
			'from'     => (int) $rows[0]->is_from,
			'amounts'  => $amounts,
		);
	}

	/** Open questions, for the Dashboard. */
	public static function count() {
		return count( self::open() );
	}

	private static function cents( $amount ) {
		return number_format( (float) $amount, 2, '.', '' );
	}

	/** An amount as a reader writes it. */
	public static function money( $sign, $amount, $unit = '', $from = 0 ) {
		$amount = (float) $amount;
		$number = number_format_i18n( $amount, floor( $amount ) === $amount ? 0 : 2 );
		$text   = preg_match( '/^[A-Z]{3}$/', $sign ) ? $number . ' ' . $sign : $sign . $number;
		$units  = array(
			'month'             => __( 'a month', 'twt-aeo-ultimate' ),
			'month paid yearly' => __( 'a month, paid yearly', 'twt-aeo-ultimate' ),
			'year'              => __( 'a year', 'twt-aeo-ultimate' ),
			'week'              => __( 'a week', 'twt-aeo-ultimate' ),
			'day'               => __( 'a day', 'twt-aeo-ultimate' ),
			'hour'              => __( 'an hour', 'twt-aeo-ultimate' ),
			'once'              => __( 'one time', 'twt-aeo-ultimate' ),
		);
		if ( '' !== $unit ) {
			$text .= ' ' . ( $units[ $unit ] ?? '/ ' . $unit );
		}
		/* translators: %s: a price. */
		return $from ? sprintf( __( 'from %s', 'twt-aeo-ultimate' ), $text ) : $text;
	}

	// ── The owner's answers ──────────────────────────────────────────────────

	/**
	 * @return array<string,array{key:string,name:string,currency:string,unit:string,from:int,right:string,wrong:string[],both:string[],date:string}>
	 */
	public static function answers() {
		$all = get_option( self::ANSWERS, array() );
		return is_array( $all ) ? $all : array();
	}

	private static function answer_for( $key, $currency, $unit, $from, &$id = null ) {
		foreach ( self::answers() as $id => $a ) {
			if ( $a['key'] === $key && $a['currency'] === $currency && (int) $a['from'] === (int) $from && self::same_unit( $a['unit'], $unit ) ) {
				return $a;
			}
		}
		$id = null;
		return null;
	}

	/**
	 * Settle a question.
	 *
	 * @param string $id     From open().
	 * @param string $choice One of its amounts, or 'both' when none is wrong.
	 * @return bool
	 */
	public static function answer( $id, $choice ) {
		$c = self::open()[ $id ] ?? null;
		if ( ! $c || ( 'both' !== $choice && ! isset( $c['amounts'][ $choice ] ) ) ) {
			return false;
		}
		$amounts = array_map( 'strval', array_keys( $c['amounts'] ) );
		$old     = self::answer_for( $c['key'], $c['currency'], $c['unit'], $c['from'], $old_id );
		$all     = self::answers();
		if ( $old_id ) {
			unset( $all[ $old_id ] );
		}
		$wrong = $old ? $old['wrong'] : array();
		$both  = $old ? $old['both'] : array();
		if ( 'both' === $choice ) {
			$both = array_values( array_unique( array_merge( $both, $amounts ) ) );
		} else {
			$wrong = array_values( array_unique( array_merge( array_diff( $wrong, array( $choice ) ), array_diff( $amounts, array( $choice ) ) ) ) );
			$both  = array_values( array_diff( $both, $wrong ) );
		}
		$all[ $old_id ? $old_id : 'p' . $id ] = array(
			'key'      => $c['key'],
			'name'     => $c['name'],
			'currency' => $c['currency'],
			'unit'     => $c['unit'],
			'from'     => $c['from'],
			'right'    => 'both' === $choice ? ( $old ? $old['right'] : '' ) : (string) $choice,
			'wrong'    => $wrong,
			'both'     => $both,
			'date'     => wp_date( 'Y-m-d' ),
		);
		self::save( array_slice( $all, -self::MAX_ANSWERS, null, true ) );
		return true;
	}

	/** Forget an answer; if the pages still disagree, the question comes back. */
	public static function undo( $id ) {
		$all = self::answers();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		self::save( $all );
		return true;
	}

	private static function save( array $all ) {
		update_option( self::ANSWERS, $all, false );
		self::$conflicts = null;
		TWTAEO_Stale_Claims::answers_changed();
	}

	/**
	 * Prices the owner ruled out, for the phrase index.
	 *
	 * @return array<string,array> Hash => index entry, with a price rule in place of wording to look for.
	 */
	public static function phrases() {
		$out = array();
		foreach ( self::answers() as $id => $a ) {
			foreach ( '' === $a['right'] ? array() : $a['wrong'] as $amount ) {
				$out[ md5( 'price|' . $id . '|' . $amount ) ] = array(
					'phrase'     => $a['name'] . ' ' . self::money( $a['currency'], $amount, $a['unit'], $a['from'] ),
					'post_id'    => 0,
					'entry_id'   => $id,
					'entry_date' => $a['date'],
					'price'      => array( $a['key'], $a['currency'], $a['unit'], (int) $a['from'], $amount ),
				);
			}
		}
		return $out;
	}

	/** What a post says things cost, as last read. */
	public static function mentions( $post_id ) {
		global $wpdb;
		if ( ! self::is_ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; must be current.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE object_id = %d ORDER BY id', $post_id ) );
	}

	/** Whether a mention is the one a rule from phrases() is about. */
	public static function matches( $row, array $rule ) {
		return $row->name_key === $rule[0] && $row->currency === $rule[1] && self::same_unit( $row->unit, $rule[2] ) && (int) $row->is_from === $rule[3] && self::cents( $row->amount ) === $rule[4];
	}

	/** The next posts that break a rule, for the scan. */
	public static function posts_with( array $rule, $after, $limit ) {
		global $wpdb;
		if ( ! self::is_ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT object_id, object_id AS cursor_id FROM ' . self::table() . ' WHERE object_id > %d AND name_key = %s AND currency = %s AND is_from = %d AND amount = %s ORDER BY object_id LIMIT %d', $after, $rule[0], $rule[1], $rule[3], $rule[4], $limit ) );
	}
}
