<?php
/**
 * YouTube Questions, end to end, with every request to YouTube and the AI
 * provider answered here. Run on a test site, with the module on:
 *   wp eval-file tests/youtube-questions/integration.php --user=1
 * Puts settings, questions and posts back the way they were.
 */

$Y    = 'TWTAEO_YouTube_Questions';
$A    = 'TWTAEO_YouTube_API';
$pass = 0;
$fail = 0;
$ok   = static function ( $label, $is, $info = '' ) use ( &$pass, &$fail ) {
	$is ? ++$pass : ++$fail;
	if ( ! $is ) {
		echo 'FAIL ', $label, ' ', is_scalar( $info ) ? $info : wp_json_encode( $info ), "\n";
	}
};
if ( ! $Y::is_active() ) {
	exit( "Turn the youtube-questions module on first.\n" );
}
if ( ! current_user_can( 'manage_options' ) ) {
	exit( "Run this with --user=<admin>.\n" );
}
if ( $Y::installed() && ( $Y::count_raw() || $Y::state()['started'] ) ) {
	exit( "This site has real YouTube data. Not touching it.\n" );
}

global $wpdb;
$keep = array();
foreach ( array( 'twtaeo_settings', $Y::SETTINGS, $Y::STATE, $Y::TOPICS, $Y::WATCH, $A::USAGE, TWTAEO_Visibility_Types::OPTION_QUESTIONS ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
$posts = array();

// ── The outside world ────────────────────────────────────────────────────────
$log   = array();
$mode  = 'ok';
$vid   = static fn( $n ) => 'vid' . str_pad( (string) $n, 8, '0', STR_PAD_LEFT );
$c     = static fn( $id, $text, $likes = 1 ) => array( 'id' => $id, 'snippet' => array( 'textDisplay' => $text, 'likeCount' => $likes, 'publishedAt' => '2026-11-01T10:00:00Z', 'authorDisplayName' => 'Jane Secret' ) );
$leak  = 'my widget pump keeps leaking oil after every single start in winter @JaneDoe';
$reply = static fn( $status, $body ) => array( 'response' => array( 'code' => $status, 'message' => '' ), 'headers' => array(), 'cookies' => array(), 'filename' => null, 'body' => wp_json_encode( $body ) );
$ai    = static function ( $prompt ) use ( &$mode, $leak ) {
	$data = json_decode( substr( $prompt, strpos( $prompt, "\nDATA\n" ) + 6 ), true );
	if ( isset( $data['candidates'] ) ) { // Everything fits, except video 6.
		return 'pick_down' === $mode ? null : array( 'fits' => 'none_fit' === $mode ? array( 99 ) : wp_list_pluck( array_filter( $data['candidates'], static fn( $v ) => false === strpos( $v['title'], 'Video 6' ) ), 'n' ) );
	}
	if ( 'ai_down' === $mode ) {
		return null;
	}
	if ( isset( $data['transcript'] ) ) {
		return array( 'questions' => array( array( 'q' => 99, 'says' => 'x' ), array( 'q' => 1, 'says' => 'It tells viewers any seal will do <b>x</b>', 'claims' => array( array( 'c' => 1, 'verdict' => 'wrong', 'note' => 'please run the pump for ten minutes before you load it' ), array( 'c' => 2, 'verdict' => 'right', 'note' => 'Said twice' ), array( 'c' => 44, 'verdict' => 'right' ) ), 'missing' => array( 'Seal materials' ) ) ) );
	}
	if ( isset( $data['pages'] ) ) {
		return array( 'searches' => array( 'noisy pump repair', 'pump cost <b></b>' ) );
	}
	if ( isset( $data['comments'] ) ) {
		$by = array( 'leak' => array(), 'cost' => array(), 'copy' => array() );
		foreach ( $data['comments'] as $row ) {
			$by[ false !== strpos( $row['comment'], 'leaking' ) ? 'leak' : ( false !== strpos( $row['comment'], 'cost' ) ? 'cost' : 'copy' ) ][] = $row['n'];
		}
		$t = array( array( 'question' => 'Made up by the model?', 'comments' => array( 999 ) ) );
		if ( $by['leak'] ) {
			$t[] = array( 'question' => 'What makes a widget pump drip oil in cold weather?', 'kind' => 'symptom', 'left_out' => array( 'Warming it up first', $leak ), 'disagree' => array( 'The video says any seal fits; commenters say it must be the shaft seal <b>x</b>' ), 'comments' => $by['leak'], 'symptoms' => array( 'Oil on the floor <script>x</script>' ), 'causes' => array( 'Worn seal' ), 'reply_idea' => 'Swap the shaft seal, see https://evil.example/x' );
		}
		if ( $by['cost'] ) {
			$t[] = array( 'question' => 'What do people pay for a compressor overhaul?', 'kind' => 'question', 'comments' => $by['cost'] );
		}
		if ( $by['copy'] ) {
			$t[] = array( 'question' => 'Why does the red light on the panel blink three times?', 'kind' => 'question', 'comments' => $by['copy'] );
		}
		return array( 'topics' => $t );
	}
	if ( isset( $data['topics'] ) ) {
		$g = array();
		foreach ( $data['topics'] as $t ) {
			$known = 0;
			foreach ( $data['known'] as $k ) {
				$known = $k['question'] === $t['question'] ? $k['k'] : $known;
			}
			$g[ $t['question'] ]['question'] = $t['question'];
			$g[ $t['question'] ]['topics'][] = $t['t'];
			$g[ $t['question'] ]['known']    = $known;
			$g[ $t['question'] ]['page']     = false !== strpos( $t['question'], 'drip' ) ? ( $t['pages'][0]['p'] ?? 0 ) : 987654; // The second was never offered.
			$g[ $t['question'] ]['variants'] = array( 'Why is there oil under my pump?' );
		}
		return array( 'groups' => array_values( $g ) );
	}
	return array( 'answer' => 'A worn shaft seal lets oil out of the widget pump when it is cold. A seal replacement takes 2 hours. Our zebras juggle purple bananas every Tuesday.', 'missing' => 'The price.' );
};
$mock = static function ( $pre, $args, $url ) use ( &$log, &$mode, $vid, $c, $leak, $reply, $ai ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 0 === strpos( $url, 'https://www.googleapis.com/youtube/v3/' ) ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$log[] = array( 'm' => 'channel' === ( $q['type'] ?? '' ) ? 'channel-search' : basename( $path ), 'q' => $q, 'url' => $url, 'h' => $args['headers'] );
		$err   = static fn( $code, $reason ) => $reply( $code, array( 'error' => array( 'message' => "m <b>$reason</b>", 'errors' => array( array( 'reason' => $reason ) ) ) ) );
		if ( 'quota' === $mode ) {
			return $err( 403, 'quotaExceeded' );
		}
		if ( 0 === strpos( $mode, 'API_KEY' ) || 'SERVICE_DISABLED' === $mode ) { // As Google words these: reason "forbidden", the real one in details.
			return $reply( 403, array( 'error' => array( 'message' => 'The provided API key has an IP address restriction. The originating IP address of the call (203.0.113.9) violates this restriction.', 'errors' => array( array( 'reason' => 'forbidden' ) ), 'details' => array( array( 'reason' => $mode ) ) ) ) );
		}
		if ( 'badkey' === $mode ) {
			return $err( 400, 'keyInvalid' );
		}
		switch ( basename( $path ) ) {
			case 'channels':
				return $reply( 200, '@nobody' === $q['forHandle'] ? array() : array( 'items' => array( array( 'id' => 'UC' . str_repeat( 'x', 22 ) ) ) ) );
			case 'search':
				if ( 'channel' === $q['type'] ) {
					return $reply( 200, array( 'items' => array( array( 'id' => array( 'channelId' => 'UCwrong' ), 'snippet' => array( 'title' => 'Somebody Else' ) ), array( 'id' => array( 'channelId' => 'UC' . str_repeat( 'n', 22 ) ), 'snippet' => array( 'title' => 'By Name!' ) ) ) ) );
				}
				return $reply( 200, array( 'items' => array_map( static fn( $n ) => array( 'id' => array( 'videoId' => $vid( $n ) ) ), isset( $q['channelId'] ) ? array( 9 ) : ( 'pumps' === $q['q'] ? array( 1, 2, 3, 4, 6 ) : array( 2, 5 ) ) ) ) );
			case 'videos':
				$out = array();
				foreach ( explode( ',', $q['id'] ?? '' ) as $id ) {
					$n     = (int) substr( $id, 3 );
					$out[] = array( 'id' => $id, 'snippet' => array( 'title' => "Video $n & co", 'description' => "About pump $n by joe@example.com", 'channelId' => 4 === $n ? 'UC' . str_repeat( 'x', 22 ) : 'UCother' ), 'statistics' => in_array( $n, array( 3, 7 ), true ) ? array( 'commentCount' => '2' ) : array( 'commentCount' => '500' ) );
				}
				return $reply( 200, array( 'items' => array_reverse( $out ) ) );
			case 'commentThreads':
				$n = (int) substr( $q['videoId'], 3 );
				if ( 5 === $n ) {
					return $err( 403, 'commentsDisabled' );
				}
				$t = static fn( $id, $text, $total = 0, $in = array() ) => array( 'id' => $id, 'snippet' => array( 'totalReplyCount' => $total, 'topLevelComment' => $c( $id, $text, 40 ) ), 'replies' => array( 'comments' => $in ) );
				return $reply( 200, array( 'items' => array(
					$t( "t$n-1", $leak, 9, array( $c( "t$n-1.r1", 'inline only' ) ) ),
					$t( "t$n-2", 'What does a rebuild cost? mail me at joe@example.com or 813-555-0100 😀', 1, array( $c( "t$n-2.r1", 'About two hundred' ) ) ),
					$t( "t$n-3", 'Great video, thanks' ),
					$t( "t$n-4", 'Why does the red light on the panel blink three times?' ),
				) ) );
			case 'comments':
				return $reply( 200, array( 'items' => array( $c( $q['parentId'] . '.full', 'Replace the shaft seal, that fixed mine right away' ) ) ) );
		}
	}
	if ( 'https://byname.co.uk/' === $url ) {
		return array( 'response' => array( 'code' => 200, 'message' => '' ), 'headers' => array(), 'cookies' => array(), 'filename' => null, 'body' => '<p>No link</p>' );
	}
	if ( preg_match( '~^https://(rival-[a-z])\.test/$~', $url, $m ) ) {
		$log[] = array( 'm' => $m[1] );
		return array( 'response' => array( 'code' => 200, 'message' => '' ), 'headers' => array(), 'cookies' => array(), 'filename' => null, 'body' => '<a href="https://www.youtube.com/@rivalpumps?sub=1">YouTube</a>' );
	}
	$body = json_decode( (string) ( $args['body'] ?? '' ), true );
	if ( false !== strpos( $url, 'generativelanguage.googleapis.com' ) || false !== strpos( $url, 'api.anthropic.com' ) || false !== strpos( $url, 'openai.com' ) || false !== strpos( $url, 'openrouter.ai' ) ) {
		$prompt = $body['contents'][0]['parts'][0]['text'] ?? ( $body['messages'][0]['content'][0]['text'] ?? ( $body['messages'][1]['content'][0]['text'] ?? '' ) );
		$log[]  = array( 'm' => 'ai', 'p' => $prompt );
		$answer = $ai( $prompt );
		$text   = null === $answer ? 'not json' : "```json\n" . wp_json_encode( $answer ) . "\n```";
		return $reply( 200, array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => $text ) ) ) ) ), 'content' => array( array( 'type' => 'text', 'text' => $text ) ), 'choices' => array( array( 'message' => array( 'content' => $text ) ) ) ) );
	}
	return new WP_Error( 'blocked', 'No outside requests in this test: ' . $url );
};
add_filter( 'pre_http_request', $mock, 1, 3 );
$calls = static function ( $m ) use ( &$log ) {
	return count( array_filter( $log, static fn( $l ) => $l['m'] === $m ) );
};
$finish = static function () use ( $Y ) {
	for ( $i = 0; $i < 40 && 'running' === $Y::state()['status']; $i++ ) {
		$Y::run_batch( 5 );
	}
	return $Y::state();
};

// Also when the run dies halfway (wp_die, a fatal): it works on the site's real settings.
$done    = false;
$cleanup = static function () use ( &$done, &$posts, $keep, $mock, $Y ) {
	global $wpdb;
	if ( $done ) {
		return;
	}
	$done = true;
	remove_filter( 'pre_http_request', $mock, 1 );
	$wpdb->delete( TWTAEO_Visibility_Store::checks_table(), array( 'run_id' => 'yt-test-run' ) );
	$wpdb->delete( TWTAEO_Visibility_Store::runs_table(), array( 'id' => 'yt-test-run' ) );
	$Y::purge_all();
	$wpdb->query( 'TRUNCATE ' . $Y::table( 'questions' ) );
	foreach ( $posts as $id ) {
		if ( is_int( $id ) ) {
			TWTAEO_Content_Index::delete_source( 'post', $id );
			wp_delete_post( $id, true );
		}
	}
	foreach ( $keep as $o => $v ) {
		null === $v ? delete_option( $o ) : update_option( $o, $v );
	}
};
register_shutdown_function( $cleanup );

try {
	// ── Settings ─────────────────────────────────────────────────────────────
	$s = (array) get_option( 'twtaeo_settings', array() );
	unset( $s['api_youtube'] );
	$s['ai_enrich_provider'] = 'gemini';
	$s['api_gemini']         = 'test-key';
	update_option( 'twtaeo_settings', $s );
	delete_option( $Y::SETTINGS );
	$ok( 'monthly unless told otherwise', 'monthly' === $Y::settings( 'schedule' ) );
	$ok( 'two years and three comments unless told otherwise', 24 === $Y::settings( 'months' ) && 3 === $Y::settings( 'min' ) );
	$ok( 'directories start unticked', 0 === $Y::rival( 'www.bbb.org', array() )['on'] && 1 === $Y::rival( 'notbbb.org', array() )['on'] && 1 === $Y::rival( 'bbb.org', array( 'bbb.org' => array( 'on' => 1, 'id' => 'x', 'name' => '' ) ) )['on'] );
	foreach ( array( array( 'Setting up FUSION  360 posts', 'fusion 360', true ), array( 'My hobbies', 'hobby', false ), array( 'Is C++ (old) ok?', 'c++ (old)', true ), array( 'Don’t panic', "don't", true ), array( 'réparer ça', 'ça', true ), array( 'spindles', 'spindle', false ), array( '主軸の修理', '修理', true ), array( 'a/b test', 'a/b', true ) ) as $t ) {
		$ok( 'negative: ' . $t[1] . ' in ' . $t[0], $t[2] === $Y::has_negative( $t[0], array( $t[1] ) ) );
	}
	$form = array( 'keywords' => "pumps\n pumps \nwidgets", 'min' => 10, 'ai' => 1, 'schedule' => 'weekly', 'country' => 'us', 'language' => 'en', 'months' => 24 );

	$p = $Y::save_settings( $form + array( 'key' => 'YTKEY12345' ) );
	$ok( 'no key without accepting', 1 === count( $p ) && '' === TWTAEO_Key_Resolver::get( 'youtube' ), $p );
	$ok( 'start refused', is_wp_error( $Y::start() ) );
	$p = $Y::save_settings( $form + array( 'key' => 'YTKEY12345', 'accept' => 1, 'exclude' => "@rival\n@nobody\nnot a channel", 'channels' => 'https://www.youtube.com/channel/UCaaaaaaaaaaaaaaaaaaaaaa' ) );
	$ok( 'key saved', 'YTKEY12345' === TWTAEO_Key_Resolver::get( 'youtube' ) );
	$ok( 'key encrypted', false === strpos( wp_json_encode( get_option( 'twtaeo_settings' ) ), 'YTKEY' ) );
	$ok( 'other settings kept', 'test-key' === get_option( 'twtaeo_settings' )['api_gemini'] );
	$ok( 'bad channels reported', 2 === count( $p ), $p );
	$ok( 'channels resolved', array( 'UC' . str_repeat( 'x', 22 ) ) === array_keys( $Y::settings( 'exclude' ) ) && 1 === count( $Y::settings( 'channels' ) ) );
	$ok( 'keywords cleaned', array( 'pumps', 'widgets' ) === $Y::settings( 'keywords' ), $Y::settings( 'keywords' ) );
	// Five competitors decided about, so none of this site's real ones are looked up.
	$set           = $Y::settings();
	$set['rivals'] = array( 'rival-a.test' => array( 'on' => 1, 'id' => null, 'name' => '' ), 'rival-b.test' => array( 'on' => 0, 'id' => null, 'name' => '' ) ) + array( 'byname.co.uk' => array( 'on' => 1, 'id' => null, 'name' => '' ) ) + array_fill_keys( array( 'd.test', 'e.test' ), array( 'on' => 1, 'id' => '', 'name' => '' ) );
	update_option( $Y::SETTINGS, $set, false );
	$ok( 'channel link', '@abc' === $Y::channel_link( '"https:\/\/www.youtube.com\/@abc"' ) && 'UC' . str_repeat( 'b', 22 ) === $Y::channel_link( 'youtube.com/channel/UC' . str_repeat( 'b', 22 ) . '/videos' ) && '' === $Y::channel_link( 'youtube.com/watch?v=x' ) );
	$ok( 'key not in any URL', false === strpos( wp_json_encode( wp_list_pluck( $log, 'url' ) ), 'YTKEY' ) && 'YTKEY12345' === $log[0]['h']['X-Goog-Api-Key'] );

	// ── A page that answers one of the questions ─────────────────────────────
	$posts[] = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Widget pump oil leaks', 'post_content' => '<p>In cold weather a widget pump can drip oil. A worn shaft seal lets the oil out of the pump. A seal replacement takes 2 hours in our shop.</p>' ) );
	TWTAEO_Doc_Library::index_post( $posts[0] );

	update_option( TWTAEO_Visibility_Types::OPTION_QUESTIONS, array_values( array_filter( (array) TWTAEO_Visibility_Store::load_questions(), static fn( $r ) => is_array( $r ) && 'custom' !== ( $r['source'] ?? '' ) ) ) );

	// ── First run ────────────────────────────────────────────────────────────
	$log = array();
	$ok( 'starts', true === $Y::start() );
	$ok( 'cron scheduled', (bool) wp_next_scheduled( $Y::HOOK_BATCH ) );
	$st = $finish();
	$ok( 'done', 'done' === $st['status'], $st );
	$ok( 'searches', 4 === $calls( 'search' ), $calls( 'search' ) );
	$ok( 'channel by name, not somebody else\'s', 1 === $calls( 'channel-search' ) && 'By Name!' === $Y::settings( 'rivals' )['byname.co.uk']['name'] && 'UC' . str_repeat( 'n', 22 ) === $Y::settings( 'rivals' )['byname.co.uk']['id'], $Y::settings( 'rivals' ) );
	$ok( 'competitor looked up once, the unticked one not', 1 === $calls( 'rival-a' ) && 0 === $calls( 'rival-b' ) && '@rivalpumps' === $Y::settings( 'rivals' )['rival-a.test']['name'], $Y::settings( 'rivals' ) );
	$ok( 'at most three AI requests', 3 === $calls( 'ai' ), $calls( 'ai' ) );
	$ok( 'off-topic video left out before its comments are read', 1 === $st['offtopic'] && false === strpos( wp_json_encode( array_filter( $log, static fn( $l ) => 'commentThreads' === $l['m'] ) ), $vid( 6 ) ) && false !== strpos( TWTAEO_Page_YouTube_Questions::progress_text( $st ), '1 other video was left out' ), $st );
	$first = array_values( array_filter( $log, static fn( $l ) => 'search' === $l['m'] ) )[0]['q'];
	$ok( 'filters sent', 'US' === $first['regionCode'] && 'relevance' === $first['order'] && ! empty( $first['publishedAfter'] ) );
	$ok( 'names never asked for', false === stripos( wp_json_encode( $log ), 'author' ) );
	$ok( 'videos: few comments and excluded channel dropped', 4 === count( $st['videos'] ), $st['videos'] );
	$ok( 'threads read', 4 === $calls( 'commentThreads' ) );
	$ok( 'full replies only for busy threads', 3 === $calls( 'comments' ), $calls( 'comments' ) );
	$ok( 'counts', 12 === $st['read'] && 9 === $st['asking'] && 9 === $st['analyzed'], $st );
	$ok( 'no comment or video kept once summed up', 0 === (int) $wpdb->get_var( 'SELECT ( SELECT COUNT(*) FROM ' . $Y::table( 'comments' ) . ' ) + ( SELECT COUNT(*) FROM ' . $Y::table( 'videos' ) . ' )' ) && false === get_option( $Y::TOPICS ) );
	$sent = implode( "\n", wp_list_pluck( array_filter( $log, static fn( $l ) => 'ai' === $l['m'] ), 'p' ) );
	$ok( 'nothing personal sent to the AI', false !== strpos( $sent, 'every single start' ) && ! preg_match( '/JaneDoe|Jane Secret|joe@|555-0100|Great video/u', $sent ) );
	$q = $Y::questions();
	$ok( 'two questions', 2 === count( $q ), wp_list_pluck( $q, 'question' ) );
	$ok( 'copied question dropped', 1 === $st['dropped'], $st['dropped'] );
	$ok( 'made-up question dropped', false === strpos( wp_json_encode( $q ), 'Made up' ) );
	$leakq = array_values( array_filter( $q, static fn( $r ) => false !== strpos( $r->question, 'drip' ) ) )[0];
	$costq = array_values( array_filter( $q, static fn( $r ) => false !== strpos( $r->question, 'overhaul' ) ) )[0];
	$ok( 'evidence', 3 === (int) $leakq->comments && 3 === (int) $leakq->videos, $leakq );
	$ok( 'AI text is plain', ! preg_match( '/<|https?:/', wp_json_encode( $leakq->details, JSON_UNESCAPED_SLASHES ) ), $leakq->details );
	$ok( 'what the video left out, in new words only', array( 'Warming it up first' ) === $leakq->details['gaps'], $leakq->details );
	$ok( 'where commenters disagree', 1 === count( $leakq->details['disputes'] ) && 0 === strpos( $leakq->details['disputes'][0], 'The video says any seal fits' ), $leakq->details );
	$ok( 'nothing cited yet', array() === $leakq->details['cited'] );
	$ok( 'AI knows which video a comment is about', false !== strpos( $sent, '"title":"Video 1 & co","about":"About pump 1 by' ) && false !== strpos( $sent, '"v":1' ) );
	foreach ( array( 'That is not correct, the bearings go in first', 'You forgot the coolant check', "This is wrong. Don't do this on a hot spindle" ) as $t ) {
		$ok( 'a correction is kept: ' . $t, $Y::asks_something( $t ) );
	}
	$ok( 'praise is not', ! $Y::asks_something( 'Great job, love this channel' ) && ! $Y::asks_something( 'Best explanation I have seen so far' ) );
	$ok( 'page found', $posts[0] === (int) $leakq->page_id && 'covered' === $leakq->coverage, array( $leakq->page_id, $leakq->coverage ) );
	$ok( 'gap found', 'none' === $costq->coverage && 1 === count( $Y::gaps() ), $costq->coverage );
	$ok( 'state holds no video IDs', false === strpos( wp_json_encode( $Y::state() ), 'vid0' ) );

	// ── Acting on questions ──────────────────────────────────────────────────
	$ok( 'track', true === $Y::track( $leakq ) );
	$saved = array_filter( (array) TWTAEO_Visibility_Store::load_questions(), static fn( $r ) => $r['text'] === $leakq->question && 'custom' === $r['source'] && $r['enabled'] );
	$ok( 'in AI Visibility', 1 === count( $saved ) );
	$ok( 'known as from YouTube', $Y::is_tracked( $leakq->question ) && ! $Y::is_tracked( 'Something I typed?' ) );
	$ok( 'and labelled in AI Visibility', false !== strpos( TWTAEO_Page_AI_Visibility::render_question_list( TWTAEO_Visibility_Store::load_questions() ), '1 of these was generated from YouTube comments.' ) );
	$Y::track( $leakq );
	$ok( 'not twice', 1 === count( array_filter( TWTAEO_Visibility_Store::load_questions(), static fn( $r ) => $r['text'] === $leakq->question ) ) );
	$Y::brief( $leakq );
	$ok( 'brief', 1 === $Y::count( 'briefs' ) );
	$Y::set_status( $costq->id, 'dismissed' );
	$ok( 'dismissed', 0 === $Y::count( 'open' ) && 1 === $Y::count( 'dismissed' ) );

	// ── Draft and checks ─────────────────────────────────────────────────────
	$log = array();
	$ok( 'draft', true === $Y::make_draft( $Y::get( $leakq->id ) ) );
	$ok( 'no comment text sent for the draft', false === strpos( $log[0]['p'], 'every single start' ) && false === strpos( $log[0]['p'], 'fixed mine' ) );
	$row = $Y::get( $leakq->id );
	$ch  = $Y::check( $row->draft['text'], $row->draft['sources'] );
	$ok( 'sourced sentences', 'Widget pump oil leaks' === $ch[0]['source'] && 'Widget pump oil leaks' === $ch[1]['source'], $ch );
	$ok( 'number flagged', in_array( '2', $ch[1]['claims'], true ), $ch[1] );
	$ok( 'invented sentence blocked', '' === $ch[2]['source'], $ch[2] );
	$ok( 'save blocked', 'twtaeo_yt_blocked' === $Y::save_as_post( $row, true, true )->get_error_code() );
	$bad = $Y::check( 'A seal replacement takes 5 hours in our shop.', $row->draft['sources'] );
	$ok( 'wrong number has no source', '' === $bad[0]['source'], $bad );
	$ok( 'copied words found', '' !== $Y::copied( 'Widget pump keeps leaking oil after every single start in winter.', array( $leak ) ) );
	$Y::edit_draft( $row, "A worn shaft seal lets oil out of the widget pump when it is cold.\nA seal replacement takes 2 hours." );
	$row = $Y::get( $leakq->id );
	$ok( 'needs approval', 'twtaeo_yt_approve' === $Y::save_as_post( $row, false, true )->get_error_code() );
	$ok( 'needs claims confirmed', 'twtaeo_yt_approve' === $Y::save_as_post( $row, true, false )->get_error_code() );
	$id = $Y::save_as_post( $row, true, true );
	$ok( 'saved', is_int( $id ), $id );
	$posts[] = $id;
	$ok( 'as a draft', 'draft' === get_post_status( $id ) && $row->question === get_post( $id )->post_title && 2 === substr_count( get_post( $id )->post_content, '<p>' ) );
	$Y::make_draft( $row, 'A rebuild costs $180.' );
	$ok( 'typed facts are a source', 'A rebuild costs $180.' === $Y::get( $row->id )->draft['sources'][0]['text'] && '' !== $Y::check( 'A rebuild costs $180.', $Y::get( $row->id )->draft['sources'] )[0]['source'] );

	// ── A prompt for the owner's own AI program ──────────────────────────────
	$log = array();
	$Y::make_prompt( $Y::get( $leakq->id ), 'We test each pump for 45 minutes.' );
	$row    = $Y::get( $leakq->id );
	$prompt = TWTAEO_YouTube_AI::prompt( $row );
	$ok( 'prompt costs no request and keeps the draft', array() === $log && '' !== $row->draft['text'] );
	$ok( 'prompt holds question, wording, page and facts', false !== strpos( $prompt, $leakq->question ) && false !== strpos( $prompt, 'Why is there oil under my pump?' ) && false !== strpos( $prompt, '[Widget pump oil leaks]' ) && false !== strpos( $prompt, '45 minutes' ) && false !== strpos( $prompt, 'Warming it up first' ), $prompt );
	$ok( 'no comment text in the prompt', false === strpos( $prompt, 'every single start' ) && false === strpos( $prompt, 'fixed mine' ) );
	$Y::edit_draft( $row, 'We grease each pump with 12 grams.', 'We grease each pump with 12 grams.' );
	$row = $Y::get( $leakq->id );
	$ok( 'facts typed later count at once, the old ones no longer', '' !== $Y::check( $row->draft['text'], $row->draft['sources'] )[0]['source'] && false === strpos( wp_json_encode( $row->draft['sources'] ), '45 minutes' ) && 1 < count( $row->draft['sources'] ) );
	$bare = $Y::get( $costq->id );
	$bare->draft = array( 'prompt' => 1, 'sources' => array() );
	$ok( 'prompt without anything on the site asks for facts', false !== strpos( TWTAEO_YouTube_AI::prompt( $bare ), 'Ask me for the facts.' ) );

	// ── Screens ──────────────────────────────────────────────────────────────
	foreach ( array( array(), array( 'view' => 'briefs' ), array( 'view' => 'tracked' ), array( 'view' => 'dismissed' ), array( 'tab' => 'comments' ), array( 'tab' => 'settings' ) ) as $get ) {
		$_GET = $get;
		ob_start();
		TWTAEO_Page_YouTube_Questions::render();
		$html = ob_get_clean();
		$ok( 'screen ' . wp_json_encode( $get ), false !== strpos( $html, 'YouTube Questions' ) && ! preg_match( '/Warning:|Notice:|Deprecated:|YTKEY/', $html ) && substr_count( $html, '<div' ) === substr_count( $html, '</div>' ), substr_count( $html, '<div' ) . '/' . substr_count( $html, '</div>' ) );
		$ok( 'no comments tab with AI', false === strpos( $html, 'tab=comments' ) );
		if ( 'settings' === ( $get['tab'] ?? '' ) ) {
			$ok( 'key help', false !== strpos( $html, 'data-yt-test' ) && false !== strpos( $html, 'aria-controls="twtaeo-yt-help"' ) && false !== strpos( $html, 'console.cloud.google.com/apis/credentials' ) );
			$ok( 'competitors listed', false !== strpos( $html, 'https://www.youtube.com/@rivalpumps' ) && preg_match( '/value="rival-b\.test">/', $html ) && preg_match( '/value="rival-a\.test" checked/', $html ) );
		}
	}
	$_GET = array();
	if ( getenv( 'YT_DUMP' ) ) { // Rendered screens, to look at in a browser.
		foreach ( array( 'questions' => array( 'view' => 'tracked' ), 'dismissed' => array( 'view' => 'dismissed' ), 'comments' => array( 'tab' => 'comments' ), 'settings' => array( 'tab' => 'settings' ) ) as $name => $_GET ) {
			ob_start();
			TWTAEO_Page_YouTube_Questions::render();
			file_put_contents( getenv( 'YT_DUMP' ) . "/$name.html", ob_get_clean() );
		}
		$_GET = array();
	}

	// ── The buttons' requests ────────────────────────────────────────────────
	$die  = static fn() => static function () {
		throw new Exception( 'died' );
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die );
	$ajax = static function ( $what, array $post ) {
		$_POST    = wp_slash( $post );
		$_REQUEST = $_POST;
		ob_start();
		try {
			call_user_func( array( 'TWTAEO_Page_YouTube_Questions', "ajax_$what" ) );
		} catch ( Exception $e ) {
			unset( $e );
		}
		return json_decode( (string) ob_get_clean(), true );
	};
	$n    = array( 'nonce' => wp_create_nonce( TWTAEO_Page_YouTube_Questions::NONCE ) );
	$me   = get_current_user_id();
	$ok( 'no nonce', empty( $ajax( 'act', array( 'do' => 'restore', 'id' => $costq->id ) )['success'] ) );
	wp_set_current_user( 0 );
	$ok( 'no permission', empty( $ajax( 'act', array( 'nonce' => wp_create_nonce( TWTAEO_Page_YouTube_Questions::NONCE ), 'do' => 'restore', 'id' => $costq->id ) )['success'] ) );
	wp_set_current_user( $me );
	$ok( 'still dismissed', 'dismissed' === $Y::get( $costq->id )->status );
	$r = $ajax( 'act', $n + array( 'do' => 'restore', 'id' => $costq->id ) );
	$ok( 'restore', $r['success'] && ! $r['data']['error'] && 'open' === $Y::get( $costq->id )->status, $r );
	$r = $ajax( 'act', $n + array( 'do' => 'dismiss', 'id' => $costq->id ) );
	$ok( 'dismiss', 'dismissed' === $Y::get( $costq->id )->status );
	$r = $ajax( 'act', $n + array( 'do' => 'check', 'id' => $leakq->id, 'text' => "It's our \"zebra\" policy <script>alert(1)</script>" ) );
	$ok( 'edited text escaped, no stray slashes', false === strpos( $r['data']['html'], '<script' ) && false === strpos( $r['data']['html'], '\\' ) && false !== strpos( $r['data']['html'], 'is-bad' ), $r );
	$r = $ajax( 'act', $n + array( 'do' => 'save', 'id' => $leakq->id, 'text' => 'Our zebras juggle purple bananas.', 'approved' => 1, 'confirmed' => 1 ) );
	$ok( 'save blocked over ajax', true === $r['data']['error'], $r );
	$r = $ajax( 'act', $n + array( 'do' => 'prompt', 'id' => $leakq->id, 'text' => 'Tom\'s <b>fact</b>' ) );
	$ok( 'prompt button, and the numbers above the list', ! $r['data']['error'] && false !== strpos( $r['data']['html'], 'data-yt-copy-prompt' ) && false !== strpos( $r['data']['html'], 'Tom&#039;s fact' ) && 1 === $r['data']['counts']['briefs'] && 1 === $r['data']['counts']['dismissed'], $r );
	$ok( 'unknown button', true === $ajax( 'act', $n + array( 'do' => 'x', 'id' => $leakq->id ) )['data']['error'] );
	$ok( 'unknown question', false === $ajax( 'act', $n + array( 'do' => 'brief', 'id' => 99999 ) )['success'] );
	$r = $ajax( 'test', $n );
	$ok( 'key test: works', $r['success'], $r );
	foreach ( array( 'SERVICE_DISABLED' => 'is not enabled', 'API_KEY_SERVICE_BLOCKED' => 'another API', 'API_KEY_IP_ADDRESS_BLOCKED' => '203.0.113.9', 'quota' => 'used up', 'badkey' => 'did not accept' ) as $mode => $says ) {
		$log = array();
		$r   = $ajax( 'test', $n + array( 'key' => 'TYPEDKEY' ) );
		$ok( 'key test: ' . $mode, ! $r['success'] && false !== strpos( $r['data']['message'], $says ) && 1 === count( $log ) && 'videos' === $log[0]['m'] && 'TYPEDKEY' === $log[0]['h']['X-Goog-Api-Key'], $r );
	}
	$mode = 'ok';
	$ok( 'test saves nothing', 'YTKEY12345' === TWTAEO_Key_Resolver::get( 'youtube' ) );
	$log = array();
	$r   = $ajax( 'suggest', $n );
	$ok( 'search ideas for one AI request', $r['success'] && array( 'noisy pump repair', 'pump cost' ) === $r['data']['keywords'] && 1 === $calls( 'ai' ), $r );
	$r = $ajax( 'run', $n );
	$ok( 'progress', $r['success'] && false === $r['data']['running'] && 100 === $r['data']['percent'], $r );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $die );
	$_POST = $_REQUEST = array();

	// ── Second run: questions already handled come back to their row ─────────
	$Y::start();
	$st = $finish();
	$ok( 'second run', 'done' === $st['status'] && 2 === $st['run'], $st['status'] );
	$ok( 'handled questions not listed again', 0 === $Y::count( 'open' ) && 1 === $Y::count( 'dismissed' ) && 1 === $Y::count( 'tracked' ), $Y::count( 'open' ) );
	$ok( 'counts refreshed, not doubled', 3 === (int) $Y::get( $leakq->id )->comments, $Y::get( $leakq->id )->comments );

	// ── Negative keywords ────────────────────────────────────────────────────
	$was = $Y::settings();
	$p = $Y::save_settings( $form + array( 'negative' => "Pumps\nvideo 1\n x \nrebuild\nrebuild" ) );
	$ok( 'saved, one refused for being a keyword and one for length', array( 'video 1', 'rebuild' ) === $Y::settings( 'negative' ) && 2 === count( array_filter( $p, static fn( $m ) => false !== stripos( $m, 'negative keyword' ) ) ), array( $p, $Y::settings( 'negative' ) ) );
	$log = array();
	$Y::start();
	$st = $finish();
	$ok( 'video and comments with one are not read or kept', 'done' === $st['status'] && ! in_array( $vid( 1 ), array_map( static fn( $l ) => $l['q']['videoId'] ?? '', $log ), true ) && 0 < $st['negative'] && false === strpos( implode( ' ', wp_list_pluck( array_filter( $log, static fn( $l ) => 'ai' === $l['m'] ), 'p' ) ), 'What does a rebuild cost' ), $st );
	$ok( 'the AI and the owner are told', false !== strpos( wp_json_encode( $log ), 'not_about' ) && false !== strpos( TWTAEO_Page_YouTube_Questions::progress_text( $st ), 'by your negative keywords' ) );
	$set = $Y::settings();
	$ok( 'still set after a run', array( 'video 1', 'rebuild' ) === $set['negative'] );
	$set['negative'] = array();
	update_option( $Y::SETTINGS, $set, false );
	$wpdb->update( $Y::table( 'questions' ), array( 'status' => 'open' ), array( 'id' => $costq->id ) );
	$add = static function ( $text, $extra = array() ) use ( $wpdb, $Y ) {
		$wpdb->insert( $Y::table( 'questions' ), $extra + array( 'status' => 'open', 'question' => $text, 'details' => '{}', 'draft' => '' ) );
		return (int) $wpdb->insert_id;
	};
	$other  = $add( 'Is a hobby lathe worth it?' );
	$briefd = $add( 'Which hobby pump is quiet?', array( 'briefed' => 1 ) );
	$plain  = $add( 'Which pump is quiet?' );
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die );
	$r = $ajax( 'act', $n + array( 'do' => 'negative', 'id' => $costq->id, 'text' => 'widgets' ) );
	$ok( 'own keyword refused on the button', $r['success'] && $r['data']['error'] && 'open' === $Y::get( $costq->id )->status && array() === $Y::settings( 'negative' ), $r );
	$r = $ajax( 'act', $n + array( 'do' => 'negative', 'id' => $costq->id, 'text' => '  ' ) );
	$ok( 'empty refused', $r['data']['error'], $r );
	$r = $ajax( 'act', $n + array( 'do' => 'negative', 'id' => $costq->id, 'text' => ' Hobby <b></b> ' ) );
	$ok( 'button: saved, this and matching new questions dismissed', $r['success'] && array( 'Hobby' ) === $Y::settings( 'negative' ) && array( (string) $costq->id, (string) $other ) === $r['data']['removed'] && 'dismissed' === $Y::get( $other )->status && false !== strpos( $r['data']['note'], '1 other question' ), $r );
	$ok( 'worked on or without the word: left alone', 'open' === $Y::get( $briefd )->status && 'open' === $Y::get( $plain )->status );
	$Y::add_negative( $Y::get( $plain ), 'HOBBY' );
	$ok( 'not saved twice', array( 'Hobby' ) === $Y::settings( 'negative' ) );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'wp_die_ajax_handler', $die );
	$_POST = $_REQUEST = array();
	$Y::set_status( $plain, 'open' );
	ob_start();
	TWTAEO_Page_YouTube_Questions::render();
	$html = ob_get_clean();
	$ok( 'button on a new question', false !== strpos( $html, 'aria-controls="twtaeo-yt-neg' . $plain . '"' ) && false !== strpos( $html, 'data-do="negative"' ) && substr_count( $html, '<div' ) === substr_count( $html, '</div>' ) );
	if ( getenv( 'YT_DUMP' ) ) {
		file_put_contents( getenv( 'YT_DUMP' ) . '/open.html', $html );
	}
	$Y::start();
	$finish();
	$ok( 'a new run clears new questions nobody touched', null === $Y::get( $plain ) && null !== $Y::get( $briefd ) && null !== $Y::get( $other ) );
	$wpdb->query( 'DELETE FROM ' . $Y::table( 'questions' ) . " WHERE id IN ( $other, $briefd )" );
	update_option( $Y::SETTINGS, $was, false );

	// ── Quota, bad key, AI trouble ───────────────────────────────────────────
	$mode = 'quota';
	$Y::start();
	$st = $finish();
	$ok( 'quota waits', 'waiting' === $st['status'] && $st['resume'] > time() && $st['resume'] < time() + 26 * HOUR_IN_SECONDS, $st );
	$mode        = 'ok';
	$st['resume'] = time() - 1;
	update_option( $Y::STATE, $st, false );
	$Y::run_batch( 5 );
	$ok( 'and goes on', 'done' === $finish()['status'] );
	$mode = 'badkey';
	$Y::start();
	$st = $finish();
	$ok( 'bad key stops the run', 'error' === $st['status'] && false !== strpos( $st['message'], 'did not accept' ), $st );
	$mode = 'ok';
	$Y::resume();
	$ok( 'resume', 'done' === $finish()['status'] );
	$mode = 'pick_down';
	$Y::start();
	$st = $finish();
	$ok( 'AI error while picking stops before any comment', 'error' === $st['status'] && 'pick' === $st['stage'] && 0 === $st['read'], $st );
	$mode = 'ok';
	$Y::resume();
	$ok( 'and goes on from there', 'done' === $finish()['status'] && 9 === $Y::state()['analyzed'] );
	$mode = 'none_fit';
	$Y::start();
	$st = $finish();
	$ok( 'no video fits: says so, nothing read or kept', 'done' === $st['status'] && 0 === $st['read'] && false !== strpos( $st['message'], 'None of the videos fit' ) && 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $Y::table( 'videos' ) ), $st );
	$mode = 'ai_down';
	$Y::start();
	$st = $finish();
	$ok( 'AI error stops, comments kept', 'error' === $st['status'] && 'analyze' === $st['stage'] && 9 === $Y::count_raw(), $st );
	$mode = 'ok';
	$log  = array();
	$Y::resume();
	$ok( 'resume without reading again', 'done' === $finish()['status'] && 0 === $calls( 'search' ) );
	$mode = 'ai_down';
	$Y::start();
	$finish();
	$wpdb->query( 'DELETE FROM ' . $Y::table( 'comments' ) );
	$mode = 'ok';
	$log  = array();
	$Y::resume();
	$ok( 'resume long after: reads again', 'done' === $finish()['status'] && 4 === $calls( 'search' ), $calls( 'search' ) );
	$set       = $Y::settings();
	$set['ai'] = 0;
	update_option( $Y::SETTINGS, $set, false );
	$log = array();
	$Y::start();
	$ok( 'AI off: comments only', 'done' === $finish()['status'] && 0 === $calls( 'ai' ) && 12 === $Y::count_raw() ); // Without AI nothing sorts out video 6.
	$bodies = implode( "\n", $wpdb->get_col( 'SELECT body FROM ' . $Y::table( 'comments' ) ) );
	$ok( 'nothing personal stored', ! preg_match( '/JaneDoe|Jane Secret|joe@|555-0100|😀/u', $bodies ) );
	$ok( 'praise not stored', false === strpos( $bodies, 'Great video' ) );
	$_GET = array( 'tab' => 'comments' );
	ob_start();
	TWTAEO_Page_YouTube_Questions::render();
	$html = ob_get_clean();
	$_GET = array();
	$ok( 'raw list links to YouTube', false !== strpos( $html, 'watch?v=vid00000001&#038;lc=' ) && false !== strpos( $html, 'Source: YouTube' ) );
	$Y::purge_video( $vid( 1 ) );
	$ok( 'one video gone', 9 === $Y::count_raw(), $Y::count_raw() );
	$Y::start();
	$finish();
	$ok( 'and stays out', 9 === $Y::count_raw(), $Y::count_raw() );
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . $Y::table( 'comments' ) . ' SET fetched = %s', gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ) );
	$ok( 'not shown after a week', 0 === $Y::count_raw() );
	$Y::purge_old();
	$ok( 'and deleted', 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $Y::table( 'comments' ) ) );
	$set       = $Y::settings();
	$set['ai'] = 1;
	update_option( $Y::SETTINGS, $set, false );

	// ── Schedule ─────────────────────────────────────────────────────────────
	$st            = $Y::state();
	$st['started'] = time() - 6 * DAY_IN_SECONDS;
	update_option( $Y::STATE, $st, false );
	$Y::run_daily();
	$ok( 'not before a week', 'done' === $Y::state()['status'] );
	$st['started'] = time() - 7 * DAY_IN_SECONDS;
	update_option( $Y::STATE, $st, false );
	$Y::run_daily();
	$ok( 'weekly run starts', 'running' === $Y::state()['status'] );
	$finish();

	// ── Deleting ─────────────────────────────────────────────────────────────
	$row = $Y::get( $leakq->id );
	$ok( 'counts there', $row->comments > 0 );
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . $Y::table( 'questions' ) . ' SET seen = %s', gmdate( 'Y-m-d H:i:s', time() - 29 * DAY_IN_SECONDS ) ) );
	$Y::purge_old();
	$row = $Y::get( $leakq->id );
	$ok( 'counts gone after four weeks, question kept', $row && 0 === (int) $row->comments && 0 === (int) $row->videos );
	$p = $Y::save_settings( $form + array( 'rivals_shown' => array( 'rival-a.test', 'made-up.test' ), 'rivals' => array( 'made-up.test' ) ) );
	$ok( 'competitor dropped, nothing made up', 0 === $Y::settings( 'rivals' )['rival-a.test']['on'] && ! isset( $Y::settings( 'rivals' )['made-up.test'] ) );
	$log = array();
	$Y::start();
	$finish();
	$ok( 'its channel is not searched', 3 === $calls( 'search' ), $calls( 'search' ) );

	// ── What AI answers cite ─────────────────────────────────────────────────
	foreach ( array( 'https://www.youtube.com/watch?v=abcdefghi_1' => 'abcdefghi_1', 'https://youtube.com/watch?t=5&v=abcdefghi-2#x' => 'abcdefghi-2', 'https://youtu.be/abcdefghi_1?si=x' => 'abcdefghi_1', 'https://m.youtube.com/shorts/abcdefghi_1' => 'abcdefghi_1', 'https://youtube.com/' => '', 'https://www.youtube.com/@abc' => '', 'https://evil.test/youtube.com/watch?v=abcdefghi_1' => '' ) as $url => $id ) {
		$ok( 'video in ' . $url, $id === $Y::video_id( $url ), $Y::video_id( $url ) );
	}
	$wpdb->insert( TWTAEO_Visibility_Store::runs_table(), array( 'id' => 'yt-test-run', 'started_at' => current_time( 'mysql', true ), 'status' => 'done' ) );
	foreach ( array( array( 'q1', 'grok', 'https://youtu.be/' . $vid( 7 ) ), array( 'q2', 'gemini', 'https://youtube.com/' ) ) as $r ) {
		$wpdb->insert( TWTAEO_Visibility_Store::checks_table(), array( 'run_id' => 'yt-test-run', 'question_id' => $r[0], 'engine' => $r[1], 'checked_at' => current_time( 'mysql', true ), 'cited_urls' => wp_json_encode( array( $r[2] ) ) ) );
	}
	$mine = static fn( $id, $text, $source ) => array( 'id' => $id, 'text' => $text, 'source' => $source, 'enabled' => true, 'level' => 'company' );
	update_option( TWTAEO_Visibility_Types::OPTION_QUESTIONS, array( $mine( 'c1', 'My own question?', 'custom' ), $mine( 'q1', 'Which pump is best?', 'template' ), $mine( 'q2', 'How do I fix a spindle?', 'template' ), $mine( 'c2', $leakq->question, 'custom' ) ) );
	$got = $Y::cited_videos();
	$ok( 'cited video and engine', array( 'Grok (X)' ) === ( $got['videos'][ $vid( 7 ) ] ?? null ) && in_array( 'q2', $got['questions'], true ), $got );
	$log = array();
	$Y::start();
	$finish();
	$asked = array_values( array_filter( array_map( static fn( $l ) => 'search' === $l['m'] ? ( $l['q']['q'] ?? '' ) : '', $log ) ) );
	$ok( 'YouTube searched for the question, not for the one from YouTube', array( 'pumps', 'widgets', 'How do I fix a spindle?', 'My own question?' ) === $asked, $asked );
	$read = array_values( array_filter( $log, static fn( $l ) => 'commentThreads' === $l['m'] ) );
	$ok( 'cited video read first, whatever its number of comments', $vid( 7 ) === $read[0]['q']['videoId'], wp_list_pluck( $read, 'q' ) );
	$row = $Y::get( $leakq->id );
	$ok( 'a tracked question learns it is cited', array( 'Grok (X)' ) === $row->details['cited'] && 1 === count( $row->details['disputes'] ), $row->details );
	$_GET = array( 'view' => 'tracked' );
	ob_start();
	TWTAEO_Page_YouTube_Questions::render();
	$html = ob_get_clean();
	$_GET = array();
	$ok( 'shown on the card', false !== strpos( $html, 'From a video cited by Grok (X)' ) && false !== strpos( $html, 'Commenters disagree with the video:' ) && false !== strpos( $html, 'the video left out:' ) );

	// ── Videos worth checking ────────────────────────────────────────────────
	$watch = $Y::watch();
	$ok( 'at most five, the cited one first', count( $watch ) <= 5 && count( $watch ) > 1 && isset( $watch[ $vid( 7 ) ] ) && array( 'Grok (X)' ) === $watch[ $vid( 7 ) ]['cited'], $watch );
	$ok( 'plain transcript', 'Hello there run it' === $Y::clean_transcript( "0:27\n27 seconds\nHello there\n1:02:03\n1 hour, 2 minutes, 3 seconds\n0:31 run it" ) );
	$ok( 'caption file', 'Hello there run it' === $Y::clean_transcript( "WEBVTT\nKind: captions\n\n1\n00:00:01.000 --> 00:00:02.000\n<c>Hello there</c>\n\n2\n00:00:02,000 --> 00:00:03,000\nrun it" ) );
	$script = "0:01\n1 second\nplease run the pump for ten minutes before you load it\n0:09\n" . str_repeat( 'any seal fits this pump. ', 20 );
	$log    = array();
	$ok( 'unknown video', is_wp_error( $Y::check_video( 'nosuchvideo', $script ) ) );
	$ok( 'too short', is_wp_error( $Y::check_video( $vid( 7 ), 'hello' ) ) );
	$ok( 'another video\'s transcript', 'twtaeo_yt_other' === $Y::check_video( $vid( 7 ), "https://www.youtube.com/watch?v=abcdefghi_1\n" . $script )->get_error_code() );
	$mode = 'ai_down';
	$ok( 'AI down: still on the list', is_wp_error( $Y::check_video( $vid( 7 ), $script ) ) && isset( $Y::watch()[ $vid( 7 ) ] ) );
	$mode = 'ok';
	$log  = array();
	$got  = $Y::check_video( $vid( 7 ), 'https://www.youtube.com/watch?v=' . $vid( 7 ) . "\n" . $script );
	$ok( 'checked with one request', is_array( $got ) && 1 === count( $log ) && 'ai' === $log[0]['m'] && false === strpos( $log[0]['p'], '1 second' ), $got );
	$row   = $Y::get( $got['question'] );
	$check = $row->details['checked'][0] ?? array();
	$ok( 'result kept on the question', 1 === count( $row->details['checked'] ) && 2 === count( $check['claims'] ) && 'wrong' === $check['claims'][0]['verdict'] && array( 'Seal materials' ) === $check['missing'] && false === strpos( $check['says'], '<' ), $check );
	$ok( 'transcript wording dropped', '' === $check['claims'][0]['note'] && 'Said twice' === $check['claims'][1]['note'], $check );
	$ok( 'transcript not saved anywhere', 0 === (int) $wpdb->get_var( "SELECT ( SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE '%any seal fits this pump%' ) + ( SELECT COUNT(*) FROM " . $Y::table( 'questions' ) . " WHERE details LIKE '%any seal fits this pump%' )" ) );
	$ok( 'off the list, title gone', ! isset( $Y::watch()[ $vid( 7 ) ] ) && '' === get_option( $Y::WATCH )[ $vid( 7 ) ]['title'] );
	$list                 = get_option( $Y::WATCH );
	$old                  = $add( 'Only waiting for a video?' );
	$list['oldvideo_01'] = array( 'title' => 'Old', 'cited' => array(), 'questions' => array( $old ), 'status' => 'open', 'added' => time() );
	update_option( $Y::WATCH, $list, false );
	$ok( 'waiting', isset( $Y::watch()['oldvideo_01'] ) );
	$Y::start();
	$finish();
	$ok( 'next run: checked one not listed again, its own videos replace the old', ! isset( $Y::watch()[ $vid( 7 ) ] ) && ! isset( $Y::watch()['oldvideo_01'] ) && null === $Y::get( $old ) && $Y::watch() && $Y::get( $got['question'] ), $Y::watch() );
	$_GET = array( 'view' => $row->status, 'checked' => '1-cut' );
	ob_start();
	TWTAEO_Page_YouTube_Questions::render();
	$html = ob_get_clean();
	$_GET = array();
	$ok( 'list and result on screen', false !== strpos( $html, 'Videos worth checking' ) && false !== strpos( $html, 'The video does cover this:' ) && false !== strpos( $html, 'only the first part was read' ) && false === strpos( $html, $vid( 7 ) ) );
	$open = (string) array_key_first( $Y::watch() );
	$Y::purge_video( $open );
	$ok( 'removed with its video', ! isset( $Y::watch()[ $open ] ) );
	$old = get_option( $Y::WATCH );
	foreach ( $old as $k => $item ) {
		$old[ $k ]['added'] = time() - 29 * DAY_IN_SECONDS;
	}
	update_option( $Y::WATCH, $old, false );
	$Y::purge_old();
	$ok( 'gone after four weeks', array() === get_option( $Y::WATCH ) );

	// ── From a 2.42.0 test version ───────────────────────────────────────────
	$wpdb->query( 'ALTER TABLE ' . $Y::table( 'questions' ) . ' ADD evidence longtext NOT NULL' );
	update_option( $Y::OPTION_DB, '1' );
	$Y::maybe_create_tables();
	$ok( 'comment IDs dropped, questions kept', ! in_array( 'evidence', $wpdb->get_col( 'DESCRIBE ' . $Y::table( 'questions' ) ), true ) && $Y::get( $leakq->id ) );
	$p = $Y::save_settings( $form + array( 'remove_key' => 1 ) );
	$ok( 'removing the key deletes all', '' === TWTAEO_Key_Resolver::get( 'youtube' ) && 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $Y::table( 'comments' ) ) && $Y::get( $leakq->id ) );

	// ── The free first pass ──────────────────────────────────────────────────
	foreach ( array( 'How do I bleed the line' => 1, 'my furnace won’t start after the filter change' => 1, 'Anyone know what this error means' => 1, 'Why?' => 0, 'Great explanation, you saved me money today' => 0, 'First!' => 0, 'Thanks for sharing this with all of us' => 0 ) as $t => $want ) {
		$ok( 'filter: ' . $t, (bool) $want === (bool) $Y::asks_something( $t ) );
	}
} finally {
	$cleanup();
}
echo "$pass passed, $fail failed\n";
