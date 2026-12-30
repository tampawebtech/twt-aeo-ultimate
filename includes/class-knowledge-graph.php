<?php
/**
 * Knowledge Graph engine.
 *
 * Emits a single, unified `@graph` per page instead of a bag of loose JSON-LD
 * blocks. The backbone is an identity spine — WebSite → publisher → Organization,
 * and a WebPage node that is part of the WebSite and points (`about`) at the
 * primary entity — all cross-referenced by canonical `@id` hashes so an AI
 * crawler receives one woven web of data.
 *
 * The Organization is built from the Company Profile, so its external grounding
 * (`sameAs`, including Wikipedia) is carried automatically. When this module is
 * active it is the site's identity source, so the standalone Organization writer
 * defers to it (see TWTAEO_Company_Schema_Writer).
 *
 * @package TWTAEO_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Knowledge_Graph {

	/**
	 * Filter each per-type schema writer contributes its node(s) to. When the page
	 * folds, writers hang their nodes here instead of emitting their own <script>
	 * block, so the whole page ships one woven @graph.
	 *
	 *   add_filter( 'twtaeo_kg_nodes', callback, 10, 2 );
	 *   callback( array $nodes, array $context ) : array $nodes
	 *
	 * $context = { post_id, url, webpage_id, org_id, has_org, is_front }.
	 */
	const NODE_FILTER = 'twtaeo_kg_nodes';

	/**
	 * Minimum number of non-spine schema nodes (real blocks the plugin would emit
	 * separately) a page must carry before the graph folds them into one. Below
	 * this, the graph stays out of the way and the individual writers emit as usual.
	 */
	const FOLD_THRESHOLD = 2;

	/** Per-request fold decision (null until computed). @var bool|null */
	private static $folding = null;

	/** Cached candidate graph from the fold decision, reused by output(). */
	private static $graph = null;

	/** How many further descriptions were merged into the Organization. @var int */
	private static $org_merges = 0;

	/** True once this request's graph went out inside Yoast's. @var bool */
	private static $merged_into_yoast = false;

	/** The @types in Yoast's final graph on this request. @var string[] */
	private static $yoast_types = array();

	/** True once this request's graph went out inside Rank Math's. @var bool */
	private static $merged_into_rank_math = false;

	/** The @types in Rank Math's printed graph on this request. @var string[] */
	private static $rank_math_types = array();

	public static function register_hooks() {
		// Priority 1 — decide and, if folding, emit the graph before the writers run.
		add_action( 'wp_head', array( __CLASS__, 'output' ), 1 );

		// With Yoast active, ship one graph instead of two: our nodes are merged
		// into Yoast's. Priority 30 runs after the Schema Conflicts suppressions
		// (20), so a Yoast node the merchant switched off is gone before ours is
		// added. If Yoast prints no graph on a page, the fallback prints ours.
		add_filter( 'wpseo_schema_graph', array( __CLASS__, 'merge_into_yoast' ), 30 );
		// The same for Rank Math: its final, validated graph (printed from
		// wp_head priority 1) gets our nodes merged in.
		add_filter( 'rank_math/schema/validated_data', array( __CLASS__, 'merge_into_rank_math' ), 30 );
		add_action( 'wp_head', array( __CLASS__, 'output_fallback' ), 99 );
	}

	/**
	 * Whether Rank Math writes the page head (it holds everything back until
	 * its account screen is answered), so the graph goes out through its graph.
	 */
	private static function rank_math_active() {
		return class_exists( 'TWTAEO_SEO_Compatibility' ) && TWTAEO_SEO_Compatibility::rank_math_writes_head();
	}

	/**
	 * Merge this page's graph into Rank Math's: same rules as Yoast's merge.
	 * Rank Math's array is keyed (publisher, WebSite, WebPage, richSnippet…);
	 * its keys are kept and our extra nodes appended.
	 *
	 * @param mixed $data Rank Math's validated JSON-LD data.
	 * @return mixed
	 */
	public static function merge_into_rank_math( $data ) {
		if ( ! is_array( $data ) || empty( $data ) || is_admin() ) {
			return $data;
		}
		$types = array();
		foreach ( $data as $node ) {
			foreach ( (array) ( is_array( $node ) ? ( $node['@type'] ?? array() ) : array() ) as $t ) {
				if ( is_string( $t ) ) {
					$types[] = $t;
				}
			}
		}
		self::$rank_math_types = array_values( array_unique( $types ) );
		if ( ! self::is_folding() || empty( self::$graph['@graph'] ) ) {
			return $data;
		}
		$keys   = array_keys( $data );
		$theirs = array_values( $data );
		$merged = self::merge_graphs( $theirs, self::yield_to_rank_math( $theirs, self::$graph['@graph'] ) );
		$out    = array();
		foreach ( $merged as $i => $node ) {
			if ( isset( $keys[ $i ] ) ) {
				$out[ $keys[ $i ] ] = $node;
			} else {
				$out[] = $node;
			}
		}
		self::$merged_into_rank_math = true;
		return $out;
	}

	/** Types a page has one of. If Rank Math prints one, ours is left out. */
	const ONE_PER_PAGE = array( 'FAQPage', 'QAPage', 'HowTo', 'Product', 'ProductGroup', 'Service', 'Recipe', 'Event', 'Course', 'JobPosting', 'Book', 'SoftwareApplication', 'ContactPage', 'AboutPage' );

	/**
	 * Our nodes without the ones Rank Math already covers, and with the company
	 * pointed at Rank Math's own site identity when that is the same company.
	 *
	 * Rank Math set to "Person" (its default before setup) describes the site as
	 * /#person, typed Person or Person + Organization. When that node carries
	 * the company's name, ours fills its gaps instead of standing beside it.
	 *
	 * @param array $theirs Rank Math's nodes.
	 * @param array $ours   Our nodes.
	 * @return array
	 */
	public static function yield_to_rank_math( array $theirs, array $ours ) {
		$covered  = array(); // Type => the @id of Rank Math's node, or ''.
		$identity = null;
		foreach ( $theirs as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$id = isset( $node['@id'] ) ? (string) $node['@id'] : '';
			foreach ( array_intersect( (array) ( $node['@type'] ?? array() ), self::ONE_PER_PAGE ) as $type ) {
				$covered += array( $type => $id );
			}
			if ( home_url( '/#person' ) === $id ) {
				$identity = $node;
			}
		}

		$map  = array();
		$keep = array();
		foreach ( $ours as $node ) {
			$id    = isset( $node['@id'] ) ? (string) $node['@id'] : '';
			$types = (array) ( $node['@type'] ?? array() );
			$same  = array_values( array_intersect( $types, array_keys( $covered ) ) );
			if ( $same ) {
				if ( '' !== $id && '' !== $covered[ $same[0] ] ) {
					$map[ $id ] = $covered[ $same[0] ];
				}
				continue;
			}
			if ( $identity && '' !== $id && self::organization_id() === $id && ! empty( $node['name'] ) && ! empty( $identity['name'] )
				&& 0 === strcasecmp( trim( (string) $identity['name'] ), trim( (string) $node['name'] ) ) ) {
				$map[ $id ]    = (string) $identity['@id'];
				$node['@type'] = self::union_types( $identity['@type'] ?? array(), $types );
			}
			$keep[] = $node;
		}
		return self::remap_refs( $keep, $map );
	}

	/** Whether Yoast is active, so the graph goes out through it. */
	private static function yoast_active() {
		return defined( 'WPSEO_VERSION' );
	}

	/**
	 * Whether Yoast is active but prints no schema: switched off in Yoast's own
	 * settings, or by another plugin (Schema & Structured Data for WP does it),
	 * both through this filter. Asked the way Yoast's presenter asks it.
	 *
	 * @return bool
	 */
	private static function yoast_schema_off() {
		if ( ! self::yoast_active() ) {
			return false;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Yoast's own filter.
		$out = apply_filters( 'wpseo_json_ld_output', array( '_deprecated' => '' ), '' );
		return false === $out || array() === $out;
	}

	/**
	 * Whether Yoast's or Rank Math's printed graph on this request contains a
	 * node of $type. Only meaningful after their head output (wp_head priority 1).
	 *
	 * @param string $type
	 * @return bool
	 */
	public static function yoast_publishes_type( $type ) {
		// Rank Math's graph, once printed (its types are recorded as it prints).
		if ( in_array( $type, self::$rank_math_types, true ) ) {
			return true;
		}
		// Yoast can build its graph without printing it.
		return ! self::yoast_schema_off() && in_array( $type, self::$yoast_types, true );
	}

	/** Whether Yoast or Rank Math describes author pages itself, as a ProfilePage. */
	public static function seo_plugin_has_profile_page() {
		return ( self::yoast_active() && ! self::yoast_schema_off() ) || self::rank_math_active();
	}

	/**
	 * Merge this page's graph into Yoast's: a node both describe (WebSite,
	 * WebPage, Organization, BreadcrumbList, Article, the author) becomes one
	 * node under Yoast's @id, with our details added where Yoast has none;
	 * nodes Yoast lacks (LocalBusiness details, FAQPage, Service, credentials…)
	 * are appended, with every reference pointed at Yoast's @ids.
	 *
	 * @param mixed $graph Yoast's @graph array.
	 * @return mixed
	 */
	public static function merge_into_yoast( $graph ) {
		if ( ! is_array( $graph ) || is_admin() ) {
			return $graph;
		}
		if ( self::is_folding() && ! empty( self::$graph['@graph'] ) ) {
			$graph                   = self::merge_graphs( array_values( $graph ), self::$graph['@graph'] );
			self::$merged_into_yoast = true;
		}
		$types = array();
		foreach ( $graph as $node ) {
			foreach ( (array) ( $node['@type'] ?? array() ) as $t ) {
				if ( is_string( $t ) ) {
					$types[] = $t;
				}
			}
		}
		self::$yoast_types = array_values( array_unique( $types ) );
		return $graph;
	}

	/**
	 * The merge itself, kept free of WordPress state so it can be tested.
	 *
	 * @param array $theirs Yoast's nodes.
	 * @param array $ours   Our nodes.
	 * @return array
	 */
	public static function merge_graphs( array $theirs, array $ours ) {
		// Index Yoast's nodes by @id, and the singletons by type.
		$by_id   = array();
		$by_type = array();
		foreach ( $theirs as $i => $node ) {
			if ( ! empty( $node['@id'] ) ) {
				$by_id[ (string) $node['@id'] ] = $i;
			}
			foreach ( (array) ( $node['@type'] ?? array() ) as $t ) {
				if ( is_string( $t ) ) {
					$by_type[ $t ][] = $i;
				}
			}
		}
		$single = static function ( $type ) use ( $by_type, $theirs ) {
			return ( isset( $by_type[ $type ] ) && 1 === count( $by_type[ $type ] ) ) ? $by_type[ $type ][0] : null;
		};

		// Which of our @ids stand for one of Yoast's nodes.
		$map = array();
		foreach ( $ours as $node ) {
			$id = isset( $node['@id'] ) ? (string) $node['@id'] : '';
			if ( '' === $id || isset( $by_id[ $id ] ) ) {
				continue; // Same @id already (WebSite, Organization, Article usually are).
			}
			$types  = (array) ( $node['@type'] ?? array() );
			$target = null;
			foreach ( array( 'WebPage', 'BreadcrumbList', 'WebSite', 'ProfilePage' ) as $t ) {
				if ( in_array( $t, $types, true ) || ( 'WebPage' === $t && in_array( 'CollectionPage', $types, true ) ) ) {
					$target = $single( $t );
					if ( null === $target && 'WebPage' === $t ) {
						$target = $single( 'CollectionPage' );
					}
					break;
				}
			}
			if ( null === $target && in_array( 'Person', $types, true ) && ! empty( $node['name'] ) ) {
				foreach ( $by_type['Person'] ?? array() as $i ) {
					if ( isset( $theirs[ $i ]['name'] ) && 0 === strcasecmp( trim( $theirs[ $i ]['name'] ), trim( $node['name'] ) ) ) {
						$target = $i;
						break;
					}
				}
			}
			if ( null === $target && array_intersect( $types, array( 'Article', 'BlogPosting', 'NewsArticle' ) ) ) {
				// Yoast calls it Article; Rank Math BlogPosting or NewsArticle.
				foreach ( array( 'Article', 'BlogPosting', 'NewsArticle' ) as $t ) {
					$target = $single( $t );
					if ( null !== $target ) {
						break;
					}
				}
			}
			if ( null !== $target && ! empty( $theirs[ $target ]['@id'] ) ) {
				$map[ $id ] = (string) $theirs[ $target ]['@id'];
			}
		}

		foreach ( $ours as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$node = self::remap_refs( $node, $map );
			$id   = isset( $node['@id'] ) ? (string) $node['@id'] : '';
			if ( '' === $id || ! isset( $by_id[ $id ] ) ) {
				$theirs[] = $node;
				if ( '' !== $id ) {
					$by_id[ $id ] = count( $theirs ) - 1;
				}
				continue;
			}
			// Same entity: Yoast's values stay, ours fill what it lacks. The
			// company also gets the union of types and profile links, so it is
			// still read as a LocalBusiness and keeps every sameAs.
			$i      = $by_id[ $id ];
			$is_org = self::organization_id() === $id || home_url( '/#person' ) === $id;
			foreach ( $node as $key => $value ) {
				if ( '@id' === $key ) {
					continue;
				}
				if ( '@type' === $key ) {
					if ( $is_org ) {
						$theirs[ $i ]['@type'] = self::union_types( $theirs[ $i ]['@type'] ?? array(), $value );
					}
					continue;
				}
				if ( 'sameAs' === $key ) {
					$theirs[ $i ]['sameAs'] = self::union_same_as( $theirs[ $i ]['sameAs'] ?? array(), $value, $theirs[ $i ]['url'] ?? '' );
					continue;
				}
				if ( ! array_key_exists( $key, $theirs[ $i ] ) || '' === $theirs[ $i ][ $key ] || array() === $theirs[ $i ][ $key ] ) {
					$theirs[ $i ][ $key ] = $value;
				}
			}
			// A company named after the site title is the SEO plugin's untouched
			// default (Rank Math fills it in at install), not a name anyone chose:
			// the Company Profile's name wins over it.
			if ( $is_org && ! empty( $node['name'] ) && isset( $theirs[ $i ]['name'] ) && function_exists( 'get_bloginfo' )
				&& 0 === strcasecmp( trim( (string) $theirs[ $i ]['name'] ), trim( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ) ) {
				$theirs[ $i ]['name'] = $node['name'];
			}
		}
		return array_values( $theirs );
	}

	/** Point every {"@id": x} reference (and the node's own @id) through $map. */
	private static function remap_refs( $value, array $map ) {
		if ( ! is_array( $value ) || empty( $map ) ) {
			return $value;
		}
		foreach ( $value as $k => $v ) {
			if ( '@id' === $k && is_string( $v ) && isset( $map[ $v ] ) ) {
				$value[ $k ] = $map[ $v ];
			} elseif ( is_array( $v ) ) {
				$value[ $k ] = self::remap_refs( $v, $map );
			}
		}
		return $value;
	}

	/** Prints our graph after all if Yoast or Rank Math was active but printed none. */
	public static function output_fallback() {
		if ( is_admin() || self::$merged_into_rank_math ) {
			return;
		}
		if ( ! self::yoast_active() && ! self::rank_math_active() ) {
			return;
		}
		if ( self::yoast_active() && self::$merged_into_yoast && ! self::yoast_schema_off() ) {
			return;
		}
		if ( self::is_folding() ) {
			self::print_graph();
		}
	}

	/**
	 * True when this page will fold its schema into a single @graph. The per-type
	 * writers call this to know whether to suppress their own block. The decision
	 * is computed once and cached for the rest of the request.
	 */
	public static function is_folding() {
		if ( null === self::$folding ) {
			self::decide();
		}
		return self::$folding;
	}

	/**
	 * Build the candidate graph once and decide whether to fold, based on how many
	 * non-spine nodes it carries. WebSite + WebPage are pure plumbing and never
	 * count, so a page whose only real schema is the Organization is left alone.
	 */
	private static function decide() {
		if ( is_admin() ) {
			self::$folding = false;
			self::$graph   = null;
			return;
		}

		$graph       = self::build_graph();
		self::$graph = $graph;

		$count = 0;
		foreach ( $graph['@graph'] as $node ) {
			$types = isset( $node['@type'] ) ? (array) $node['@type'] : array();
			if ( in_array( 'WebSite', $types, true ) || in_array( 'WebPage', $types, true ) ) {
				continue;
			}
			$count++;
		}

		// Descriptions of the company merged into the one Organization node still
		// count as the separate blocks they would be without the graph. Counting
		// only the merged node dropped pages below the threshold (2.38.0): they
		// lost WebSite and WebPage, and printed the company once per writer.
		if ( self::has_node( $graph['@graph'], self::organization_id() ) ) {
			$count += self::$org_merges;
		}

		// With Rank Math, anything we add goes inside its graph, where it can be
		// matched against Rank Math's own nodes, never into a second block.
		self::$folding = ( $count >= ( self::rank_math_active() ? 1 : self::FOLD_THRESHOLD ) );

		// With no SEO plugin active, or with Yoast active but its schema switched
		// off, nothing else writes the basic WebSite → WebPage → Organization
		// graph, so fold on any page that has a WebPage node, however few other
		// nodes it carries. (Otherwise the threshold stands: the SEO plugin's own
		// graph covers the basics, and ours merges into Yoast's.)
		$nobody_else = ( class_exists( 'TWTAEO_Classic_SEO' ) && TWTAEO_Classic_SEO::active() ) || self::yoast_schema_off();
		if ( ! self::$folding && $nobody_else ) {
			foreach ( $graph['@graph'] as $node ) {
				$types = isset( $node['@type'] ) ? (array) $node['@type'] : array();
				if ( in_array( 'WebPage', $types, true ) ) {
					self::$folding = true;
					break;
				}
			}
		}
	}

	/** Whether a list of nodes holds one with this @id. */
	private static function has_node( array $list, $id ) {
		foreach ( $list as $node ) {
			if ( isset( $node['@id'] ) && $id === $node['@id'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The `@id`s this request will actually publish.
	 *
	 * ⚠️ Read this, not `is_folding()`, before suppressing another writer's node.
	 * They are not the same question: on a search page this graph can fold while
	 * `webpage_node()` returns null, so a suppression gated on `is_folding()`
	 * could remove a node and put nothing in its place.
	 *
	 * @return string[]
	 */
	public static function published_ids() {
		if ( null === self::$folding ) {
			self::decide();
		}
		if ( ! self::$folding || empty( self::$graph['@graph'] ) ) {
			return array();
		}

		$ids = array();
		foreach ( self::$graph['@graph'] as $node ) {
			if ( ! empty( $node['@id'] ) ) {
				$ids[] = (string) $node['@id'];
			}
		}
		return $ids;
	}

	/**
	 * The `@type`s this request will actually publish, flattened.
	 *
	 * @return string[]
	 */
	public static function published_types() {
		if ( null === self::$folding ) {
			self::decide();
		}
		if ( ! self::$folding || empty( self::$graph['@graph'] ) ) {
			return array();
		}

		$types = array();
		foreach ( self::$graph['@graph'] as $node ) {
			foreach ( (array) ( isset( $node['@type'] ) ? $node['@type'] : array() ) as $type ) {
				if ( is_string( $type ) ) {
					$types[] = $type;
				}
			}
		}
		return array_values( array_unique( $types ) );
	}

	// ── Canonical @ids ───────────────────────────────────────────────────────────

	public static function website_id() {
		return home_url( '/#website' );
	}
	public static function organization_id() {
		return home_url( '/#organization' );
	}
	public static function current_url() {
		if ( is_front_page() || is_home() ) {
			return home_url( '/' );
		}
		if ( is_singular() ) {
			return get_permalink();
		}
		global $wp;
		return home_url( add_query_arg( array(), $wp->request ? trailingslashit( $wp->request ) : '' ) );
	}

	// ── Graph builder ────────────────────────────────────────────────────────────

	/**
	 * Build the unified page graph.
	 *
	 * @return array{'@context':string,'@graph':array}
	 */
	public static function build_graph() {
		// The graph is assembled as an @id-keyed map so that a node contributed by
		// more than one source (e.g. the spine Organization + the Reviews writer's
		// aggregateRating, or the Contact writer's address) is merged into one node
		// rather than duplicated. merge_node() enforces "existing identity wins,
		// new keys fill gaps".
		$nodes            = array();
		self::$org_merges = 0;

		$org = self::organization_node();
		if ( $org ) {
			self::merge_node( $nodes, $org );
		}
		self::merge_node( $nodes, self::website_node( (bool) $org ) );

		// Centrally-defined entities (features #3/#4): every entity node is emitted
		// globally so that any about/mentions @id reference resolves in-graph.
		$entities_available = class_exists( 'TWTAEO_KG_Entities' );
		if ( $entities_available ) {
			foreach ( TWTAEO_KG_Entities::build_entity_nodes() as $node ) {
				self::merge_node( $nodes, $node );
			}
		}

		// Resolve this URL's mapping once — drives the WebPage about/mentions and
		// the synthesized topic node (feature #2).
		$refs = null;
		if ( $entities_available ) {
			$mapping = TWTAEO_KG_Entities::get_mapping_for_url( self::current_url() );
			if ( $mapping ) {
				$refs = TWTAEO_KG_Entities::refs_for_mapping( $mapping, self::current_url() );
				if ( ! empty( $refs['topic_node'] ) ) {
					self::merge_node( $nodes, $refs['topic_node'] );
				}
			}
		}

		$page = self::webpage_node( (bool) $org, $refs );
		if ( $page ) {
			self::merge_node( $nodes, $page );
		}

		// ── Fold the per-type writers in as nodes of this same @graph ──────────────
		// Article / News / FAQ / Service / Product / Contact / Author / Reviews each
		// return their node(s) via the filter instead of printing a separate block.
		$url     = self::current_url();
		$context = array(
			'post_id'    => is_singular() ? (int) get_the_ID() : 0,
			'url'        => $url,
			'webpage_id' => $page ? $page['@id'] : '',
			'org_id'     => $org ? self::organization_id() : '',
			'has_org'    => (bool) $org,
			'is_front'   => ( is_front_page() || is_home() ),
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- NODE_FILTER is the constant 'twtaeo_kg_nodes', already plugin-prefixed.
		$contributed = apply_filters( self::NODE_FILTER, array(), $context );
		if ( is_array( $contributed ) ) {
			foreach ( $contributed as $node ) {
				self::merge_node( $nodes, $node );
			}
		}

		if ( is_singular( 'post' ) ) {
			$nodes = self::fold_author_duplicate( $nodes, $url, get_author_posts_url( (int) get_post_field( 'post_author', get_the_ID() ) ) . '#person' );
		}

		// Weave the page's primary content entity into the WebPage node.
		if ( $page ) {
			self::link_main_entity( $nodes, $page['@id'], $url );
		}

		// ── Remove anything the merchant switched off or handed over ──────────────
		//
		// Applied last, after link_main_entity() has resolved every reference: that
		// helper writes into $nodes[ $page['@id'] ], so removing the WebPage before it
		// runs would silently drop the mainEntity link on a page that keeps its graph.
		//
		// One call for both cases — a switch on the Schema Conflicts screen and a
		// hand-over to AEO Ultimate for WooCommerce — because a writer honouring only
		// one of them would follow half the merchant's instructions. It never removes
		// a whole graph: anything this plugin publishes that nothing else does
		// (Article, News, Service, Author, PR) is kept unless switched off by name.
		// See TWTAEO_Output_Control::filter_graph() for why the two cases strip
		// references differently.
		$nodes = TWTAEO_Output_Control::filter_graph( $nodes );

		// Product and local schema have no switch of their own here — they belong to
		// modules that already gate them — but they can still be handed over.
		foreach ( array( 'schema_product', 'schema_local' ) as $surface ) {
			$nodes = TWTAEO_Commerce_Handoff::drop_superseded( $nodes, $surface );
		}

		return array(
			'@context' => 'https://schema.org',
			'@graph'   => array_values( $nodes ),
		);
	}

	/**
	 * A Person saved as custom schema on a post ({url}#person) that names the
	 * post's author is the author: merge it into the author's own node instead
	 * of publishing the same person twice. The author's values stay, the custom
	 * ones fill gaps, sameAs links are combined, references are repointed, and
	 * an Article whose inline author is that person points at the node.
	 *
	 * @param array  $nodes     Graph map.
	 * @param string $url       The page URL.
	 * @param string $author_id The author node's @id.
	 * @return array
	 */
	public static function fold_author_duplicate( array $nodes, $url, $author_id ) {
		if ( empty( $nodes[ $author_id ]['name'] ) ) {
			return $nodes;
		}
		$name = trim( (string) $nodes[ $author_id ]['name'] );
		$same = static function ( $node ) use ( $name ) {
			return is_array( $node ) && 'Person' === ( $node['@type'] ?? '' )
				&& is_string( $node['name'] ?? null ) && 0 === strcasecmp( trim( $node['name'] ), $name );
		};

		$dup_id = $url . '#person';
		if ( $dup_id !== $author_id && isset( $nodes[ $dup_id ] ) && $same( $nodes[ $dup_id ] ) ) {
			$dup = $nodes[ $dup_id ];
			unset( $nodes[ $dup_id ] );
			if ( ! empty( $dup['sameAs'] ) ) {
				$nodes[ $author_id ]['sameAs'] = self::union_same_as( $nodes[ $author_id ]['sameAs'] ?? array(), $dup['sameAs'], home_url( '/' ) );
			}
			$nodes[ $author_id ] += array_diff_key( $dup, array( '@id' => 1, '@type' => 1 ) );
			$nodes                = self::remap_refs( $nodes, array( $dup_id => $author_id ) );
		}

		foreach ( $nodes as $key => $node ) {
			if ( array_intersect( (array) ( $node['@type'] ?? array() ), array( 'Article', 'BlogPosting', 'NewsArticle' ) )
				&& isset( $node['author'] ) && is_array( $node['author'] )
				&& empty( $node['author']['@id'] ) && $same( $node['author'] ) ) {
				$nodes[ $key ]['author'] = array( '@id' => $author_id );
			}
		}
		return $nodes;
	}

	/**
	 * Merge a node into the @id-keyed graph map.
	 *
	 * Identified nodes ( with an @id ) are keyed by that @id: the first writer to
	 * declare it owns its identity and @type; later contributors only fill in keys
	 * that are not already set (so the Reviews writer can add `aggregateRating` to
	 * the spine Organization without overwriting its name or sameAs). Anonymous
	 * nodes are appended untouched.
	 *
	 * @param array $nodes Graph map, passed by reference.
	 * @param mixed $node  A schema node array.
	 */
	private static function merge_node( array &$nodes, $node ) {
		if ( ! is_array( $node ) || ( empty( $node['@type'] ) && empty( $node['@id'] ) ) ) {
			return;
		}
		$id = isset( $node['@id'] ) ? (string) $node['@id'] : '';
		if ( '' === $id ) {
			$nodes[] = $node;
			return;
		}
		if ( ! isset( $nodes[ $id ] ) ) {
			$nodes[ $id ] = $node;
			return;
		}
		// The company is the one node several writers describe: the Company Profile,
		// the Local Pack, a LocalBusiness saved as custom schema, and a Knowledge
		// Graph entity for the business itself. For it, types and sameAs links are
		// combined instead of first-writer-wins, so the merged node is still read as
		// a LocalBusiness and keeps every profile link. Every other node keeps its
		// first writer's type and sameAs.
		$is_org = ( self::organization_id() === $id );
		if ( $is_org ) {
			self::$org_merges++;
		}
		foreach ( $node as $key => $value ) {
			if ( '@id' === $key ) {
				continue; // Never reassign identity.
			}
			if ( '@type' === $key ) {
				if ( $is_org ) {
					$nodes[ $id ]['@type'] = self::union_types( $nodes[ $id ]['@type'] ?? array(), $value );
				}
				continue; // Other nodes never change type.
			}
			if ( $is_org && 'sameAs' === $key ) {
				$nodes[ $id ]['sameAs'] = self::union_same_as( $nodes[ $id ]['sameAs'] ?? array(), $value, $nodes[ $id ]['url'] ?? '' );
				continue;
			}
			if ( ! array_key_exists( $key, $nodes[ $id ] ) ) {
				$nodes[ $id ][ $key ] = $value;
			}
		}
	}

	/**
	 * Combine two @type values. A generic Thing is dropped once anything more
	 * specific is present; a single type stays a string.
	 *
	 * @param mixed $a
	 * @param mixed $b
	 * @return string|string[]
	 */
	private static function union_types( $a, $b ) {
		$types = array();
		foreach ( array_merge( (array) $a, (array) $b ) as $t ) {
			if ( is_string( $t ) && '' !== $t && ! in_array( $t, $types, true ) ) {
				$types[] = $t;
			}
		}
		if ( count( $types ) > 1 ) {
			$types = array_values( array_diff( $types, array( 'Thing' ) ) );
		}
		return ( 1 === count( $types ) ) ? $types[0] : $types;
	}

	/**
	 * Combine two sameAs lists without duplicates (ignoring case and a trailing
	 * slash), leaving out links to the organization's own site: sameAs points at
	 * other places that describe the entity, never at the site itself or its own
	 * pages.
	 *
	 * @param mixed  $a
	 * @param mixed  $b
	 * @param string $own_url The organization's url.
	 * @return string[]
	 */
	private static function union_same_as( $a, $b, $own_url ) {
		$key   = static function ( $u ) {
			return untrailingslashit( strtolower( trim( (string) $u ) ) );
		};
		$host  = static function ( $u ) {
			$h = wp_parse_url( (string) $u, PHP_URL_HOST );
			return is_string( $h ) ? preg_replace( '/^www\./', '', strtolower( $h ) ) : '';
		};
		$own   = array_filter( array( $host( $own_url ), $host( home_url( '/' ) ) ) );
		$out   = array();
		$seen  = array();
		foreach ( array_merge( (array) $a, (array) $b ) as $u ) {
			if ( ! is_string( $u ) || '' === trim( $u ) ) {
				continue;
			}
			$k = $key( $u );
			if ( isset( $seen[ $k ] ) || in_array( $host( $u ), $own, true ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $u;
		}
		return $out;
	}

	/**
	 * Whether other writers may publish the company under the spine's
	 * Organization @id: there is a Company Profile with a name, and the identity
	 * output isn't switched off. When it is off, merging would hang data on a
	 * node that never ships.
	 *
	 * @return bool
	 */
	public static function can_merge_into_organization() {
		if ( ! class_exists( 'TWTAEO_Company_Profile' ) ) {
			return false;
		}
		$c = TWTAEO_Company_Profile::get();
		if ( empty( $c['name'] ) ) {
			return false;
		}
		return ! class_exists( 'TWTAEO_Output_Control' ) || TWTAEO_Output_Control::enabled( 'schema_identity' );
	}

	/**
	 * Whether a name is the site's own company (the Company Profile's name or
	 * legal name), ignoring case, punctuation and legal suffixes such as Inc or
	 * LLC. Lets the Local Pack, custom schema and Knowledge Graph entities publish
	 * the company under the spine's @id instead of as a second, unconnected
	 * company that answer engines read as a different business.
	 *
	 * @param string $name
	 * @return bool
	 */
	public static function is_own_organization_name( $name ) {
		if ( ! class_exists( 'TWTAEO_Company_Profile' ) ) {
			return false;
		}
		$target = self::normalize_org_name( $name );
		if ( '' === $target ) {
			return false;
		}
		$c = TWTAEO_Company_Profile::get();
		foreach ( array( $c['name'] ?? '', $c['legal_name'] ?? '' ) as $candidate ) {
			if ( '' !== (string) $candidate && self::normalize_org_name( $candidate ) === $target ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lowercase, punctuation-free company name without legal suffixes, so
	 * "Tampa Web Technologies, Inc." and "Tampa Web Technologies" compare equal.
	 *
	 * @param string $name
	 * @return string
	 */
	private static function normalize_org_name( $name ) {
		$n = strtolower( html_entity_decode( wp_strip_all_tags( (string) $name ), ENT_QUOTES, 'UTF-8' ) );
		$n = str_replace( '&', ' and ', $n );
		$n = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $n );
		$n = preg_replace( '/\b(inc|incorporated|llc|ltd|limited|corp|corporation|plc|gmbh|pllc|llp)\b/u', ' ', (string) $n );
		return trim( (string) preg_replace( '/\s+/', ' ', (string) $n ) );
	}

	/**
	 * Point the WebPage at its primary content entity via `mainEntity`, and —
	 * where the vocabulary allows it — give that entity an `isPartOf`
	 * back-reference. The first entity present (by the canonical hash on this
	 * URL) in priority order wins.
	 *
	 * `isPartOf` has domain CreativeWork, so it is only valid on the WebPage
	 * subtypes and Article here. Product / ProductGroup / Service are not
	 * CreativeWorks; for those, `mainEntity` alone carries the relationship.
	 *
	 * @param array  $nodes      Graph map, passed by reference.
	 * @param string $webpage_id The WebPage node @id.
	 * @param string $url        The current page URL (anchor for content @ids).
	 */
	private static function link_main_entity( array &$nodes, $webpage_id, $url ) {
		if ( ! isset( $nodes[ $webpage_id ] ) ) {
			return;
		}
		// `#collection` is last on purpose. A Smart Collection rendered by shortcode
		// onto a product page must not become that page's mainEntity ahead of
		// `#product` — an FAQPage addressed `#faqpage` demoted a Product exactly
		// this way once. On a category archive nothing above it exists, so it wins
		// there, which is the only place it should.
		$creative_work = array( '#article', '#faqpage', '#contactpage' );
		foreach ( array( '#article', '#faqpage', '#product-group', '#product', '#service', '#contactpage', '#collection' ) as $suffix ) {
			$id = $url . $suffix;
			if ( ! isset( $nodes[ $id ] ) ) {
				continue;
			}
			if ( empty( $nodes[ $webpage_id ]['mainEntity'] ) ) {
				$nodes[ $webpage_id ]['mainEntity'] = array( '@id' => $id );
			}
			if ( in_array( $suffix, $creative_work, true ) && empty( $nodes[ $id ]['isPartOf'] ) ) {
				$nodes[ $id ]['isPartOf'] = array( '@id' => $webpage_id );
			}
			return;
		}
	}

	/** Organization node from the Company Profile, with sameAs grounding. */
	private static function organization_node() {
		if ( ! class_exists( 'TWTAEO_Company_Profile' ) ) {
			return null;
		}
		$c = TWTAEO_Company_Profile::get();
		if ( empty( $c['name'] ) ) {
			return null;
		}

		// Type as OnlineStore (a subtype of Organization) when WooCommerce is
		// active, so crawlers and AI read the entity as a store, not a generic org.
		$org_type = class_exists( 'WooCommerce' ) ? array( 'Organization', 'OnlineStore' ) : 'Organization';

		$node = array(
			'@type' => $org_type,
			'@id'   => self::organization_id(),
			'name'  => $c['name'],
			'url'   => ! empty( $c['url'] ) ? $c['url'] : home_url( '/' ),
		);
		if ( ! empty( $c['legal_name'] ) ) {
			$node['legalName'] = $c['legal_name'];
		}
		if ( ! empty( $c['description'] ) ) {
			$node['description'] = $c['description'];
		}
		if ( ! empty( $c['founding_year'] ) ) {
			$node['foundingDate'] = $c['founding_year'];
		}
		if ( ! empty( $c['email'] ) && self::is_public_email( $c['email'] ) ) {
			$node['email'] = $c['email'];
		}
		if ( ! empty( $c['phone'] ) ) {
			$node['telephone'] = $c['phone'];
		}
		if ( ! empty( $c['logo_url'] ) ) {
			$node['logo'] = array(
				'@type' => 'ImageObject',
				'@id'   => home_url( '/#logo' ),
				'url'   => $c['logo_url'],
			);
			$node['image'] = array( '@id' => home_url( '/#logo' ) );
		}
		$same_as = TWTAEO_Company_Profile::get_same_as( $c );
		if ( ! empty( $same_as ) ) {
			$node['sameAs'] = array_values( $same_as );
		}
		$licenses = TWTAEO_Company_Profile::license_credentials( $c );
		if ( ! empty( $licenses ) ) {
			$node['hasCredential'] = $licenses;
		}
		return $node;
	}

	/**
	 * Whether an email is safe to publish in schema — filters out the WordPress
	 * dev/admin defaults and non-routable local/test domains so a placeholder
	 * like dev-email@wpengine.local never ships as a public contact point.
	 *
	 * Public so that scores judge an email by the same rule that decides whether
	 * it ships — a placeholder must never count as a contact signal.
	 *
	 * @param string $email
	 * @return bool
	 */
	public static function is_public_email( $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_email( $email ) ) {
			return false;
		}
		$domain = substr( strrchr( $email, '@' ), 1 );
		foreach ( array( '.local', '.test', '.invalid', '.example', 'example.com', 'example.org', 'wpengine.local' ) as $bad ) {
			if ( $domain === $bad || substr( $domain, -strlen( $bad ) ) === $bad ) {
				return false;
			}
		}
		return true;
	}

	/** WebSite node, publisher pointing to the Organization. */
	private static function website_node( $has_org ) {
		$node = array(
			'@type'      => 'WebSite',
			'@id'        => self::website_id(),
			'url'        => home_url( '/' ),
			'name'       => get_bloginfo( 'name' ),
			'inLanguage' => get_bloginfo( 'language' ),
		);
		$tagline = get_bloginfo( 'description' );
		if ( $tagline ) {
			$node['description'] = $tagline;
		}
		if ( $has_org ) {
			$node['publisher'] = array( '@id' => self::organization_id() );
		}
		$node['potentialAction'] = array(
			'@type'       => 'SearchAction',
			'target'      => array(
				'@type'       => 'EntryPoint',
				'urlTemplate' => home_url( '/?s={search_term_string}' ),
			),
			'query-input' => 'required name=search_term_string',
		);
		return $node;
	}

	/**
	 * WebPage node tying the current page into the graph.
	 *
	 * @param bool       $has_org True when an Organization node is in the graph.
	 * @param array|null $refs    Resolved about/mentions refs for this URL, from
	 *                            TWTAEO_KG_Entities::refs_for_mapping(), or null.
	 */
	private static function webpage_node( $has_org, $refs = null ) {
		// Archives are spine-only, with one exception: a product category the
		// merchant has mapped to a Smart Collection. That archive is publishing a
		// CollectionPage with an ItemList inside it, and an ItemList with no page
		// node to hang off is an orphan — so the collection is what earns the
		// archive a WebPage, and nothing else does.
		$is_collection_archive = self::is_collection_archive();

		if ( ! ( is_singular() || is_front_page() || is_home() || $is_collection_archive ) ) {
			return null; // Other archives/search: spine only for now.
		}
		$url = self::current_url();

		// On multilingual sites the page's own language, not the site default —
		// a translated page claiming the default locale misdescribes itself to
		// every consumer. Site-wide locale remains the single-language answer.
		$in_language = ( is_singular() && class_exists( 'TWTAEO_Multilingual' ) )
			? TWTAEO_Multilingual::post_language( get_the_ID() )
			: get_bloginfo( 'language' );

		$node = array(
			'@type'      => 'WebPage',
			'@id'        => $url . '#webpage',
			'url'        => $url,
			'name'       => html_entity_decode( wp_get_document_title(), ENT_QUOTES, 'UTF-8' ),
			'isPartOf'   => array( '@id' => self::website_id() ),
			'inLanguage' => $in_language,
		);

		if ( is_front_page() || is_home() || $is_collection_archive ) {
			$node['@type'] = array( 'WebPage', 'CollectionPage' );
		}

		// A central mapping (features #2/#3) sets the page's primary subject and
		// the entities it mentions. Absent a mapping, the page defaults to being
		// about the Organization so the spine still declares a subject.
		$about    = ! empty( $refs['about'] ) ? $refs['about'] : array();
		$mentions = ! empty( $refs['mentions'] ) ? $refs['mentions'] : array();

		if ( ! empty( $about ) ) {
			$node['about'] = ( count( $about ) === 1 ) ? $about[0] : $about;
		} elseif ( $has_org ) {
			$node['about'] = array( '@id' => self::organization_id() );
		}

		if ( ! empty( $mentions ) ) {
			$node['mentions'] = $mentions;
		}

		if ( is_singular() ) {
			$post = get_post();
			if ( $post ) {
				$node['datePublished'] = get_post_time( 'c', true, $post );
				$node['dateModified']  = TWTAEO_Freshness_Check::modified_time( 'c', true, $post );

				// The page's featured image, described once, as SEO plugins do.
				$thumb = (int) get_post_thumbnail_id( $post );
				$src   = $thumb ? wp_get_attachment_image_src( $thumb, 'full' ) : false;
				if ( $src ) {
					$image = array(
						'@type'      => 'ImageObject',
						'@id'        => $url . '#primaryimage',
						'url'        => $src[0],
						'contentUrl' => $src[0],
						'width'      => (int) $src[1],
						'height'     => (int) $src[2],
					);
					$alt = trim( (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ) );
					if ( '' !== $alt ) {
						$image['caption'] = $alt;
					}
					$node['primaryImageOfPage'] = $image;
				}
			}
		}
		$node['potentialAction'] = array(
			array(
				'@type'  => 'ReadAction',
				'target' => array( $url ),
			),
		);
		return $node;
	}

	/**
	 * Whether this request is a product category archive the merchant has mapped
	 * to a Smart Collection.
	 *
	 * ⚠ This delegates to TWTAEO_Collection_Schema_Writer::current_collection()
	 * rather than re-deriving the answer, and that is not tidiness — it is a bug
	 * fix. Typing the WebPage `CollectionPage` here and emitting the ItemList over
	 * there are two halves of one claim, so they must be decided once. When they
	 * were decided separately, coming-soon mode (on by default for every new
	 * WooCommerce store) suppressed the ItemList while this still typed the page a
	 * CollectionPage — declaring a page that lists products over a holding screen
	 * that lists nothing.
	 *
	 * Reads the queried object rather than is_product_category(), because
	 * conditional tags are unreliable during head rendering in block themes.
	 *
	 * @return bool
	 */
	private static function is_collection_archive() {
		if ( ! class_exists( 'TWTAEO_Collection_Schema_Writer' ) ) {
			return false;
		}
		$queried = get_queried_object();
		if ( ! ( $queried instanceof WP_Term ) || 'product_cat' !== $queried->taxonomy ) {
			return false;
		}
		return (bool) TWTAEO_Collection_Schema_Writer::current_collection();
	}

	// ── Output ───────────────────────────────────────────────────────────────────

	public static function output() {
		if ( is_admin() ) {
			return;
		}
		// Only emit when this page folds (2+ blocks). Otherwise stay silent and let
		// the individual writers output their own blocks as they always have.
		if ( ! self::is_folding() ) {
			return;
		}
		// With Yoast or Rank Math active the graph goes out inside theirs
		// (merge_into_yoast / merge_into_rank_math), or from output_fallback()
		// if they print none on this page.
		if ( self::yoast_active() || self::rank_math_active() ) {
			return;
		}
		self::print_graph();
	}

	/** Echo the graph as one JSON-LD script. */
	private static function print_graph() {
		$graph = self::$graph;
		if ( empty( $graph['@graph'] ) ) {
			return;
		}
		echo "\n<!-- TWT AEO Knowledge Graph -->\n";
		echo '<script type="application/ld+json">' . "\n";
		// JSON-LD is HTML-inert via the JSON_HEX_* flags (see Company writer note).
		//
		// Deliberately NOT pretty-printed: this payload is machine-read, and the
		// indentation roughly doubles it — measured 59.3 KB pretty vs 28.7 KB
		// compact on a 12-variant product.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML-inert JSON-LD.
		echo wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		echo "\n</script>\n";
	}
}
