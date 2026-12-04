<?php
/**
 * Security spec for course-description shortcodes.
 *
 * The multicourse shortcode requests catalog JSON and both shortcodes print
 * catalog fields into HTML. These checks fail while that request uses HTTP
 * or while a field is written into the page without encoding.
 *
 * Run from the theme root:
 * php tests/course-description-xss.php
 *
 * @package BC Douglas Fir Theme
 */

declare(strict_types=1);

const COURSE_CATALOG_HOST = 'www.bellevuecollege.edu';
const COURSE_CATALOG_PATH = '/apis/classes/v1/courses/multiple';
const BENIGN_TITLE_PREFIX = 'Intro';
const BENIGN_COURSE_NUMBER = '101';

/**
 * @var array<int, string>
 */
$requested_urls = array();

/**
 * @var array<int, string>
 */
$http_response_bodies = array();

/**
 * @var array<int, string>
 */
$failures = array();

if ( ! defined( 'CLASSESURL' ) ) {
	// functions.php defines this before it loads the shortcode file.
	define( 'CLASSESURL', '//www.bellevuecollege.edu/classes/All/' );
}

/**
 * Store a shortcode callback the way WordPress does for a valid tag.
 *
 * Mirrors the successful path of add_shortcode() in WordPress 7.1.5
 * wp-includes/shortcodes.php. No shortcode filters are registered by default.
 *
 * @param string   $tag      Shortcode tag.
 * @param callable $callback Callback stored for the tag.
 * @return void
 */
function add_shortcode( $tag, $callback ) {
	global $shortcode_tags;

	if ( '' === trim( (string) $tag ) ) {
		return;
	}

	if ( 0 !== preg_match( '@[<>&/\[\]\x00-\x20=]@', (string) $tag ) ) {
		return;
	}

	$shortcode_tags[ $tag ] = $callback;
}

/**
 * Copy supported shortcode attributes over their defaults.
 *
 * Mirrors shortcode_atts() in WordPress 7.1.5 wp-includes/shortcodes.php
 * when no shortcode_atts_{name} filter is registered. default-filters.php
 * does not register one for these shortcodes.
 *
 * @param array<string, mixed> $pairs     Supported attributes and defaults.
 * @param array<string, mixed> $atts      Attributes passed to the callback.
 * @param string               $shortcode Shortcode name. Unused without a filter.
 * @return array<string, mixed>
 */
function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	unset( $shortcode );

	$atts = (array) $atts;
	$out  = array();

	foreach ( $pairs as $name => $default ) {
		if ( array_key_exists( $name, $atts ) ) {
			$out[ $name ] = $atts[ $name ];
		} else {
			$out[ $name ] = $default;
		}
	}

	return $out;
}

/**
 * Stand-in for wp_remote_get() that returns a queued raw body.
 *
 * WordPress 7.1.5 WP_HTTP_Requests_Response::to_array() puts the transport
 * body in the body element. Requests::parse_response() copies that body
 * from the raw HTTP message with no HTML encoding.
 *
 * @param string               $url  Requested URL.
 * @param array<string, mixed> $args Request arguments. Unused.
 * @return array<string, mixed>
 */
function wp_remote_get( $url, $args = array() ) {
	global $requested_urls, $http_response_bodies;

	unset( $args );

	$requested_urls[] = (string) $url;
	$body             = '';
	if ( array() !== $http_response_bodies ) {
		$body = (string) array_shift( $http_response_bodies );
	}

	return array(
		'headers'  => array(),
		'body'     => $body,
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

/**
 * Encode text the way esc_html() and esc_attr() do for these characters.
 *
 * WordPress 7.1.5 formatting.php sends the string through _wp_specialchars()
 * with ENT_QUOTES. No esc_html or attribute_escape filter is registered
 * in default-filters.php, so the encoded string is what those functions return.
 *
 * @param mixed $text Text to encode.
 * @return string
 */
function encode_html_text( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Escape HTML text.
 *
 * @param mixed $text Text to escape.
 * @return string
 */
function esc_html( $text ) {
	return encode_html_text( $text );
}

/**
 * Escape an HTML attribute.
 *
 * @param mixed $text Attribute text to escape.
 * @return string
 */
function esc_attr( $text ) {
	return encode_html_text( $text );
}

/**
 * Escape a URL for an HTML attribute.
 *
 * Follows the display path of esc_url() in WordPress 7.1.5 formatting.php:
 * characters outside its allowlist are removed, a scheme that is not in
 * wp_allowed_protocols() is rejected, and quotes are encoded.
 *
 * @param mixed         $url       URL to escape.
 * @param string[]|null $protocols Allowed schemes. Null uses the WordPress list.
 * @param string        $context   Display context encodes quotes.
 * @return string
 */
function esc_url( $url, $protocols = null, $context = 'display' ) {
	$url = str_replace( ' ', '%20', ltrim( (string) $url ) );
	$url = (string) preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url );

	if ( '' === $url ) {
		return '';
	}

	$allowed_protocols = array( 'http', 'https', 'ftp', 'ftps', 'mailto' );
	if ( is_array( $protocols ) ) {
		$allowed_protocols = $protocols;
	}

	$scheme = parse_url( $url, PHP_URL_SCHEME );
	if ( is_string( $scheme ) && '' !== $scheme && ! str_starts_with( $url, '/' ) ) {
		$scheme_is_allowed = in_array( strtolower( $scheme ), $allowed_protocols, true );
		if ( ! $scheme_is_allowed ) {
			return '';
		}
	}

	if ( 'display' === $context ) {
		$url = str_replace( "'", '&#039;', $url );
	}

	return $url;
}

/**
 * Keep a limited set of formatting tags and drop script and event handlers.
 *
 * wp_kses_post() in WordPress 7.1.5 kses.php allows the post tag list.
 * That list has no script element. Global attributes from
 * _wp_add_global_attributes() include class and title, not on* handlers.
 * href and src still go through wp_kses_bad_protocol(), which drops javascript:.
 *
 * @param mixed $data HTML from a course description.
 * @return string
 */
function wp_kses_post( $data ) {
	$html = (string) $data;
	$html = (string) preg_replace( '#<(script|style|iframe|object|embed|svg|math)\b[^>]*>.*?</\1>#is', '', $html );
	$html = (string) preg_replace( '#<(script|style|iframe|object|embed|svg|math)\b[^>]*\/?>#is', '', $html );
	$html = (string) preg_replace( '/\son[a-z0-9_-]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html );
	$html = (string) preg_replace( '/\s(href|src)\s*=\s*("|\')\s*(javascript|data|vbscript):[^"\']*\2/i', '', $html );

	return $html;
}

/**
 * Record a failed check.
 *
 * @param bool   $passed  Whether the check passed.
 * @param string $message Check description.
 * @return void
 */
function expect_check( $passed, $message ) {
	global $failures;

	if ( $passed ) {
		echo "PASS {$message}\n";
		return;
	}

	$failures[] = $message;
	echo "FAIL {$message}\n";
}

/**
 * Queue one raw HTTP body and clear the previous request log.
 *
 * @param string $body Response body a catalog server would return.
 * @return void
 */
function queue_http_body( $body ) {
	global $http_response_bodies, $requested_urls;

	$http_response_bodies = array( $body );
	$requested_urls       = array();
}

/**
 * Run a registered shortcode the way do_shortcode_tag() does.
 *
 * WordPress 7.1.5 shortcodes.php calls the stored callback with the parsed
 * attribute array, null enclosed content for a self-closing tag, and the tag.
 *
 * @param string               $tag  Shortcode tag.
 * @param array<string, mixed> $atts Parsed attributes.
 * @return string
 */
function render_registered_shortcode( $tag, $atts ) {
	global $shortcode_tags;

	$callback = $shortcode_tags[ $tag ];

	return (string) call_user_func( $callback, $atts, null, $tag );
}

/**
 * List active HTML sinks in rendered course markup.
 *
 * @param string $html Shortcode output.
 * @return array<int, string> Sink descriptions. Empty when the markup cannot run script.
 */
function executable_markup_sinks( $html ) {
	$sinks = array();

	if ( preg_match( '/<\s*script\b/i', $html ) ) {
		$sinks[] = 'raw script tag';
	}

	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8"><div id="course-root">' . $html . '</div>' );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	return array_values( array_unique( event_handler_sinks( $document, $sinks ) ) );
}

/**
 * Add script elements and on* attributes found in a parsed document.
 *
 * @param DOMDocument        $document Parsed course HTML.
 * @param array<int, string> $sinks    Sinks already found in the raw string.
 * @return array<int, string>
 */
function event_handler_sinks( $document, $sinks ) {
	$nodes = $document->getElementsByTagName( '*' );
	foreach ( $nodes as $node ) {
		if ( 'script' === strtolower( $node->nodeName ) ) {
			$sinks[] = 'script element';
		}

		if ( ! $node->hasAttributes() ) {
			continue;
		}

		foreach ( $node->attributes as $attribute ) {
			$name = strtolower( $attribute->nodeName );
			if ( str_starts_with( $name, 'on' ) ) {
				$sinks[] = 'event handler ' . $name;
			}
		}
	}

	return $sinks;
}

/**
 * Encode one multicourse catalog payload.
 *
 * @param array<string, mixed> $course Course object fields.
 * @return string
 */
function multicourse_json( $course ) {
	return (string) json_encode( array( 'courses' => array( $course ) ) );
}

/**
 * Encode one single-course catalog payload.
 *
 * @param array<string, mixed> $course Course object fields.
 * @return string
 */
function single_course_json( $course ) {
	return (string) json_encode( array( 'course' => $course ) );
}

/**
 * The multicourse request must use HTTPS to the catalog host.
 *
 * @return void
 */
function test_multicourse_catalog_request_uses_https() {
	global $requested_urls;

	$course = array(
		'subject'           => 'ENGL',
		'courseNumber'      => BENIGN_COURSE_NUMBER,
		'title'             => BENIGN_TITLE_PREFIX,
		'isVariableCredits' => false,
		'credits'           => '5',
		'description'       => 'A writing course.',
	);
	queue_http_body( multicourse_json( $course ) );

	$html = render_registered_shortcode(
		'multicoursedescription',
		array(
			'courses'     => 'ENGL 101',
			'description' => 'true',
		)
	);

	expect_check( str_contains( $html, BENIGN_TITLE_PREFIX ), 'multicourse shortcode renders the catalog title' );
	expect_check( array() !== $requested_urls, 'multicourse shortcode requests the catalog' );
	expect_catalog_request_uses_https( $requested_urls[0] ?? '' );
}

/**
 * The catalog request must stay on the college host and use HTTPS.
 *
 * @param string $url URL passed to wp_remote_get().
 * @return void
 */
function expect_catalog_request_uses_https( $url ) {
	$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
	$host   = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
	$path   = (string) parse_url( $url, PHP_URL_PATH );

	expect_check( 'https' === $scheme, 'multicourse catalog URL scheme is https, got ' . $url );
	expect_check( COURSE_CATALOG_HOST === $host, 'multicourse catalog host is unchanged, got ' . $url );
	expect_check( COURSE_CATALOG_PATH === $path, 'multicourse catalog path is unchanged, got ' . $url );
}

/**
 * Catalog fields must not become script or event-handler markup.
 *
 * @param string $label Which shortcode produced the HTML.
 * @param string $html  Rendered HTML.
 * @return void
 */
function expect_course_markup_is_inert( $label, $html ) {
	expect_check( str_contains( $html, BENIGN_TITLE_PREFIX ), $label . ' still shows the course title text' );
	expect_check( str_contains( $html, BENIGN_COURSE_NUMBER ), $label . ' still shows the course number' );

	$sinks = executable_markup_sinks( $html );
	expect_check( array() === $sinks, $label . ' catalog fields are not executable markup: ' . implode( ', ', $sinks ) );
}

/**
 * Subject, number, title, credits, and description from the multicourse JSON.
 *
 * @return void
 */
function test_multicourse_fields_are_not_executable_markup() {
	$course = array(
		'subject'           => "BIO' onmouseover='alert(1)",
		'courseNumber'      => "101' onfocus='alert(2)",
		'title'             => BENIGN_TITLE_PREFIX . ' <script>alert(1)</script>',
		'isVariableCredits' => false,
		'credits'           => '3<img src=x onerror=alert(1)>',
		'description'       => '</p><ScRiPt>alert(document.domain)</ScRiPt><svg onload=alert(1)>',
	);
	queue_http_body( multicourse_json( $course ) );

	$html = render_registered_shortcode(
		'multicoursedescription',
		array(
			'courses'     => 'ENGL 101',
			'description' => 'true',
		)
	);

	expect_course_markup_is_inert( 'multicourse', $html );
}

/**
 * The variable-credit branch prints the credits field too.
 *
 * @return void
 */
function test_multicourse_variable_credits_are_not_executable_markup() {
	$course = array(
		'subject'           => 'CHEM',
		'courseNumber'      => BENIGN_COURSE_NUMBER,
		'title'             => BENIGN_TITLE_PREFIX,
		'isVariableCredits' => true,
		'credits'           => '5<script>alert(1)</script>',
		'description'       => 'Lab course.',
	);
	queue_http_body( multicourse_json( $course ) );

	$html = render_registered_shortcode(
		'multicoursedescription',
		array(
			'courses'     => 'CHEM 101',
			'description' => 'true',
		)
	);

	expect_course_markup_is_inert( 'multicourse variable credits', $html );
}

/**
 * The single-course shortcode prints the same catalog fields.
 *
 * @return void
 */
function test_single_course_fields_are_not_executable_markup() {
	$course = array(
		'subject'           => "ENGL' onmouseover='alert(1)",
		'courseNumber'      => "101' onclick='alert(2)",
		'title'             => BENIGN_TITLE_PREFIX . ' <script>alert(1)</script>',
		'isVariableCredits' => false,
		'credits'           => '5<img src=x onerror=alert(1)>',
		'description'       => '<script>alert(1)</script>',
	);
	queue_http_body( single_course_json( $course ) );

	$html = render_registered_shortcode(
		'coursedescription',
		array(
			'subject'     => 'ENGL',
			'courseid'    => 'A 101',
			'description' => 'true',
		)
	);

	expect_course_markup_is_inert( 'single course', $html );
}

/**
 * The single-course variable-credit branch still prints the title.
 *
 * That branch replaces the credits value with the word "variable", so the
 * credits field is not a sink there. The title is still concatenated.
 *
 * @return void
 */
function test_single_course_variable_credit_title_is_not_executable_markup() {
	$variable = array(
		'subject'           => 'MATH',
		'courseNumber'      => BENIGN_COURSE_NUMBER,
		'title'             => BENIGN_TITLE_PREFIX . ' <script>alert(1)</script>',
		'isVariableCredits' => true,
		'credits'           => '3',
		'description'       => 'Quant course.',
	);
	queue_http_body( single_course_json( $variable ) );

	$variable_html = render_registered_shortcode(
		'coursedescription',
		array(
			'subject'     => 'MATH',
			'courseid'    => 'A 101',
			'description' => 'true',
		)
	);

	expect_course_markup_is_inert( 'single course variable credits', $variable_html );
}

$shortcode_tags = array();

require dirname( __DIR__ ) . '/inc/course-descriptions/course-descriptions.php';

expect_check(
	isset( $shortcode_tags['multicoursedescription'] ),
	'multicoursedescription shortcode is registered when the theme file loads'
);
expect_check(
	isset( $shortcode_tags['coursedescription'] ),
	'coursedescription shortcode is registered when the theme file loads'
);

test_multicourse_catalog_request_uses_https();
test_multicourse_fields_are_not_executable_markup();
test_multicourse_variable_credits_are_not_executable_markup();
test_single_course_fields_are_not_executable_markup();
test_single_course_variable_credit_title_is_not_executable_markup();

if ( array() !== $failures ) {
	echo "\n" . count( $failures ) . " check(s) failed.\n";
	exit( 1 );
}

echo "\nAll course description checks passed.\n";
exit( 0 );
