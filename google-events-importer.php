<?php
/**
 * Plugin Name:       Google Events Importer
 * Description:       Imports upcoming events from Google's event listings (via SerpApi) by keywords and countries into The Events Calendar or ListingPro events — automatic schedule, duplicate and topic filters, local time zones, venues, auto-publish and auto-remove after the event.
 * Version:           1.4.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            ravxvx
 * License:           GPL-2.0-or-later
 * Text Domain:       google-events-importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const EIG_OPT  = 'eig_settings';
const EIG_LOG  = 'eig_log';
const EIG_HOOK = 'eig_cron';

function eig_defaults() {
	return array(
		'key'      => '',
		'keywords' => "yoga\nmeditation",
		'country'  => 'Ireland',
		'cities'   => '',
		'status'   => 'draft',
		'autodel'  => 1,
		'limit'    => 100,
		'filter'   => 1,
		'words'    => '',
		'image'    => '',
		'target'   => 'auto',
		'covers'   => 1,
		'lp_listing' => 0,
		'freq'     => 'off',
		'max_new'  => 20,
		'cat'      => 0,
		'online'   => 0,
		'images'   => 0,
	);
}

function eig_get() {
	$o = get_option( EIG_OPT, array() );
	return wp_parse_args( is_array( $o ) ? $o : array(), eig_defaults() );
}

/** Which events system to write to: The Events Calendar ('tec') or ListingPro events ('listingpro'). */
function eig_target() {
	$o   = eig_get();
	$tec = function_exists( 'tribe_create_event' );
	$lp  = post_type_exists( 'events' );
	if ( 'listingpro' === ( $o['target'] ?? 'auto' ) && post_type_exists( 'events' ) ) {
		return 'listingpro';
	}
	if ( 'tec' === ( $o['target'] ?? 'auto' ) && $tec ) {
		return 'tec';
	}
	return $tec ? 'tec' : ( $lp ? 'listingpro' : '' );
}

function eig_post_type() {
	return 'listingpro' === eig_target() ? 'events' : 'tribe_events';
}

function eig_admin_base() {
	// The Events Calendar has a standard Events menu; ListingPro/EventPro build their own menus, so use Tools there.
	return 'tec' === eig_target() ? 'edit.php?post_type=tribe_events' : 'tools.php';
}

function eig_admin_url( $args = '' ) {
	$base = eig_admin_base();
	return admin_url( $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . 'page=eig-import' . ( $args ? '&' . $args : '' ) );
}

function eig_lines( $text ) {
	return array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', (string) $text ) ) ) ) );
}

/** All "keyword in place" queries for one run. */
function eig_queries( $o ) {
	$countries = eig_lines( $o['country'] );
	$places    = eig_lines( $o['cities'] );
	$places    = $places ? array_map( function ( $c ) use ( $countries ) {
		return 1 === count( $countries ) && false === strpos( $c, ',' ) ? $c . ', ' . $countries[0] : $c;
	}, $places ) : ( $countries ? $countries : array( '' ) );
	$q = array();
	foreach ( eig_lines( $o['keywords'] ) as $kw ) {
		foreach ( $places as $p ) {
			// "United States (online only)" → search "online <keyword>" there and keep online events only.
			$ol = (bool) preg_match( '/\(\s*online( only)?\s*\)/i', $p );
			$p  = trim( preg_replace( '/\(\s*online( only)?\s*\)/i', '', $p ) );
			$q[] = array( 'kw' => $kw, 'q' => ( $ol ? 'online ' . $kw : $kw ) . ( $p ? ' in ' . $p : '' ), 'place' => $p, 'online_only' => $ol );
		}
	}
	return $q;
}

function eig_runs_per_month( $freq ) {
	return array( 'daily' => 30, 'twicedaily' => 60, 'weekly' => 4, 'eig_3days' => 10 )[ $freq ] ?? 0;
}

add_filter( 'cron_schedules', function ( $s ) {
	$s['eig_3days'] = array( 'interval' => 3 * DAY_IN_SECONDS, 'display' => 'Every 3 days' );
	return $s;
} );

/** Searches used this calendar month (counted by the plugin, including tests). */
function eig_used() {
	$u = get_option( 'eig_used', array() );
	return ( $u['month'] ?? '' ) === gmdate( 'Y-m' ) ? (int) $u['n'] : 0;
}
function eig_count( $n ) {
	update_option( 'eig_used', array( 'month' => gmdate( 'Y-m' ), 'n' => eig_used() + (int) $n ), false );
}

/* ---------- schedule ---------- */

function eig_reschedule( $freq ) {
	wp_clear_scheduled_hook( EIG_HOOK );
	if ( in_array( $freq, array( 'daily', 'twicedaily', 'weekly', 'eig_3days' ), true ) ) {
		wp_schedule_event( time() + ( in_array( $freq, array( 'weekly', 'eig_3days' ), true ) ? DAY_IN_SECONDS : HOUR_IN_SECONDS ), $freq, EIG_HOOK );
	}
}
add_action( 'eig_run_once', function () {
	eig_run( false );
} );

add_action( EIG_HOOK, function () {
	eig_run( false );
} );

/* ---------- SerpApi ---------- */

function eig_search( $key, $q, $place, &$debug = null ) {
	return eig_search_once( $key, $q, $place, $debug );
}

function eig_search_once( $key, $q, $place, &$debug = null ) {
	$args = array( 'engine' => 'google_events', 'q' => $q, 'api_key' => $key, 'output' => 'json' );
	if ( $place ) {
		$args['location'] = $place;
	}
	$r = wp_remote_get( add_query_arg( array_map( 'rawurlencode', $args ), 'https://serpapi.com/search.json' ), array( 'timeout' => 45 ) );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$body = json_decode( wp_remote_retrieve_body( $r ), true );
	if ( ! is_array( $body ) ) {
		return new WP_Error( 'bad', 'SerpApi returned HTTP ' . wp_remote_retrieve_response_code( $r ) );
	}
	$debug[] = ( $place ? 'location=' . $place : 'no location' ) . ' → ' . ( ! empty( $body['error'] ) ? $body['error'] : count( (array) ( $body['events_results'] ?? array() ) ) . ' results' )
		. ( ! empty( $body['search_metadata']['google_events_url'] ) ? ' · ' . $body['search_metadata']['google_events_url'] : '' );
	if ( ! empty( $body['error'] ) ) {
		// "Google hasn't returned any results" is not a failure, just an empty search.
		return false !== stripos( $body['error'], "hasn't returned any results" ) ? array() : new WP_Error( 'api', $body['error'] );
	}
	return isset( $body['events_results'] ) && is_array( $body['events_results'] ) ? $body['events_results'] : array();
}

/* ---------- date parsing ---------- */

/** Parse Google's "when" text into start/end timestamps (site time). Returns null if no date. */
function eig_parse_when( $when, $start_date = '' ) {
	$when = str_replace( array( "\u{2013}", "\u{2014}", "\u{202f}", "\u{a0}" ), array( '-', '-', ' ', ' ' ), (string) $when );
	$mon  = '(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\.?';
	if ( ! preg_match_all( '/' . $mon . '\s+(\d{1,2})(?:,?\s+(\d{4}))?/i', $when, $dm, PREG_SET_ORDER ) ) {
		if ( ! preg_match_all( '/' . $mon . '\s+(\d{1,2})/i', (string) $start_date, $dm, PREG_SET_ORDER ) ) {
			return null;
		}
	}
	$tz    = wp_timezone();
	$now   = new DateTimeImmutable( 'now', $tz );
	$mk    = function ( $m ) use ( $tz, $now ) {
		$y = ! empty( $m[3] ) ? (int) $m[3] : (int) $now->format( 'Y' );
		$d = DateTimeImmutable::createFromFormat( '!M j Y', substr( ucfirst( strtolower( $m[1] ) ), 0, 3 ) . ' ' . (int) $m[2] . ' ' . $y, $tz );
		if ( $d && empty( $m[3] ) && $d < $now->modify( '-45 days' ) ) {
			$d = $d->modify( '+1 year' ); // "Jan 10" seen in December means next year.
		}
		return $d;
	};
	$sd = $mk( $dm[0] );
	if ( ! $sd ) {
		return null;
	}
	$ed = isset( $dm[1] ) ? $mk( $dm[1] ) : $sd;
	if ( ! $ed || $ed < $sd ) {
		$ed = $sd;
	}
	// Times: "7 - 9 PM", "10:00 AM - 1:30 PM", "8:30 PM".
	preg_match_all( '/\b(\d{1,2})(?::(\d{2}))?\s*(am|pm)?\b(?=\s*(?:-|am|pm|$|[A-Z]{2,4}\b|,))/i', preg_replace( '/' . $mon . '\s+\d{1,2}(,?\s+\d{4})?/i', ' ', $when ), $tm, PREG_SET_ORDER );
	$times = array();
	foreach ( $tm as $t ) {
		if ( (int) $t[1] > 23 || ( empty( $t[3] ) && empty( $t[2] ) ) && ! preg_match( '/\d\s*-\s*\d/', $when ) ) {
			continue;
		}
		$times[] = array( (int) $t[1], isset( $t[2] ) && '' !== $t[2] ? (int) $t[2] : 0, strtolower( $t[3] ?? '' ) );
	}
	$times = array_slice( $times, 0, 2 );
	if ( isset( $times[1] ) && ! $times[0][2] ) {
		$times[0][2] = $times[1][2];
	}
	$h24 = function ( $t ) {
		$h = $t[0];
		if ( 'pm' === $t[2] && $h < 12 ) {
			$h += 12;
		} elseif ( 'am' === $t[2] && 12 === $h ) {
			$h = 0;
		}
		return array( $h, $t[1] );
	};
	if ( ! $times || ! array_filter( $times, function ( $t ) {
		return '' !== $t[2] || $t[1];
	} ) ) {
		return array( 'start' => $sd, 'end' => $ed, 'allday' => true );
	}
	list( $h, $m ) = $h24( $times[0] );
	$start         = $sd->setTime( $h, $m );
	if ( isset( $times[1] ) ) {
		list( $h, $m ) = $h24( $times[1] );
		$end           = $ed->setTime( $h, $m );
		if ( $end <= $start ) {
			$end = $start->modify( '+2 hours' );
		}
	} else {
		$end = $ed > $sd ? $ed->setTime( 17, 0 ) : $start->modify( '+2 hours' );
	}
	return array( 'start' => $start, 'end' => $end, 'allday' => false );
}

/* ---------- time zones ---------- */

/** Best-guess IANA time zone for an event from the searched place and its address. */
function eig_tz( $place, $addr ) {
	$t = ' ' . $addr . ' ' . $place . ' ';
	$us = array(
		'America/Los_Angeles' => array( 'CA', 'WA', 'OR', 'NV' ),
		'America/Denver'      => array( 'CO', 'UT', 'NM', 'MT', 'WY', 'ID' ),
		'America/Phoenix'     => array( 'AZ' ),
		'America/Chicago'     => array( 'TX', 'IL', 'MN', 'WI', 'MO', 'IA', 'LA', 'OK', 'KS', 'NE', 'AL', 'MS', 'AR', 'TN', 'SD', 'ND' ),
		'America/Anchorage'   => array( 'AK' ),
		'Pacific/Honolulu'    => array( 'HI' ),
	);
	if ( preg_match( '/,\s*([A-Z]{2})(?:\s+\d{5})?\s*(?:,|$|\s)/', $addr, $m ) ) {
		foreach ( $us as $tz => $states ) {
			if ( in_array( $m[1], $states, true ) ) {
				return $tz;
			}
		}
		if ( preg_match( '/united states|usa/i', $place ) ) {
			return 'America/New_York';
		}
	}
	$map = array(
		'united kingdom|england|scotland|wales|london|northern ireland|belfast' => 'Europe/London',
		'ireland|dublin|cork|galway|limerick'                                    => 'Europe/Dublin',
		'united states|usa'                                                      => 'America/New_York',
		'canada'                                                                 => 'America/Toronto',
		'australia'                                                              => 'Australia/Sydney',
		'new zealand'                                                            => 'Pacific/Auckland',
		'poland'                                                                 => 'Europe/Warsaw',
		'germany'                                                                => 'Europe/Berlin',
		'netherlands'                                                            => 'Europe/Amsterdam',
		'spain'                                                                  => 'Europe/Madrid',
		'portugal'                                                               => 'Europe/Lisbon',
		'france'                                                                 => 'Europe/Paris',
		'italy'                                                                  => 'Europe/Rome',
		'sweden'                                                                 => 'Europe/Stockholm',
		'denmark'                                                                => 'Europe/Copenhagen',
		'norway'                                                                 => 'Europe/Oslo',
	);
	foreach ( $map as $re => $tz ) {
		if ( preg_match( '/' . $re . '/i', $t ) ) {
			return $tz;
		}
	}
	return wp_timezone_string();
}

/* ---------- import ---------- */

/** Words an imported event's title must contain (keywords + extra words), or null when the filter is off. */
function eig_topic_words( $o ) {
	if ( empty( $o['filter'] ) ) {
		return null;
	}
	$words = array();
	foreach ( array_merge( eig_lines( $o['keywords'] ), eig_lines( $o['words'] ) ) as $k ) {
		$words[] = strtolower( preg_replace( '/s$/', '', trim( $k ) ) );
	}
	return array_unique( array_filter( $words ) );
}

function eig_relevant( $text, $words ) {
	$text = strtolower( $text );
	foreach ( $words as $w ) {
		if ( strlen( $w ) > 2 && false !== strpos( $text, $w ) ) {
			return true;
		}
	}
	return false;
}

/** Reuse or create a The Events Calendar venue for an imported event. */
function eig_venue( $online, $e, $address ) {
	if ( ! function_exists( 'tribe_create_venue' ) ) {
		return 0;
	}
	$address = array_values( array_filter( array_map( 'trim', $address ) ) );
	$name    = $online ? 'Online' : ( ! empty( $e['venue']['name'] ) ? $e['venue']['name'] : ( $address[0] ?? '' ) );
	$name    = trim( wp_strip_all_tags( (string) $name ) );
	if ( '' === $name ) {
		return 0;
	}
	global $wpdb;
	$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'tribe_venue' AND post_status = 'publish' AND post_title = %s LIMIT 1", $name ) );
	if ( $found ) {
		return $found;
	}
	$line    = $address[0] ?? '';
	$rest    = isset( $address[1] ) ? array_map( 'trim', explode( ',', $address[1] ) ) : array();
	$country = count( $rest ) > 1 ? array_pop( $rest ) : '';
	$id      = tribe_create_venue( array(
		'Venue'   => $name,
		'Address' => $online ? '' : ( 0 === strpos( $line, $name ) ? trim( substr( $line, strlen( $name ) ), ' ,' ) : $line ),
		'City'    => $online ? '' : implode( ', ', $rest ),
		'Country' => $online ? '' : $country,
		'ShowMap' => $online ? 'false' : 'true',
		'post_status' => 'publish',
	) );
	return is_wp_error( $id ) ? 0 : (int) $id;
}

function eig_key( $title, $date ) {
	return md5( strtolower( preg_replace( '/[^a-z0-9]+/i', '', $title ) ) . '|' . $date );
}

function eig_exists( $key, $title, $date ) {
	$q = get_posts( array( 'post_type' => eig_post_type(), 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => 1, 'meta_key' => '_eig_import_key', 'meta_value' => $key ) );
	if ( $q ) {
		return true;
	}
	if ( 'listingpro' === eig_target() ) {
		$same = get_posts( array( 'post_type' => 'events', 'post_status' => array( 'publish', 'draft', 'pending', 'future' ), 'fields' => 'ids', 'posts_per_page' => 1, 'title' => $title, 'meta_key' => 'event-date', 'meta_value' => (string) strtotime( $date . ' 00:00:00 UTC' ) ) );
		return (bool) $same;
	}
	// Same title on the same day from any source (member-submitted, manual, Eventbrite…).
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare(
		"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_EventStartDate'
		 WHERE p.post_type = 'tribe_events' AND p.post_status NOT IN ('trash','auto-draft') AND p.post_title = %s AND m.meta_value LIKE %s LIMIT 1",
		$title,
		$wpdb->esc_like( $date ) . '%'
	) );
}

function eig_category( $kw, $title, $default ) {
	if ( ! taxonomy_exists( 'tribe_events_cat' ) ) {
		return 0;
	}
	$hay   = strtolower( $kw . ' ' . $title );
	$best  = 0;
	$blen  = 0;
	$terms = get_terms( array( 'taxonomy' => 'tribe_events_cat', 'hide_empty' => false ) );
	foreach ( is_array( $terms ) ? $terms : array() as $t ) {
		foreach ( array_filter( array_map( 'trim', preg_split( '/[&,\/]| and /i', strtolower( $t->name ) ) ) ) as $w ) {
			$stem = rtrim( $w, 's' );
			if ( strlen( $stem ) > 3 && false !== strpos( $hay, $stem ) && strlen( $stem ) > $blen ) {
				$best = $t->term_id;
				$blen = strlen( $stem );
			}
		}
	}
	return $best ? $best : (int) $default;
}

function eig_summary( $e, $when, $where, $kw ) {
	$type  = ! empty( $e['type'] ) ? $e['type'] : '';
	$date  = $when['start']->format( 'l j F Y' ) . ( $when['allday'] ? '' : ', ' . $when['start']->format( 'g:i a' ) );
	if ( ! $when['allday'] && ! empty( $when['end'] ) && $when['end'] > $when['start'] ) {
		$date .= $when['end']->format( 'Ymd' ) === $when['start']->format( 'Ymd' ) ? ' – ' . $when['end']->format( 'g:i a' ) : ' – ' . $when['end']->format( 'l j F Y, g:i a' );
	}
	$venue = ! empty( $e['venue']['name'] ) ? $e['venue']['name'] : $where;
	$p1    = sprintf(
		'<strong>%s</strong> is %s%s on %s.',
		esc_html( $e['title'] ),
		$type ? 'a ' . esc_html( strtolower( $type ) ) : 'a ' . esc_html( $kw ) . ' event',
		$venue ? ' at ' . esc_html( $venue ) : '',
		esc_html( $date )
	);
	$out = '<p>' . $p1 . '</p>';

	// The organiser's own description, as Google shows it.
	$desc = trim( html_entity_decode( wp_strip_all_tags( (string) ( $e['description'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) );
	$desc = preg_replace( '/\s*(\.\.\.|…)$/u', '…', $desc );
	if ( mb_strlen( $desc ) >= 40 && false === stripos( $desc, $e['title'] . ' is a' ) ) {
		$out .= '<p><strong>About this event:</strong> ' . esc_html( $desc ) . '</p>';
	}

	// Where: the full address Google gives (venue, street, town).
	$addr = array_filter( array_map( 'trim', (array) ( $e['address'] ?? array() ) ) );
	if ( $addr ) {
		$out .= '<p><strong>Where:</strong> ' . esc_html( implode( ', ', array_unique( $addr ) ) ) . '</p>';
	}

	// Tickets and information: the organiser's or ticket sites, not a Google search.
	$srcs = array();
	foreach ( (array) ( $e['ticket_info'] ?? array() ) as $t ) {
		if ( ! empty( $t['source'] ) && ! empty( $t['link'] ) && false === strpos( $t['link'], 'google.' ) ) {
			$srcs[ $t['source'] ] = $t['source'];
		}
	}
	if ( ! empty( $e['price'] ) ) {
		$out .= '<p><strong>Price:</strong> ' . esc_html( $e['price'] ) . '</p>';
	}
	if ( $srcs ) {
		$out .= '<p><strong>Tickets and details:</strong> ' . esc_html( implode( ', ', array_slice( $srcs, 0, 4 ) ) ) . ' (use the Book / more info button).</p>';
	}

	// What to expect: a short, general note about this kind of event.
	$topic = eig_topic_text( strtolower( $type . ' ' . $e['title'] . ' ' . $kw ) );
	if ( $topic ) {
		$out .= '<p><strong>What to expect:</strong> ' . esc_html( $topic ) . '</p>';
	}

	$p2      = 'The event is run by an independent organiser. Use the <em>Book / more info</em> button to see the full programme, price and booking on the organiser\'s own page — and check the details there before you travel.';
	$contact = get_page_by_path( 'contact' ) ? home_url( '/contact/' ) : 'mailto:' . get_option( 'admin_email' );
	$p3      = 'Are you the organiser? <a href="' . esc_url( $contact ) . '">Contact us</a> to update or remove this listing.';
	return $out . '<p>' . $p2 . '</p><p>' . $p3 . '</p>';
}

/** A short, neutral description of the kind of event, chosen from the type, title and search keyword. */
function eig_topic_text( $text ) {
	$topics = array(
		'/sound bath|sound healing|sound journey|gong|singing bowl|harp|crystal bowl|sonic/' => 'Sound baths and sound journeys are usually done lying down or seated, eyes closed, while the facilitator plays instruments such as gongs, singing bowls or harp. Many people find the sound helps the body relax and the mind settle. Bring something comfortable to lie on, a blanket and a pillow unless the organiser provides them, and wear warm, loose clothing.',
		'/breathwork|breath work|holotropic|pranayama/' => 'A breathwork session guides you through breathing patterns, often with music, followed by a period of rest. People come for relaxation, stress relief and emotional release. Sessions suit most people, but anyone who is pregnant or has heart, blood pressure or mental health conditions should check with the organiser first.',
		'/reiki|energy healing|pranic|healing circle|healing share/' => 'Reiki and energy healing sessions are gentle and hands-off or light-touch: you rest fully clothed while the practitioner works with the body\'s energy. Group events often include a short talk, a meditation and time for questions. No experience is needed.',
		'/retreat/' => 'A retreat gives you time away from daily routine, usually combining practices such as yoga, meditation or walks in nature with rest, good food and quiet time. Check with the organiser what is included — accommodation, meals, what to bring — and the level of experience expected.',
		'/yoga|vinyasa|hatha|yin\b|kundalini|asana/' => 'Yoga classes combine movement, breathing and relaxation, and most are open to beginners unless stated otherwise. Wear comfortable clothing and bring a mat and water if you have them; tell the teacher about any injuries before the class starts.',
		'/tai chi|qigong|qi gong/' => 'Tai chi and qigong use slow, flowing movements with relaxed breathing. They are gentle on the joints and suitable for most ages and fitness levels. Wear loose clothing and flat, comfortable shoes.',
		'/meditation|mindful|mindfulness|buddhist|dharma|heartfulness/' => 'Meditation and mindfulness sessions usually include guided practice, some silent sitting and often a short talk. You can sit on a chair or a cushion, and no previous experience is needed. Arrive a few minutes early so the session can start quietly.',
		'/cacao|ceremony|shaman|drum|moon|solstice|equinox/' => 'Ceremonies and circles bring a group together for ritual, intention setting, music or meditation, often marking a full or new moon or a seasonal festival. Expect a welcoming, informal atmosphere; the organiser will explain each part as you go.',
		'/dance|ecstatic|5rhythms|movement/' => 'Conscious and ecstatic dance events are free-form: you move to music in your own way, without steps to learn and usually without alcohol or talking on the dance floor. Wear comfortable clothes and bring water.',
		'/workshop|course|training|class/' => 'This is a guided, practical session where you learn and practise with the facilitator and a small group. Check the organiser\'s page for the full programme, what to bring and whether any experience is needed.',
	);
	foreach ( $topics as $re => $t ) {
		if ( preg_match( $re, $text ) ) {
			return $t;
		}
	}
	return '';
}

/** Start/end of an imported ListingPro event from its saved fields (for rebuilding the text). */
function eig_when_from_meta( $id ) {
	$tz   = wp_timezone();
	$date = get_post_meta( $id, 'event-date', true );
	if ( ! is_numeric( $date ) || ! $date ) {
		return null;
	}
	$day   = new DateTimeImmutable( gmdate( 'Y-m-d', (int) $date ), $tz );
	$t1    = get_post_meta( $id, 'event-time', true );
	$t2    = get_post_meta( $id, 'event-time-e', true );
	$de    = get_post_meta( $id, 'event-date-e', true );
	$eday  = is_numeric( $de ) && $de ? new DateTimeImmutable( gmdate( 'Y-m-d', (int) $de ), $tz ) : $day;
	if ( ! $t1 || false === strtotime( $t1 ) ) {
		return array( 'start' => $day, 'end' => $eday, 'allday' => true );
	}
	$a     = new DateTimeImmutable( $t1, $tz );
	$start = $day->setTime( (int) $a->format( 'G' ), (int) $a->format( 'i' ) );
	$end   = $start->modify( '+2 hours' );
	if ( $t2 && false !== strtotime( $t2 ) ) {
		$b   = new DateTimeImmutable( $t2, $tz );
		$end = $eday->setTime( (int) $b->format( 'G' ), (int) $b->format( 'i' ) );
	}
	return array( 'start' => $start, 'end' => $end, 'allday' => false );
}

function eig_link( $e ) {
	foreach ( (array) ( $e['ticket_info'] ?? array() ) as $t ) {
		if ( ! empty( $t['link'] ) && 'tickets' === ( $t['link_type'] ?? '' ) ) {
			return $t['link'];
		}
	}
	foreach ( (array) ( $e['ticket_info'] ?? array() ) as $t ) {
		if ( ! empty( $t['link'] ) ) {
			return $t['link'];
		}
	}
	if ( ! empty( $e['link'] ) ) {
		return $e['link'];
	}
	if ( ! empty( $e['event_location_map']['link'] ) && empty( $e['venue']['link'] ) ) {
		return $e['event_location_map']['link'];
	}
	// Last resort: a Google search for the event, which shows Google's own event card with the organiser's links.
	return 'https://www.google.com/search?q=' . rawurlencode( trim( ( $e['title'] ?? '' ) . ' ' . ( $e['venue']['name'] ?? ( $e['address'][0] ?? '' ) ) ) ) . '&ibp=htl;events';
}

/** HTML summary → plain paragraphs (ListingPro cuts the raw content for its list excerpts, which breaks tags). */
function eig_plain( $html ) {
	$t = preg_replace( '#</p>\s*#i', "\n\n", (string) $html );
	$t = html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' );
	return trim( preg_replace( "/\n{3,}/", "\n\n", $t ) );
}

/* ---------- built-in topic covers (used when an event has no image) ---------- */

function eig_cover_topic( $text ) {
	$map = array(
		'sound'      => '/\b(sound|gong|singing bowl|kirtan|chant)/i',
		'breathwork' => '/\bbreath/i',
		'reiki'      => '/\b(reiki|energy heal|chakra)/i',
		'retreat'    => '/\b(retreat|weekend)/i',
		'yoga'       => '/\b(yoga|yin|vinyasa|hatha|nidra|pilates)/i',
		'meditation' => '/\b(meditat|mindful|silence|contemplat)/i',
		'healing'    => '/\b(heal|circle|shaman|ceremony|cacao|moon)/i',
	);
	foreach ( $map as $slug => $re ) {
		if ( preg_match( $re, $text ) ) {
			return $slug;
		}
	}
	return 'wellbeing';
}

function eig_cover_id( $topic ) {
	$map = (array) get_option( 'eig_covers', array() );
	if ( ! empty( $map[ $topic ] ) && 'attachment' === get_post_type( $map[ $topic ] ) ) {
		return (int) $map[ $topic ];
	}
	$file = plugin_dir_path( __FILE__ ) . 'assets/covers/' . $topic . '.jpg';
	if ( ! file_exists( $file ) ) {
		return 0;
	}
	$up = wp_upload_bits( 'event-' . $topic . '.jpg', null, file_get_contents( $file ) ); // phpcs:ignore
	if ( ! empty( $up['error'] ) ) {
		return 0;
	}
	$label = ucfirst( 'sound' === $topic ? 'sound bath' : $topic ) . ' event';
	$att   = wp_insert_attachment( array( 'guid' => $up['url'], 'post_mime_type' => 'image/jpeg', 'post_title' => $label, 'post_status' => 'inherit' ), $up['file'] );
	if ( ! $att || is_wp_error( $att ) ) {
		return 0;
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $up['file'] ) );
	update_post_meta( $att, '_wp_attachment_image_alt', $label );
	$map[ $topic ] = $att;
	update_option( 'eig_covers', $map, false );
	return (int) $att;
}

/** Give an imported event a topic cover when it has no image (and sync ListingPro's event-img). */
function eig_ensure_image( $id ) {
	$o = eig_get();
	if ( ! has_post_thumbnail( $id ) && $o['image'] ) {
		$img = attachment_url_to_postid( $o['image'] );
		if ( $img ) {
			set_post_thumbnail( $id, $img );
		}
	}
	if ( ! has_post_thumbnail( $id ) && ! empty( $o['covers'] ) ) {
		$att = eig_cover_id( eig_cover_topic( get_the_title( $id ) ) );
		if ( $att ) {
			set_post_thumbnail( $id, $att );
		}
	}
	if ( 'events' === get_post_type( $id ) && has_post_thumbnail( $id ) ) {
		update_post_meta( $id, 'event-img', wp_get_attachment_url( get_post_thumbnail_id( $id ) ) ); // ListingPro needs the original file URL
	}
}

/**
 * Create a ListingPro event. ListingPro has no per-event time zone, so times are converted to the site's zone.
 * Fields as ListingPro stores them: event-date / event-date-e (midnight UTC timestamps), event-time / event-time-e
 * ("7:30 PM"), event-loc, ticket-url, event-utilities, event-lsiting-id (host listing, may be empty), event-img.
 */
function eig_create_listingpro( $args, $when, $online, $addr, $link, $tz_name, $o ) {
	$site = wp_timezone();
	try {
		$etz = new DateTimeZone( $tz_name );
	} catch ( Exception $ex ) {
		$etz = $site;
	}
	$s = new DateTimeImmutable( $when['start']->format( 'Y-m-d H:i:s' ), $etz );
	$e = new DateTimeImmutable( $when['end']->format( 'Y-m-d H:i:s' ), $etz );
	if ( ! $when['allday'] ) {
		$s = $s->setTimezone( $site );
		$e = $e->setTimezone( $site );
	}
	$id = wp_insert_post( array(
		'post_type'    => 'events',
		'post_title'   => $args['post_title'],
		'post_content' => eig_plain( $args['post_content'] ),
		'post_status'  => $args['post_status'],
		'post_author'  => $args['post_author'],
	), true );
	if ( is_wp_error( $id ) || ! $id ) {
		return $id;
	}
	$day = function ( DateTimeImmutable $d ) {
		return (string) strtotime( $d->format( 'Y-m-d' ) . ' 00:00:00 UTC' );
	};
	update_post_meta( $id, 'event-date', $day( $s ) );
	update_post_meta( $id, 'event-date-e', $e->format( 'Ymd' ) !== $s->format( 'Ymd' ) ? $day( $e ) : '' );
	update_post_meta( $id, 'event-time', $when['allday'] ? '' : $s->format( 'g:i A' ) );
	update_post_meta( $id, 'event-time-e', $when['allday'] ? '' : $e->format( 'g:i A' ) );
	update_post_meta( $id, 'event-loc', $online ? 'Online' : $addr );
	update_post_meta( $id, 'event-lat', '' );
	update_post_meta( $id, 'event-lon', '' );
	update_post_meta( $id, 'ticket-url', esc_url_raw( $link ) );
	update_post_meta( $id, 'event-utilities', array( 'date' => 'yes' ) );
	update_post_meta( $id, 'event-lsiting-id', ! empty( $o['lp_listing'] ) ? (string) (int) $o['lp_listing'] : '' );
	update_post_meta( $id, 'attending-users', array() );
	update_post_meta( $id, '_eig_end', $e->getTimestamp() );
	return $id;
}

/**
 * Run the import. $dry = true returns what would be imported without saving (uses the first query only).
 */
function eig_run( $dry = false ) {
	$o   = eig_get();
	$log = array( 'time' => time(), 'dry' => $dry, 'searches' => 0, 'found' => 0, 'new' => 0, 'skipped' => 0, 'errors' => array(), 'items' => array() );
	if ( ! $o['key'] ) {
		$log['errors'][] = 'No SerpApi key saved.';
		return $log;
	}
	if ( ! eig_target() ) {
		$log['errors'][] = 'No supported events system found (The Events Calendar or ListingPro events).';
		return $log;
	}
	if ( ! $dry && get_transient( 'eig_lock' ) ) {
		$log['errors'][] = 'An import is already running.';
		return $log;
	}
	if ( ! $dry ) {
		set_transient( 'eig_lock', 1, 15 * MINUTE_IN_SECONDS );
	}
	$queries = eig_queries( $o );
	if ( $dry ) {
		$queries = array_slice( $queries, 0, 1 );
	}
	$seen  = array();
	$words = eig_topic_words( $o );
	$today = new DateTimeImmutable( 'today', wp_timezone() );
	foreach ( $queries as $qq ) {
		if ( ! $dry && $log['new'] >= (int) $o['max_new'] ) {
			break;
		}
		if ( eig_used() >= (int) $o['limit'] ) {
			$log['errors'][] = 'Monthly search limit (' . (int) $o['limit'] . ') reached — the import continues next month.';
			break;
		}
		$dbg = array();
		$res = eig_search( $o['key'], $qq['q'], $qq['place'], $dbg );
		$log['searches'] += count( $dbg );
		eig_count( count( $dbg ) );
		if ( $dry ) {
			$log['debug'] = array_merge( $log['debug'] ?? array(), array_map( function ( $d ) use ( $qq ) {
				return '"' . $qq['q'] . '" ' . $d;
			}, $dbg ) );
		}
		if ( is_wp_error( $res ) ) {
			$log['errors'][] = $qq['q'] . ': ' . $res->get_error_message();
			if ( preg_match( '/run out|invalid api key|limit/i', $res->get_error_message() ) ) {
				break;
			}
			continue;
		}
		foreach ( $res as $e ) {
			if ( empty( $e['title'] ) ) {
				continue;
			}
			$log['found']++;
			$title = trim( wp_strip_all_tags( $e['title'] ) );
			$when  = eig_parse_when( $e['date']['when'] ?? '', $e['date']['start_date'] ?? '' );
			$addr  = implode( ', ', array_filter( array_map( 'trim', (array) ( $e['address'] ?? array() ) ) ) );
			$is_ol = (bool) preg_match( '/\b(online|virtual|zoom)\b/i', $title . ' ' . $addr );
			$why   = '';
			if ( ! $when ) {
				$why = 'no date';
			} elseif ( $when['start'] < $today ) {
				$why = 'in the past';
			} elseif ( ! empty( $qq['online_only'] ) && ! $is_ol ) {
				$why = 'in person (online only for this country)';
			} elseif ( $is_ol && ! $o['online'] && empty( $qq['online_only'] ) ) {
				$why = 'online event';
			} elseif ( null !== $words && ! eig_relevant( $title . ' ' . ( $e['type'] ?? '' ) . ' ' . ( $e['description'] ?? '' ), $words ) ) {
				$why = 'off-topic (no matching word)';
			}
			$date = $when ? $when['start']->format( 'Y-m-d' ) : '';
			$key  = eig_key( $title, $date );
			if ( ! $why && ( isset( $seen[ $key ] ) || eig_exists( $key, $title, $date ) ) ) {
				$why = 'already on the site';
			}
			$seen[ $key ] = 1;
			$item         = array( 'title' => $title, 'when' => $e['date']['when'] ?? '', 'where' => $addr, 'link' => eig_link( $e ), 'query' => $qq['q'] );
			if ( $why || $dry || $log['new'] >= (int) $o['max_new'] ) {
				$item['status'] = $why ? $why : ( $dry ? 'would import' : 'limit reached' );
				$log['skipped'] += $why ? 1 : 0;
				$log['items'][]  = $item;
				if ( $dry && ! $why ) {
					$log['new']++;
				}
				continue;
			}
			$args = array(
				'post_title'       => mb_substr( $title, 0, 140 ),
				'post_content'     => eig_summary( $e, $when, $addr, $qq['kw'] ),
				'post_status'      => 'publish' === $o['status'] ? 'publish' : 'draft',
				'post_author'      => get_current_user_id() ? get_current_user_id() : (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 1 ),
				'EventStartDate'   => $when['start']->format( 'Y-m-d' ),
				'EventEndDate'     => $when['end']->format( 'Y-m-d' ),
				'EventURL'         => esc_url_raw( $item['link'] ),
				'EventCost'        => $e['price'] ?? '',
				'EventTimezone'    => eig_tz( $qq['place'], $addr ),
			);
			if ( $when['allday'] ) {
				$args['EventAllDay'] = 'yes';
			} else {
				$args += array(
					'EventStartHour'   => $when['start']->format( 'H' ),
					'EventStartMinute' => $when['start']->format( 'i' ),
					'EventEndHour'     => $when['end']->format( 'H' ),
					'EventEndMinute'   => $when['end']->format( 'i' ),
				);
			}
			$venue_id = 0;
			if ( 'listingpro' === eig_target() ) {
				$id = eig_create_listingpro( $args, $when, $is_ol, $addr, $item['link'], eig_tz( $qq['place'], $addr ), $o );
			} else {
				$venue_id = eig_venue( $is_ol, $e, (array) ( $e['address'] ?? array() ) );
				if ( $venue_id ) {
					$args['EventVenueID'] = $venue_id;
					$args['venue']        = array( 'VenueID' => $venue_id );
				}
				$id = tribe_create_event( $args );
			}
			if ( ! $id || is_wp_error( $id ) ) {
				$log['errors'][] = 'Could not save "' . $title . '"';
				continue;
			}
			update_post_meta( $id, '_eig_location', $is_ol ? 'Online' . ( $addr ? ' · ' . $addr : '' ) : $addr );
			if ( $venue_id ) {
				update_post_meta( $id, '_EventVenueID', $venue_id );
			}
			if ( 'tec' === eig_target() ) {
				update_post_meta( $id, '_EventURL', esc_url_raw( $item['link'] ) );
			}
			update_post_meta( $id, '_eig_import_raw', wp_slash( wp_json_encode( array_intersect_key( $e, array_flip( array( 'title', 'date', 'address', 'link', 'ticket_info', 'venue', 'type', 'description', 'price' ) ) ) ) ) );
			update_post_meta( $id, '_eig_imported', 'google' );
			update_post_meta( $id, '_eig_import_key', $key );
			update_post_meta( $id, '_eig_import_query', $qq['q'] );
			$meta_desc = mb_substr( wp_strip_all_tags( sprintf( '%s — %s%s. Details and tickets on %s.', $title, $when['start']->format( 'j M Y' ), $addr ? ', ' . $addr : '', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ), 0, 158 );
			if ( defined( 'RANK_MATH_VERSION' ) ) {
				update_post_meta( $id, 'rank_math_description', $meta_desc );
			}
			if ( defined( 'WPSEO_VERSION' ) ) {
				update_post_meta( $id, '_yoast_wpseo_metadesc', $meta_desc );
			}
			$cat = 'tec' === eig_target() ? eig_category( $qq['kw'], $title, $o['cat'] ) : 0;
			if ( $cat ) {
				wp_set_object_terms( $id, array( $cat ), 'tribe_events_cat' );
			}
			if ( $o['images'] && ! empty( $e['thumbnail'] ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
				require_once ABSPATH . 'wp-admin/includes/file.php';
				require_once ABSPATH . 'wp-admin/includes/image.php';
				$att = media_sideload_image( $e['thumbnail'], $id, $title, 'id' );
				if ( ! is_wp_error( $att ) ) {
					set_post_thumbnail( $id, $att );
				}
			}
			eig_ensure_image( $id );
			$item['status'] = 'imported';
			$item['id']     = $id;
			$log['items'][] = $item;
			$log['new']++;
		}
	}
	if ( ! $dry ) {
		delete_transient( 'eig_lock' );
		$hist = get_option( EIG_LOG, array() );
		$keep = $log;
		$keep['items'] = array_slice( array_values( array_filter( $log['items'], function ( $i ) {
			return 'imported' === $i['status'];
		} ) ), 0, 50 );
		array_unshift( $hist, $keep );
		update_option( EIG_LOG, array_slice( $hist, 0, 15 ), false );
		eig_cleanup();
	}
	return $log;
}

/** Bin imported events that have ended (published ones only when auto-remove is on). */
function eig_cleanup() {
	if ( 'listingpro' === eig_target() ) {
		$o   = eig_get();
		$ids = get_posts( array( 'post_type' => 'events', 'post_status' => $o['autodel'] ? array( 'publish', 'draft', 'pending' ) : array( 'draft' ), 'fields' => 'ids', 'posts_per_page' => 200, 'meta_key' => '_eig_imported', 'meta_value' => 'google' ) );
		foreach ( $ids as $id ) {
			$end = (int) get_post_meta( $id, '_eig_end', true );
			if ( $end && $end < time() ) {
				wp_trash_post( $id );
			}
		}
		return;
	}
	$o   = eig_get();
	$old = get_posts( array(
		'post_type'      => 'tribe_events',
		'post_status'    => $o['autodel'] ? array( 'publish', 'draft', 'pending' ) : array( 'draft' ),
		'fields'         => 'ids',
		'posts_per_page' => 100,
		'meta_query'     => array(
			array( 'key' => '_eig_imported', 'value' => 'google' ),
			array( 'key' => '_EventEndDate', 'value' => current_time( 'mysql' ), 'compare' => '<', 'type' => 'DATETIME' ),
		),
	) );
	foreach ( $old as $id ) {
		wp_trash_post( $id );
	}
}

/* ---------- admin page ---------- */

add_action( 'admin_menu', function () {
	if ( ! eig_target() ) {
		return;
	}
	add_submenu_page( eig_admin_base(), 'Import from Google', 'Import from Google', 'manage_options', 'eig-import', 'eig_page' );
}, 30 );

add_action( 'admin_post_eig_settings', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed' );
	}
	check_admin_referer( 'eig_settings' );
	$o   = eig_get();
	$in  = wp_unslash( $_POST );
	$key = trim( sanitize_text_field( $in['key'] ?? '' ) );
	if ( $key && false === strpos( $key, '•' ) ) {
		$o['key'] = $key;
	}
	if ( ! empty( $in['forget_key'] ) ) {
		$o['key'] = '';
	}
	$o['keywords'] = implode( "\n", array_slice( eig_lines( sanitize_textarea_field( $in['keywords'] ?? '' ) ), 0, 40 ) );
	$o['country']  = implode( "\n", array_slice( eig_lines( sanitize_textarea_field( $in['country'] ?? '' ) ), 0, 10 ) );
	$o['cities']   = implode( "\n", array_slice( eig_lines( sanitize_textarea_field( $in['cities'] ?? '' ) ), 0, 20 ) );
	$o['status']   = 'publish' === ( $in['status'] ?? '' ) ? 'publish' : 'draft';
	$o['freq']     = in_array( $in['freq'] ?? '', array( 'off', 'daily', 'twicedaily', 'weekly', 'eig_3days' ), true ) ? $in['freq'] : 'off';
	$o['limit']    = max( 1, min( 100000, (int) ( $in['limit'] ?? 200 ) ) );
	$o['max_new']  = max( 1, min( 100, (int) ( $in['max_new'] ?? 20 ) ) );
	$o['cat']      = (int) ( $in['cat'] ?? 0 );
	$o['online']   = empty( $in['online'] ) ? 0 : 1;
	$o['images']   = empty( $in['images'] ) ? 0 : 1;
	$o['filter']   = empty( $in['filter'] ) ? 0 : 1;
	$o['covers']   = empty( $in['covers'] ) ? 0 : 1;
	$o['words']    = implode( "\n", array_slice( eig_lines( sanitize_textarea_field( $in['words'] ?? '' ) ), 0, 200 ) );
	$o['image']    = esc_url_raw( trim( $in['image'] ?? '' ) );
	$o['target']   = in_array( $in['target'] ?? 'auto', array( 'auto', 'tec', 'listingpro' ), true ) ? $in['target'] : 'auto';
	$o['lp_listing'] = absint( $in['lp_listing'] ?? 0 );
	$o['autodel']  = empty( $in['autodel'] ) ? 0 : 1;
	$prev_freq = eig_get()['freq'];
	update_option( EIG_OPT, $o, false );
	if ( $prev_freq !== $o['freq'] || ( 'off' !== $o['freq'] && ! wp_next_scheduled( EIG_HOOK ) ) ) {
		eig_reschedule( $o['freq'] );
	}
	$msg = 'saved';
	if ( ! empty( $in['do'] ) && in_array( $in['do'], array( 'test', 'run' ), true ) ) {
		set_transient( 'eig_result_' . get_current_user_id(), eig_run( 'test' === $in['do'] ), 10 * MINUTE_IN_SECONDS );
		$msg = $in['do'];
	}
	wp_safe_redirect( eig_admin_url( 'msg=' . $msg ) );
	exit;
} );

function eig_page() {
	$o       = eig_get();
	$queries = eig_queries( $o );
	$per_run = count( $queries );
	$month   = $per_run * eig_runs_per_month( $o['freq'] );
	$result  = get_transient( 'eig_result_' . get_current_user_id() );
	delete_transient( 'eig_result_' . get_current_user_id() );
	$waiting = (int) ( new WP_Query( array( 'post_type' => eig_post_type(), 'post_status' => 'draft', 'meta_key' => '_eig_imported', 'meta_value' => 'google', 'fields' => 'ids', 'posts_per_page' => 1 ) ) )->found_posts;
	$cats    = taxonomy_exists( 'tribe_events_cat' ) ? get_terms( array( 'taxonomy' => 'tribe_events_cat', 'hide_empty' => false ) ) : array();
	$next    = wp_next_scheduled( EIG_HOOK );
	$hist    = get_option( EIG_LOG, array() );
	$msg     = sanitize_key( $_GET['msg'] ?? '' );
	?>
	<div class="wrap">
		<h1>Import events from Google</h1>
		<p style="max-width:780px">Searches Google's events listings for each <strong>keyword</strong> in each <strong>country</strong> (or each city), and adds new upcoming events to the calendar with a short summary and a <em>Book / more info</em> link to the organiser. Events already on the site, past events and duplicates are skipped. Uses <a href="https://serpapi.com/google-events-api" target="_blank" rel="noopener">SerpApi</a> — check your plan's monthly searches and set the limit below.</p>
		<?php if ( 'saved' === $msg ) : ?><div class="notice notice-success is-dismissible"><p>Settings saved.</p></div><?php endif; ?>
		<?php if ( $waiting ) : ?>
			<div class="notice notice-info"><p><strong><?php echo (int) $waiting; ?></strong> imported events are waiting as drafts. <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . eig_post_type() . '&post_status=draft' ) ); ?>">Review and publish them</a>.</p></div>
		<?php endif; ?>
		<?php if ( $result ) : ?>
			<div class="notice <?php echo $result['errors'] ? 'notice-warning' : 'notice-success'; ?>">
				<p><strong><?php echo $result['dry'] ? 'Test search (nothing saved)' : 'Import finished'; ?>:</strong>
				<?php printf( '%d searches, %d events found, %d %s, %d skipped.', (int) $result['searches'], (int) $result['found'], (int) $result['new'], $result['dry'] ? 'would be imported' : 'imported', (int) $result['skipped'] ); ?></p>
				<?php foreach ( (array) ( $result['debug'] ?? array() ) as $dl ) : ?><p style="font-family:monospace;font-size:12px;color:#50575e;word-break:break-all"><?php echo esc_html( $dl ); ?></p><?php endforeach; ?>
				<?php foreach ( $result['errors'] as $er ) : ?><p style="color:#b32d2e"><?php echo esc_html( $er ); ?></p><?php endforeach; ?>
				<?php if ( $result['items'] ) : ?>
					<table class="widefat striped" style="margin:8px 0 12px"><thead><tr><th>Event</th><th>When</th><th>Where</th><th>Result</th></tr></thead><tbody>
					<?php foreach ( array_slice( $result['items'], 0, 60 ) as $it ) : ?>
						<tr><td><?php echo ! empty( $it['id'] ) ? '<a href="' . esc_url( get_edit_post_link( $it['id'] ) ) . '">' . esc_html( $it['title'] ) . '</a>' : ( $it['link'] ? '<a href="' . esc_url( $it['link'] ) . '" target="_blank" rel="noopener">' . esc_html( $it['title'] ) . '</a>' : esc_html( $it['title'] ) ); ?></td>
						<td><?php echo esc_html( $it['when'] ); ?></td><td><?php echo esc_html( $it['where'] ); ?></td><td><?php echo esc_html( $it['status'] ); ?></td></tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="eig_settings">
			<?php wp_nonce_field( 'eig_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="gi-key">SerpApi key</label></th><td>
					<input id="gi-key" name="key" type="password" class="regular-text" autocomplete="off" value="<?php echo $o['key'] ? esc_attr( str_repeat( '•', 12 ) . substr( $o['key'], -4 ) ) : ''; ?>" placeholder="Paste your private API key">
					<?php if ( $o['key'] ) : ?><label style="margin-left:10px"><input type="checkbox" name="forget_key" value="1"> remove key</label><?php endif; ?>
					<p class="description">Free account at <a href="https://serpapi.com/users/sign_up" target="_blank" rel="noopener">serpapi.com</a> → Dashboard → <em>Your Private API Key</em>.</p>
				</td></tr>
				<tr><th><label for="gi-kw">Keywords</label></th><td>
					<textarea id="gi-kw" name="keywords" rows="7" class="large-text" style="max-width:420px"><?php echo esc_textarea( $o['keywords'] ); ?></textarea>
					<p class="description">One per line, e.g. <code>sound bath</code>, <code>reiki</code>, <code>breathwork</code>. The matching event category is chosen automatically.</p>
				</td></tr>
				<tr><th><label for="gi-country">Countries</label></th><td>
					<textarea id="gi-country" name="country" rows="3" class="large-text" style="max-width:420px"><?php echo esc_textarea( $o['country'] ); ?></textarea>
					<p class="description">One per line, in English, e.g. <code>Ireland</code>, <code>United Kingdom</code>, <code>United States</code>. Add <code>(online only)</code> to import only online events from a country, e.g. <code>United States (online only)</code>. Each keyword is searched in each country. Event times use the event's local time zone.</p>
				</td></tr>
				<tr><th><label for="gi-cities">Cities <span style="font-weight:400">(optional)</span></label></th><td>
					<textarea id="gi-cities" name="cities" rows="4" class="large-text" style="max-width:420px" placeholder="Dublin&#10;Cork&#10;Galway"><?php echo esc_textarea( $o['cities'] ); ?></textarea>
					<p class="description">Leave empty to search the whole country. With cities, each keyword is searched in each city — more events, but more searches.</p>
				</td></tr>
				<tr><th>New events</th><td>
					<label><input type="radio" name="status" value="publish" <?php checked( 'publish', $o['status'] ); ?>> Publish automatically</label><br>
					<label><input type="radio" name="status" value="draft" <?php checked( 'draft', $o['status'] ); ?>> Save as drafts for me to approve</label><br>
					<label><input type="checkbox" name="autodel" value="1" <?php checked( 1, (int) $o['autodel'] ); ?>> Remove imported events automatically once they have ended <em>(their address redirects to the events page)</em></label><br>
					<label style="display:inline-block;margin-top:6px">At most <input name="max_new" type="number" min="1" max="100" value="<?php echo (int) $o['max_new']; ?>" style="width:70px"> new events per run</label>
				</td></tr>
				<tr><th><label for="gi-cat">Fallback category</label></th><td>
					<select id="gi-cat" name="cat"><option value="0">— none —</option><?php foreach ( is_array( $cats ) ? $cats : array() as $c ) : ?><option value="<?php echo (int) $c->term_id; ?>" <?php selected( (int) $o['cat'], (int) $c->term_id ); ?>><?php echo esc_html( $c->name ); ?></option><?php endforeach; ?></select>
				</td></tr>
				<tr><th>Options</th><td>
					<label><input type="checkbox" name="online" value="1" <?php checked( 1, (int) $o['online'] ); ?>> Include online events</label><br>
					<label><input type="checkbox" name="images" value="1" <?php checked( 1, (int) $o['images'] ); ?>> Download the event thumbnail as the featured image</label>
					<p class="description">Off by default: thumbnails belong to the organisers and are small.</p>
				</td></tr>
				<tr><th>Events system</th><td>
					<p><strong><?php echo 'listingpro' === eig_target() ? 'ListingPro events' : 'The Events Calendar'; ?></strong> (detected)</p>
					<?php if ( function_exists( 'tribe_create_event' ) && post_type_exists( 'events' ) ) : ?>
						<select name="target"><?php foreach ( array( 'auto' => 'Automatic', 'tec' => 'The Events Calendar', 'listingpro' => 'ListingPro events' ) as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $o['target'], $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select>
					<?php else : ?><input type="hidden" name="target" value="auto"><?php endif; ?>
					<?php if ( 'listingpro' === eig_target() ) : ?>
						<p style="margin-top:8px"><label>Host listing ID (optional): <input name="lp_listing" type="number" min="0" value="<?php echo (int) $o['lp_listing']; ?>" style="width:100px"></label></p>
						<p class="description">ListingPro can show a host listing on the event page. Leave 0 for none. Times are saved in the site's time zone.</p>
					<?php endif; ?>
				</td></tr>
				<tr><th><label for="gi-image">Default image</label></th><td>
					<input id="gi-image" name="image" type="url" class="regular-text" value="<?php echo esc_attr( $o['image'] ); ?>" placeholder="https://…/wp-content/uploads/…jpg">
					<p class="description">Optional. URL of an image from your Media Library, used as the featured image of imported events.</p>
					<label style="display:block;margin-top:6px"><input type="checkbox" name="covers" value="1" <?php checked( 1, (int) $o['covers'] ); ?>> Otherwise use the built-in topic covers (yoga, meditation, sound bath, breathwork, reiki, healing, retreat)</label>
				</td></tr>
				<tr><th>Topic filter</th><td>
					<label><input type="checkbox" name="filter" value="1" <?php checked( 1, (int) $o['filter'] ); ?>> Only import events whose title contains a keyword or one of these extra words</label>
					<textarea name="words" rows="4" class="large-text" style="max-width:420px;margin-top:6px" placeholder="workshop&#10;retreat&#10;class"><?php echo esc_textarea( $o['words'] ); ?></textarea>
					<p class="description">Google often returns unrelated events from the same venues (concerts, quizzes…). The filter keeps the calendar on-topic. One word or phrase per line.</p>
				</td></tr>
				<tr><th><label for="gi-freq">Run automatically</label></th><td>
					<select id="gi-freq" name="freq">
						<?php foreach ( array( 'off' => 'Off — only when I click Import now', 'weekly' => 'Weekly', 'eig_3days' => 'Every 3 days', 'daily' => 'Daily', 'twicedaily' => 'Twice a day' ) as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $o['freq'], $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?>
					</select>
					<?php if ( $next ) : ?><span class="description" style="margin-left:8px">Next run: <?php echo esc_html( wp_date( 'D j M, H:i', $next ) ); ?></span><?php endif; ?>
					<p class="description" style="<?php echo $month > (int) $o['limit'] ? 'color:#b32d2e;font-weight:600' : ''; ?>">
						Each run uses <strong><?php echo (int) $per_run; ?></strong> searches<?php echo $month ? ' — about <strong>' . (int) $month . '</strong> a month' : ''; ?>.
						<?php echo $month > (int) $o['limit'] ? 'That is more than your monthly limit — the import will stop when the limit is reached.' : ''; ?>
					</p>
				</td></tr>
				<tr><th><label for="gi-limit">Monthly search limit</label></th><td>
					<input id="gi-limit" name="limit" type="number" min="1" value="<?php echo (int) $o['limit']; ?>" style="width:90px"> searches
					<span class="description" style="margin-left:8px">Used this month: <strong><?php echo (int) eig_used(); ?></strong> (counted from 1.7.5). Imports pause when the limit is reached.</span>
				</td></tr>
			</table>
			<p>
				<button class="button button-primary" name="do" value="">Save settings</button>
				<button class="button" name="do" value="test" <?php disabled( ! $o['key'] ); ?> title="Runs the first search only and shows what would be imported. Uses 1 search.">Test (1 search, saves nothing)</button>
				<button class="button" name="do" value="run" <?php disabled( ! $o['key'] ); ?> onclick="return confirm('Run all <?php echo (int) $per_run; ?> searches now?')">Import now</button>
			</p>
		</form>

		<?php if ( $hist ) : ?>
			<h2>Recent imports</h2>
			<table class="widefat striped" style="max-width:780px"><thead><tr><th>When</th><th>Searches</th><th>Found</th><th>Imported</th><th>Problems</th></tr></thead><tbody>
			<?php foreach ( $hist as $h ) : ?>
				<tr><td><?php echo esc_html( wp_date( 'D j M, H:i', $h['time'] ) ); ?></td><td><?php echo (int) $h['searches']; ?></td><td><?php echo (int) $h['found']; ?></td><td><?php echo (int) $h['new']; ?></td><td><?php echo esc_html( implode( '; ', array_slice( $h['errors'], 0, 2 ) ) ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>
	</div>
	<?php
}

/* Show the source on the edit screen of imported events. */
add_action( 'post_submitbox_misc_actions', function ( $post ) {
	if ( in_array( $post->post_type, array( 'tribe_events', 'events' ), true ) && 'google' === get_post_meta( $post->ID, '_eig_imported', true ) ) {
		echo '<div class="misc-pub-section">Imported from Google · <em>' . esc_html( get_post_meta( $post->ID, '_eig_import_query', true ) ) . '</em></div>';
	}
} );

/* One-time: tidy events imported before the relevance filter and link fix (1.7.3). */
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'eig_cleanup_cron' ) ) {
		wp_schedule_event( strtotime( 'tomorrow 03:17' ), 'daily', 'eig_cleanup_cron' );
	}
} );
add_action( 'eig_cleanup_cron', 'eig_cleanup' );

/* A removed event's address sends visitors (and Google) to the calendar instead of a 404. */
add_action( 'template_redirect', function () {
	if ( is_404() && preg_match( '#^/events?/[^/]+/?$#', (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ) ) {
		wp_safe_redirect( home_url( '/events/' ), 301 );
		exit;
	}
}, 2 );


/* Activation / deactivation. */
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( EIG_HOOK );
	wp_clear_scheduled_hook( 'eig_cleanup_cron' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( eig_admin_url() ) . '">Settings</a>' );
	return $links;
} );

add_action( 'admin_notices', function () {
	if ( current_user_can( 'activate_plugins' ) && ! eig_target() ) {
		echo '<div class="notice notice-error"><p><strong>Google Events Importer</strong> needs <a href="' . esc_url( admin_url( 'plugin-install.php?s=the+events+calendar&tab=search&type=term' ) ) . '">The Events Calendar</a> (free) or the ListingPro theme with its Events.</p></div>';
	}
} );

/* =========================================================================
 * Remote abilities (WordPress Abilities API) — lets a connected assistant read
 * and change the settings and run the import. Administrators only.
 * ====================================================================== */

function eig_public_settings() {
	$o        = eig_get();
	$o['key'] = $o['key'] ? '••••' . substr( $o['key'], -4 ) : '';
	$o['target_detected']   = eig_target();
	$o['searches_per_run']  = count( eig_queries( $o ) );
	$o['searches_month']    = $o['searches_per_run'] * eig_runs_per_month( $o['freq'] );
	$o['used_this_month']   = eig_used();
	$next                   = wp_next_scheduled( EIG_HOOK );
	$o['next_run']          = $next ? gmdate( 'c', $next ) : null;
	$o['history']           = array_slice( (array) get_option( EIG_LOG, array() ), 0, 5 );
	return $o;
}

add_action( 'wp_abilities_api_categories_init', function () {
	if ( function_exists( 'wp_register_ability_category' ) ) {
		wp_register_ability_category( 'google-events-importer', array( 'label' => 'Google Events Importer', 'description' => 'Settings and runs of the Google events import.' ) );
	}
} );

add_action( 'wp_abilities_api_init', function () {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$admin = function () {
		return current_user_can( 'manage_options' );
	};
	$meta  = function ( $readonly, $destructive = false ) {
		return array( 'show_in_rest' => true, 'annotations' => array( 'readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => $readonly ) );
	};
	wp_register_ability( 'google-events-importer/get-settings', array(
		'label'               => 'Get Google events import settings',
		'description'         => 'Returns keywords, places, schedule, limits, detected events system, searches used and recent import history (API key masked).',
		'category'            => 'google-events-importer',
		'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass() ),
		'execute_callback'    => function () {
			return eig_public_settings();
		},
		'permission_callback' => $admin,
		'meta'                => $meta( true ),
	) );
	wp_register_ability( 'google-events-importer/update-settings', array(
		'label'               => 'Update Google events import settings',
		'description'         => 'Changes import settings. keywords/country/cities/words: one item per line. country lines may be cities like "Dublin, Ireland" or "United States (online only)". freq: off|weekly|eig_3days|daily|twicedaily. status: publish|draft. The API key cannot be set here.',
		'category'            => 'google-events-importer',
		'input_schema'        => array( 'type' => 'object', 'properties' => array(
			'keywords' => array( 'type' => 'string' ),
			'country'  => array( 'type' => 'string' ),
			'cities'   => array( 'type' => 'string' ),
			'words'    => array( 'type' => 'string' ),
			'status'   => array( 'type' => 'string', 'enum' => array( 'publish', 'draft' ) ),
			'freq'     => array( 'type' => 'string', 'enum' => array( 'off', 'weekly', 'eig_3days', 'daily', 'twicedaily' ) ),
			'limit'    => array( 'type' => 'integer', 'minimum' => 1 ),
			'max_new'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
			'filter'   => array( 'type' => 'boolean' ),
			'online'   => array( 'type' => 'boolean' ),
			'autodel'  => array( 'type' => 'boolean' ),
			'run_now'  => array( 'type' => 'boolean', 'description' => 'true = start a full import in the background right after saving; read the result later with get-settings (history).' ),
		) ),
		'execute_callback'    => function ( $in ) {
			$in   = is_array( $in ) ? $in : array();
			$o    = eig_get();
			$prev = $o['freq'];
			foreach ( array( 'keywords' => 40, 'country' => 20, 'cities' => 20, 'words' => 200 ) as $k => $max ) {
				if ( isset( $in[ $k ] ) ) {
					$o[ $k ] = implode( "\n", array_slice( eig_lines( sanitize_textarea_field( $in[ $k ] ) ), 0, $max ) );
				}
			}
			foreach ( array( 'status', 'freq' ) as $k ) {
				if ( isset( $in[ $k ] ) ) {
					$o[ $k ] = sanitize_key( $in[ $k ] );
				}
			}
			foreach ( array( 'limit', 'max_new' ) as $k ) {
				if ( isset( $in[ $k ] ) ) {
					$o[ $k ] = max( 1, (int) $in[ $k ] );
				}
			}
			foreach ( array( 'filter', 'online', 'autodel' ) as $k ) {
				if ( isset( $in[ $k ] ) ) {
					$o[ $k ] = $in[ $k ] ? 1 : 0;
				}
			}
			update_option( EIG_OPT, $o, false );
			if ( $prev !== $o['freq'] || ( 'off' !== $o['freq'] && ! wp_next_scheduled( EIG_HOOK ) ) ) {
				eig_reschedule( $o['freq'] );
			}
			$out = eig_public_settings();
			if ( ! empty( $in['run_now'] ) ) {
				wp_schedule_single_event( time(), 'eig_run_once' );
				if ( function_exists( 'spawn_cron' ) ) {
					spawn_cron();
				}
				$out['run_now'] = 'started in the background — check history in a minute or two';
			}
			return $out;
		},
		'permission_callback' => $admin,
		'meta'                => $meta( false ),
	) );
	wp_register_ability( 'google-events-importer/run', array(
		'label'               => 'Run the Google events import',
		'description'         => 'mode=test runs the first search only and saves nothing; mode=import runs all searches and saves events (uses SerpApi searches).',
		'category'            => 'google-events-importer',
		'input_schema'        => array( 'type' => 'object', 'properties' => array( 'mode' => array( 'type' => 'string', 'enum' => array( 'test', 'import' ), 'default' => 'test' ) ) ),
		'execute_callback'    => function ( $in ) {
			$dry = ! ( is_array( $in ) && 'import' === ( $in['mode'] ?? '' ) );
			$log = eig_run( $dry );
			$log['items'] = array_slice( $log['items'], 0, 60 );
			return $log;
		},
		'permission_callback' => $admin,
		'meta'                => $meta( false ),
	) );
} );

/*
 * ListingPro's events list uses the site's default "posts per page" (often 10), so imported events
 * can push the site's own events off the month view. Show up to 100 events in front-end event lists
 * that did not ask for a specific number.
 */
add_action( 'pre_get_posts', function ( $q ) {
	if ( is_admin() || 'listingpro' !== eig_target() ) {
		return;
	}
	$pt = $q->get( 'post_type' );
	if ( 'events' !== $pt && ! ( is_array( $pt ) && array( 'events' ) === array_values( $pt ) ) ) {
		return;
	}
	$ppp = (int) $q->get( 'posts_per_page' );
	if ( 0 === $ppp || (int) get_option( 'posts_per_page' ) === $ppp ) {
		$q->set( 'posts_per_page', (int) apply_filters( 'eig_listingpro_events_per_page', 100 ) );
	}
}, 20 );

/* One-time (1.3.0): plain-text content and covers for events imported before. */
add_action( 'init', function () {
	if ( (int) get_option( 'eig_upgrade_v' ) >= 1 || get_transient( 'eig_upgrade_lock' ) || ! eig_target() ) {
		return;
	}
	set_transient( 'eig_upgrade_lock', 1, 10 * MINUTE_IN_SECONDS );
	update_option( 'eig_upgrade_v', 1, false );
	$ids = get_posts( array( 'post_type' => eig_post_type(), 'post_status' => array( 'publish', 'draft' ), 'fields' => 'ids', 'posts_per_page' => 300, 'meta_key' => '_eig_imported', 'meta_value' => 'google' ) );
	foreach ( $ids as $id ) {
		if ( 'events' === get_post_type( $id ) ) {
			$c = get_post_field( 'post_content', $id );
			if ( false !== strpos( $c, '<' ) ) {
				wp_update_post( array( 'ID' => $id, 'post_content' => eig_plain( $c ) ) );
			}
		}
		eig_ensure_image( $id );
	}
	delete_transient( 'eig_upgrade_lock' );
}, 40 );

/* One-time (1.4.0): rebuild the text of imported events with the organiser's description, address and a "what to expect" note. */
add_action( 'init', function () {
	if ( 'listingpro' !== eig_target() || (int) get_option( 'eig_text_v' ) >= 1 || get_transient( 'eig_text_lock' ) ) {
		return;
	}
	set_transient( 'eig_text_lock', 1, 10 * MINUTE_IN_SECONDS );
	update_option( 'eig_text_v', 1, false );
	$ids  = get_posts( array( 'post_type' => 'events', 'post_status' => array( 'publish', 'draft', 'future' ), 'fields' => 'ids', 'posts_per_page' => 500, 'meta_key' => '_eig_imported', 'meta_value' => 'google' ) );
	$done = 0;
	foreach ( $ids as $id ) {
		$c = (string) get_post_field( 'post_content', $id );
		if ( false === strpos( $c, 'run by an independent organiser' ) || false !== strpos( $c, 'What to expect:' ) || false !== strpos( $c, 'About this event:' ) ) {
			continue; // Edited by hand or already rebuilt.
		}
		$raw  = json_decode( (string) get_post_meta( $id, '_eig_import_raw', true ), true );
		$when = eig_when_from_meta( $id );
		if ( ! is_array( $raw ) || ! $when ) {
			continue;
		}
		$raw['title'] = $raw['title'] ?? get_the_title( $id );
		$kw           = preg_replace( '/\s+in\s+.*$/i', '', (string) get_post_meta( $id, '_eig_import_query', true ) );
		$text         = eig_plain( eig_summary( $raw, $when, (string) get_post_meta( $id, '_eig_location', true ), $kw ) );
		if ( $text && $text !== $c ) {
			wp_update_post( array( 'ID' => $id, 'post_content' => $text ) );
			$done++;
		}
	}
	update_option( 'eig_text_done', $done, false );
	delete_transient( 'eig_text_lock' );
}, 45 );

/* Nicer ListingPro event cards in list view: image, then date/title/text, then a slim "who is going" row. */
add_action( 'wp_head', function () {
	if ( 'listingpro' !== eig_target() || ! apply_filters( 'eig_listingpro_card_css', true ) ) {
		return;
	}
	?>
	<style id="eig-lp-cards">
	.events-by-day-wrap{margin-bottom:18px}
	.events-by-day-wrap .event-by-day-wrap{display:flex;flex-wrap:wrap;gap:18px;align-items:flex-start;padding:18px!important;border-radius:16px;background:#fff;box-shadow:0 4px 18px rgba(30,60,40,.08)}
	.events-by-day-wrap .event-by-day-wrap .event-img{flex:0 0 150px;max-width:150px;margin:0!important;order:1}
	.events-by-day-wrap .event-by-day-wrap .event-img img{width:150px!important;height:150px!important;object-fit:cover;border-radius:12px;display:block}
	.events-by-day-wrap .event-by-day-content-wrap{float:none!important;flex:1 1 260px;width:auto!important;order:2;padding:0!important;margin:0!important}
	.events-by-day-wrap .event-by-day-content-wrap-time{margin:0 0 4px!important;font-size:14px;font-weight:600}
	.events-by-day-wrap .event-by-day-content-wrap-time-title{display:block;font-size:20px;line-height:1.3;font-weight:700;margin:0 0 8px!important}
	.events-by-day-wrap .event-by-day-content-wrap p{margin:0 0 6px}
	.events-by-day-wrap .classic-event-by-day-content-wrap-time,.events-by-day-wrap .event-by-day-content-wrap>p:nth-of-type(3){display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;color:#555}
	.events-by-day-wrap .event-by-going-wrap{order:3;float:none!important;flex:1 1 100%;width:auto!important;display:flex;align-items:center;gap:12px;text-align:left!important;border-top:1px solid #eef0ec;padding:10px 0 0!important;margin:0!important}
	.events-by-day-wrap .event-by-going-wrap p{margin:0!important;font-size:14px}
	.events-by-day-wrap .event-by-going-wrap p:first-child{font-weight:600}
	.events-by-day-wrap .event-by-going-wrap ul{margin:0 0 0 auto!important;padding:0}
	.events-by-day-wrap .event-by-going-wrap button{width:38px;height:38px;border-radius:10px}
	@media (max-width:600px){
		.events-by-day-wrap .event-by-day-wrap{padding:14px!important;gap:12px}
		.events-by-day-wrap .event-by-day-wrap .event-img{flex:0 0 100%;max-width:100%}
		.events-by-day-wrap .event-by-day-wrap .event-img img{width:100%!important;height:auto!important;aspect-ratio:16/10}
		.events-by-day-wrap .event-by-day-content-wrap{flex-basis:100%}
		.events-by-day-wrap .event-by-day-content-wrap-time-title{font-size:18px}
	}
	</style>
	<?php
}, 99 );

/* Covers in small batches (1.3.1): a few imported events without an image per page load, until none are left. */
add_action( 'init', function () {
	if ( (int) get_option( 'eig_upgrade_v' ) >= 2 || get_transient( 'eig_cover_batch' ) || ! eig_target() || empty( eig_get()['covers'] ) ) {
		return;
	}
	set_transient( 'eig_cover_batch', 1, 2 * MINUTE_IN_SECONDS );
	$ids = get_posts( array(
		'post_type'      => eig_post_type(),
		'post_status'    => array( 'publish', 'draft' ),
		'fields'         => 'ids',
		'posts_per_page' => 4,
		'meta_query'     => array(
			array( 'key' => '_eig_imported', 'value' => 'google' ),
			array( 'key' => '_thumbnail_id', 'compare' => 'NOT EXISTS' ),
		),
	) );
	if ( ! $ids ) {
		update_option( 'eig_upgrade_v', 2, false );
	}
	foreach ( $ids as $id ) {
		eig_ensure_image( $id );
		if ( ! has_post_thumbnail( $id ) ) {
			update_post_meta( $id, '_thumbnail_id', 0 ); // nothing to set — don't retry this one
		}
	}
	delete_transient( 'eig_cover_batch' );
}, 41 );

/* Readable single ListingPro event pages for imported events, plus a booking button. */
add_action( 'wp_head', function () {
	if ( 'listingpro' !== eig_target() || ! is_singular( 'events' ) ) {
		return;
	}
	?>
	<style id="eig-lp-single">
	body.single-events .lp-event-detail-white-bg-section,body.single-events .lp-event-detail-white-bg-section p,body.single-events .lp-event-detail-white-bg-section li,body.single-events .lp-event-detail-white-bg-section span{color:#2b3a2e!important}
body.single-events .lp-event-detail-content p{font-size:17px;line-height:1.75;white-space:pre-line;color:#2b3a2e!important;margin:0 0 14px}
body.single-events [class*="lp-event-detail"] h3,body.single-events [class*="lp-event-detail"] h3 span{color:#2b3a2e!important;font-weight:600}
body.single-events [class*="lp-event-detail"] li:has(> .lp-event-detail-map[data-lat=""]),body.single-events .lp-event-detail-map[data-lat=""]{display:none!important}
body.single-events .lp-event-detail-title-hosted h2:has(a[href*="/events/"]){display:none}
	body.single-events .event-total-going span{color:#2b3a2e}
	body.single-events .lp-event-detail-sidebar-area .event-total-going span{color:inherit}
	.eig-book{display:inline-block;margin:6px 0 18px;padding:12px 22px;border-radius:999px;background:#3c7a3a;color:#fff!important;font-weight:700;text-decoration:none!important}
	.eig-book:hover{background:#2f6330}
	</style>
	<?php
}, 99 );

add_filter( 'the_content', function ( $content ) {
	if ( ! is_singular( 'events' ) || ! in_the_loop() || 'google' !== get_post_meta( get_the_ID(), '_eig_imported', true ) ) {
		return $content;
	}
	$url = get_post_meta( get_the_ID(), 'ticket-url', true );
	return $url ? $content . '<p><a class="eig-book" href="' . esc_url( $url ) . '" target="_blank" rel="noopener nofollow">Book / more info &rarr;</a></p>' : $content;
}, 20 );

/* ListingPro prints the event text itself (not through the_content), so add the booking button in the page. */
add_action( 'wp_footer', function () {
	if ( 'listingpro' !== eig_target() || ! is_singular( 'events' ) || 'google' !== get_post_meta( get_queried_object_id(), '_eig_imported', true ) ) {
		return;
	}
	$url = get_post_meta( get_queried_object_id(), 'ticket-url', true );
	if ( ! $url ) {
		return;
	}
	?>
	<script>
	(function(){var c=document.querySelector('.lp-event-detail-content');if(!c||c.querySelector('.eig-book'))return;var p=document.createElement('p'),a=document.createElement('a');a.className='eig-book';a.href=<?php echo wp_json_encode( esc_url( $url ) ); ?>;a.target='_blank';a.rel='noopener nofollow';a.textContent='Book / more info \u2192';p.appendChild(a);c.appendChild(p);})();
	</script>
	<?php
}, 99 );

/* One-time (1.3.4): event-img must be the original file URL, not a resized one. */
add_action( 'init', function () {
	if ( 'listingpro' !== eig_target() || (int) get_option( 'eig_img_fix_v' ) >= 1 ) {
		return;
	}
	update_option( 'eig_img_fix_v', 1, false );
	$ids = get_posts( array( 'post_type' => 'events', 'post_status' => array( 'publish', 'draft' ), 'fields' => 'ids', 'posts_per_page' => 500, 'meta_key' => '_eig_imported', 'meta_value' => 'google' ) );
	foreach ( $ids as $id ) {
		$t = (int) get_post_thumbnail_id( $id );
		if ( $t ) {
			update_post_meta( $id, 'event-img', wp_get_attachment_url( $t ) );
		}
	}
}, 42 );

/* One-time (1.3.5): covers created before had no guid; ListingPro looks images up by it. */
add_action( 'init', function () {
	if ( (int) get_option( 'eig_img_fix_v' ) >= 2 ) {
		return;
	}
	update_option( 'eig_img_fix_v', 2, false );
	global $wpdb;
	foreach ( (array) get_option( 'eig_covers', array() ) as $att ) {
		$url = wp_get_attachment_url( (int) $att );
		if ( $url ) {
			$wpdb->update( $wpdb->posts, array( 'guid' => $url ), array( 'ID' => (int) $att ) );
			clean_post_cache( (int) $att );
		}
	}
}, 43 );
