<?php
/**
 * AI Visibility — service pages: what a page sells, where, and what buyers ask.
 *
 * Pure, like TWTAEO_Visibility_Questions: no WordPress calls, so the same
 * title and places always give the same questions. The WordPress side
 * (which pages exist, what the owner chose) is in TWTAEO_Visibility_Inputs.
 *
 * Two kinds of page title need different grammar:
 *   a service  — "Drain Cleaning", "AEO for HVAC", "Dental Implants"
 *   a provider — "Personal Injury Lawyer", "Emergency Plumber", "Movers"
 * and a business that works in one place is asked about with that place in
 * the question, the way its customers ask.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Visibility_Services {

	/** Slug words that mark a page, or everything under it, as selling a service. */
	const SERVICE_WORDS = array( 'service', 'services', 'repair', 'repairs', 'installation', 'installations', 'maintenance', 'consulting' );

	/** What a service page's slug ends with, once its city is taken off: "roof-replacement-tampa-fl". */
	const ENDINGS = array(
		// Work done on a home, building or vehicle.
		'cleaning', 'cleanup', 'removal', 'replacement', 'restoration', 'remediation', 'mitigation', 'remodeling', 'remodel', 'renovation', 'renovations',
		'construction', 'roofing', 'plumbing', 'electrical', 'hvac', 'heating', 'cooling', 'painting', 'flooring', 'tiling', 'drywall', 'masonry', 'paving',
		'fencing', 'gutters', 'siding', 'insulation', 'waterproofing', 'landscaping', 'irrigation', 'lawn-care', 'trimming', 'excavation', 'demolition',
		'extermination', 'pest-control', 'inspection', 'inspections', 'towing', 'detailing', 'welding', 'moving', 'storage', 'hauling', 'security',
		'install', 'tune-up', 'alignment', 'refinishing', 'resurfacing',
		// Health, beauty and care.
		'dentistry', 'implants', 'whitening', 'orthodontics', 'braces', 'veneers', 'therapy', 'treatment', 'treatments', 'surgery', 'massage', 'facials',
		'grooming', 'boarding', 'waxing', 'counseling', 'chiropractic', 'rehabilitation', 'childcare', 'daycare', 'home-care', 'senior-care',
		// Professional.
		'accounting', 'bookkeeping', 'payroll', 'tax-preparation', 'law', 'litigation', 'defense', 'divorce', 'bankruptcy', 'immigration', 'probate',
		'estate-planning', 'notary', 'insurance', 'photography', 'videography', 'catering', 'tutoring', 'training', 'translation', 'printing', 'design',
		'staffing', 'engineering', 'machining', 'fabrication', 'calibration', 'rental', 'rentals',
	);

	/** Who does the work. A title ending in one of these names a provider. */
	const PROVIDERS = array(
		'lawyer', 'attorney', 'dentist', 'orthodontist', 'doctor', 'physician', 'surgeon', 'dermatologist', 'optometrist', 'chiropractor', 'therapist',
		'counselor', 'psychologist', 'veterinarian', 'vet', 'plumber', 'electrician', 'roofer', 'contractor', 'builder', 'remodeler', 'painter', 'carpenter',
		'handyman', 'mechanic', 'landscaper', 'arborist', 'exterminator', 'locksmith', 'mover', 'cleaner', 'inspector', 'installer', 'technician',
		'accountant', 'bookkeeper', 'cpa', 'notary', 'realtor', 'agent', 'broker', 'architect', 'engineer', 'designer', 'consultant', 'photographer',
		'videographer', 'caterer', 'planner', 'tutor', 'trainer', 'coach', 'stylist', 'barber', 'groomer', 'company', 'agency', 'firm', 'clinic',
		'salon', 'spa', 'shop', 'specialist', 'expert', 'provider',
	);

	/** Providers that mean nothing on their own. */
	const VAGUE_PROVIDERS = array( 'company', 'agency', 'firm', 'shop', 'agent', 'specialist', 'expert', 'provider', 'doctor', 'trainer' );

	/** Slug words that rule a page out whatever else it says ("terms-of-service"). */
	const NOT_SERVICE = array( 'terms', 'privacy', 'policy', 'policies', 'contact', 'about', 'cart', 'checkout', 'account', 'thanks', 'thank', 'careers', 'jobs', 'reviews', 'testimonials', 'gallery', 'faq', 'faqs', 'blog', 'industries', 'overview', 'pricing' );

	/** A page under (or called) one of these is about a place, not a service: /service-areas/brandon/. */
	const PLACE_WORDS = array( 'area', 'areas', 'location', 'locations', 'cities' );

	/** How an article's slug starts. */
	const ARTICLE_STARTS = array( 'how', 'why', 'what', 'when', 'which', 'is', 'are', 'do', 'does', 'can', 'should', 'best', 'top', 'guide', 'tips' );

	/** A longer slug is an article's headline, not a service's name. */
	const SLUG_MAX_WORDS = 6;

	private function __construct() {}

	/* ─────────────────────────── finding them ─────────────────────── */

	/**
	 * Does this path belong to a service page?
	 *
	 * @param string[] $slugs  Path, top page first.
	 * @param string[] $places Places the business names: [ "Tampa, FL", "Brandon" ].
	 * @return bool
	 */
	public static function is_service_path( array $slugs, array $places = array() ) {
		if ( self::is_ruled_out( $slugs ) ) {
			return false;
		}
		$own   = strtolower( (string) end( $slugs ) );
		$words = explode( '-', $own );
		foreach ( $slugs as $slug ) {
			$w = explode( '-', strtolower( (string) $slug ) );
			if ( count( $w ) <= self::SLUG_MAX_WORDS && array_intersect( $w, self::SERVICE_WORDS ) ) {
				return true;
			}
		}
		if ( count( $words ) > self::SLUG_MAX_WORDS ) {
			return false;
		}
		$bare = self::slug_without_place( $own, $places );
		foreach ( self::ENDINGS as $end ) {
			if ( $bare === $end || substr( $bare, -strlen( $end ) - 1 ) === '-' . $end ) {
				return true;
			}
		}
		// "/shop/" and "/company/" say nothing about what is sold; "/body-shop/" does.
		$last = explode( '-', $bare );
		if ( 1 === count( $last ) && in_array( rtrim( $bare, 's' ), self::VAGUE_PROVIDERS, true ) ) {
			return false;
		}
		return '' !== self::provider_number( (string) end( $last ) );
	}

	/** Is this page plainly something else: a utility page, an article, or a page about a place? */
	private static function is_ruled_out( array $slugs ) {
		$words = explode( '-', strtolower( (string) end( $slugs ) ) );
		if ( array_intersect( $words, self::NOT_SERVICE ) || in_array( $words[0], self::ARTICLE_STARTS, true ) ) {
			return true;
		}
		foreach ( $slugs as $slug ) {
			if ( array_intersect( explode( '-', strtolower( (string) $slug ) ), self::PLACE_WORDS ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Saved Service schema says a page sells something, but bulk schema tools
	 * also put it on articles and company pages, so those are still left out.
	 */
	public static function schema_counts( array $slugs ) {
		return ! self::is_ruled_out( $slugs ) && count( explode( '-', (string) end( $slugs ) ) ) <= self::SLUG_MAX_WORDS;
	}

	/** "roof-replacement-tampa-fl" → "roof-replacement". */
	private static function slug_without_place( $slug, array $places ) {
		foreach ( self::longest_first( $places ) as $place ) {
			$parts = self::place_parts( $place );
			$city  = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $parts['city'] ) ), '-' );
			if ( '' === $city ) {
				continue;
			}
			$next = preg_replace( '/(?:-in|-near)?-' . $city . '(?:-[a-z]{2})?$/', '', $slug );
			$next = preg_replace( '/^' . $city . '-/', '', (string) $next );
			if ( $next !== $slug && '' !== $next ) {
				return $next;
			}
		}
		return $slug;
	}

	/* ─────────────────────────── naming them ──────────────────────── */

	/**
	 * What a page sells and where, from its title.
	 *
	 * Drops the tagline ("HVAC SEO: Get Named When…" is "HVAC SEO") and takes
	 * the place out ("AC Repair in Brandon, FL", "Tampa Drain Cleaning").
	 * "AEO + Shopify" under /aeo-services/ is AEO for Shopify: the half that
	 * repeats the parent page is the service, the other half is who it is for.
	 *
	 * @param string   $title       Page title, plain text.
	 * @param string   $parent_slug The parent page's slug, '' for none.
	 * @param string[] $places      Places the business names.
	 * @param string   $site        The business's own name: a page called that is about the business.
	 * @return array [ label, place ], either may be ''.
	 */
	public static function name( $title, $parent_slug = '', array $places = array(), $site = '' ) {
		$t     = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) ) );
		$place = '';
		$parts = preg_split( '/\s*\|\s*|:\s+|\s+[–—-]\s+/u', $t );
		if ( is_array( $parts ) && count( $parts ) > 1 && '' !== trim( $parts[0] ) ) {
			$t = trim( $parts[0] );
			// "AC Repair | Brandon, FL": the tail is the place, not a tagline.
			$place = self::as_place( trim( $parts[1] ), $places );
		}
		// Before the place comes off: "Tampa Web Technologies" is a name, not web technologies in Tampa.
		if ( self::is_business_name( $t, $site ) ) {
			return array( 'label' => '', 'place' => '' );
		}
		$split = self::split_place( $t, $places );
		$t     = $split['rest'];
		$place = '' !== $split['place'] ? $split['place'] : $place;

		if ( preg_match( '/^(.+?)\s+\+\s+(.+)$/u', $t, $m ) ) {
			$topic = self::norm( preg_replace( '/\b(?:services?|solutions?)\b/i', ' ', str_replace( '-', ' ', (string) $parent_slug ) ) );
			if ( '' !== $topic && self::norm( $m[1] ) === $topic ) {
				$t = $m[1] . ' for ' . $m[2];
			} elseif ( '' !== $topic && self::norm( $m[2] ) === $topic ) {
				$t = $m[2] . ' for ' . $m[1];
			} else {
				$t = $m[1] . ' and ' . $m[2];
			}
		}
		$t = rtrim( trim( preg_replace( '/^(?:our|the)\s+/i', '', $t ) ), " \t?!.,:;" );
		if ( in_array( self::norm( $t ), array( '', 'service', 'services', 'all services', 'solutions', 'what we do', 'service area', 'service areas', 'areas we serve', 'locations', 'industries', 'industries we serve', 'who we serve', 'pricing', 'company overview' ), true ) ) {
			$t = '';
		}
		return array( 'label' => $t, 'place' => $place );
	}

	/** The business's own name, alone or with "Company Overview" and the like after it. */
	private static function is_business_name( $title, $site ) {
		$site = trim( preg_replace( '/\b(?:inc|llc|ltd|corp|co|pllc|pa|company)$/', '', self::norm( $site ) ) );
		if ( '' === $site ) {
			return false;
		}
		return (bool) preg_match( '/^(?:about )?' . preg_quote( $site, '/' ) . '(?: (?:inc|llc|ltd|corp|co|pllc|pa|company|overview|about|us|team|history|profile|home|homepage))*$/', self::norm( $title ) );
	}

	/** The text as a place ("Brandon, FL", or one the business names), else ''. */
	private static function as_place( $text, array $places ) {
		$split = self::split_place( $text, $places );
		if ( '' === $split['rest'] ) {
			return $split['place'];
		}
		return preg_match( '/^\p{Lu}[\p{L}. \'-]+,\s*[A-Z]{2}$/u', $text ) ? $text : '';
	}

	/** Take a place off either end of a title. */
	private static function split_place( $t, array $places ) {
		if ( preg_match( '/^(.+?)\s+(?:in|near|around|serving)\s+(\p{Lu}[\p{L}. \'-]+,\s*[A-Z]{2})$/u', $t, $m ) ) {
			return array( 'rest' => $m[1], 'place' => $m[2] );
		}
		foreach ( self::longest_first( $places ) as $place ) {
			$p    = self::place_parts( $place );
			$city = preg_quote( $p['city'], '/' );
			$st   = '' !== $p['state'] ? '(?:,?\s+' . preg_quote( $p['state'], '/' ) . ')?' : '';
			if ( '' === $city ) {
				continue;
			}
			if ( preg_match( '/^' . $city . $st . '$/iu', $t ) ) {
				return array( 'rest' => '', 'place' => $place );
			}
			if ( preg_match( '/^(.+?)(?:\s+(?:in|near|around|serving)|,)?\s+' . $city . '(?:,?\s+(?-i:[A-Z]{2})|' . ( '' !== $st ? $st : '' ) . ')?$/iu', $t, $m ) ) {
				return array( 'rest' => $m[1], 'place' => $place );
			}
			if ( preg_match( '/^' . $city . $st . '\s+(.+)$/iu', $t, $m ) ) {
				return array( 'rest' => $m[1], 'place' => $place );
			}
		}
		return array( 'rest' => $t, 'place' => '' );
	}

	private static function place_parts( $place ) {
		$bits = array_map( 'trim', explode( ',', (string) $place, 2 ) );
		return array( 'city' => $bits[0], 'state' => isset( $bits[1] ) ? $bits[1] : '' );
	}

	/** "Tampa Bay" has to be tried before "Tampa". */
	private static function longest_first( array $places ) {
		$places = array_values( array_filter( array_map( 'strval', $places ), 'strlen' ) );
		usort(
			$places,
			static function ( $a, $b ) {
				return strlen( self::place_parts( $b )['city'] ) - strlen( self::place_parts( $a )['city'] );
			}
		);
		return $places;
	}

	/* ─────────────────────────── the questions ────────────────────── */

	/**
	 * What a buyer asks, most telling first, as [ family, text, truth? ].
	 *
	 * The family is the slot, not the wording, so a question keeps its id when
	 * a page is renamed. With a place, "near me" and reviews move up, because
	 * that is how people look for a local business.
	 *
	 * @param string $site  Site name.
	 * @param string $label The service or provider.
	 * @param string $place "Tampa, FL", '' for a business that sells everywhere.
	 * @return array Draft[]
	 */
	public static function drafts( $site, $label, $place = '' ) {
		$in    = '' !== $place ? " in {$place}" : '';
		$who   = self::provider_number( $label );
		$texts = '' !== $who ? self::provider_texts( $site, $label, $in, 'many' === $who ) : self::service_texts( $site, $label, $in );
		$order = '' !== $place
			? array( 'svc_best', 'svc_who', 'svc_local', 'svc_cost', 'svc_site', 'svc_reviews', 'svc_choose', 'svc_includes', 'svc_time', 'svc_signs' )
			: array( 'svc_best', 'svc_who', 'svc_cost', 'svc_choose', 'svc_site', 'svc_local', 'svc_includes', 'svc_worth', 'svc_time', 'svc_signs' );
		$out   = array();
		foreach ( $order as $family ) {
			$draft = array( 'family' => $family, 'text' => $texts[ $family ] );
			// Only "does {site} offer it" has an answer the owner has told us.
			if ( 'svc_site' === $family && '' === $who ) {
				$draft['truth'] = array( 'kind' => 'availability', 'statement' => "Yes — {$site} offers {$label}{$in}" );
			}
			$out[] = $draft;
		}
		return $out;
	}

	private static function service_texts( $site, $x, $in ) {
		$many = self::is_plural( $x );
		$does = $many ? 'do' : 'does';
		$is   = $many ? 'Are' : 'Is';
		return array(
			'svc_best'     => "Who is the best choice for {$x}{$in}?",
			'svc_who'      => "Who offers {$x}{$in}?",
			'svc_local'    => "Who offers {$x} near me?",
			'svc_cost'     => "How much {$does} {$x} cost{$in}?",
			'svc_site'     => "Does {$site} offer {$x}{$in}?",
			'svc_reviews'  => "Who has the best reviews for {$x}{$in}?",
			'svc_choose'   => "What should I ask before paying for {$x}?",
			'svc_includes' => "What {$does} {$x} include?",
			'svc_worth'    => "{$is} {$x} worth paying for?",
			'svc_time'     => "How long {$does} {$x} take?",
			'svc_signs'    => "How can I tell who is good at {$x}?",
		);
	}

	private static function provider_texts( $site, $x, $in, $many ) {
		$a    = $many ? $x : self::article( $x ) . ' ' . $x;
		$does = $many ? 'do' : 'does';
		return array(
			'svc_best'     => $many ? "Who are the best {$x}{$in}?" : "Who is the best {$x}{$in}?",
			'svc_who'      => "Can you recommend {$a}{$in}?",
			'svc_local'    => "Where can I find {$a} near me?",
			'svc_cost'     => "How much {$does} {$a} cost{$in}?",
			'svc_site'     => "Is {$site} a good choice if I need {$a}{$in}?",
			'svc_reviews'  => $many ? "Which {$x} have the best reviews{$in}?" : "Which {$x} has the best reviews{$in}?",
			'svc_choose'   => "What should I ask before hiring {$a}?",
			'svc_includes' => "What {$does} {$a} do?",
			'svc_worth'    => $many ? "Are {$x} worth paying for?" : "Is {$a} worth paying for?",
			'svc_time'     => "When should I call {$a}?",
			'svc_signs'    => $many ? "How can I tell if {$x} are any good?" : "How can I tell if {$a} is any good?",
		);
	}

	/** '' for a service; 'one' or 'many' when the label names who does the work. */
	public static function provider_number( $label ) {
		$w = explode( ' ', self::norm( self::head( $label ) ) );
		$w = (string) end( $w );
		if ( in_array( $w, self::PROVIDERS, true ) ) {
			return 'one';
		}
		foreach ( array( '/ies$/' => 'y', '/men$/' => 'man', '/s$/' => '' ) as $from => $to ) {
			if ( preg_match( $from, $w ) && in_array( preg_replace( $from, $to, $w ), self::PROVIDERS, true ) ) {
				return 'many';
			}
		}
		return '';
	}

	/** "Dental Implants" cost; "Orthodontics" costs. */
	private static function is_plural( $label ) {
		$w = explode( ' ', self::norm( self::head( $label ) ) );
		$w = (string) end( $w );
		return (bool) preg_match( '/[a-z]{2}s$/', $w ) && ! preg_match( '/(?:ss|ics|is|us)$/', $w );
	}

	/** The part that decides the grammar: "AEO" in "AEO for Online Stores". */
	private static function head( $label ) {
		$parts = preg_split( '/\s+(?:for|with|of|to|by|in)\s+/i', (string) $label, 2 );
		return is_array( $parts ) ? $parts[0] : (string) $label;
	}

	/** "an HVAC Contractor", "a Roofer", "an SEO Agency". */
	private static function article( $label ) {
		$first = (string) strtok( (string) $label, ' ' );
		if ( strlen( $first ) > 1 && preg_match( '/^[A-Z]+$/', $first ) ) {
			return preg_match( '/^[AEFHILMNORSX]/', $first ) ? 'an' : 'a';
		}
		return preg_match( '/^[aeiou]/i', $first ) && ! preg_match( '/^(?:uni|use|eu|one)/i', $first ) ? 'an' : 'a';
	}

	/** Lowercase, non-alphanumerics to single spaces, trimmed. */
	private static function norm( $s ) {
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( (string) $s ) ) );
	}
}
