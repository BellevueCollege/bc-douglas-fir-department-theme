<?php
/**
 * Stored XSS tests for the SEO meta box.
 *
 * A contributor saves Custom Page Title through the theme's save_post handler.
 * The editor then prints that meta box. The title is attacker-controlled text,
 * and these tests require it to stay inside the input's value attribute.
 *
 * The assertions fail while a double quote in the saved title becomes another
 * attribute on that input. They pass once the saved value is encoded for HTML.
 *
 * Run with tests/run-seo-meta-box-stored-xss.sh.
 *
 * @package BC_Douglas_Fir
 */

$theme_directory = dirname( __DIR__ );
$wordpress_path  = getenv( 'WORDPRESS_PATH' );
if ( ! is_string( $wordpress_path ) || '' === $wordpress_path ) {
	fwrite( STDERR, "WORDPRESS_PATH must point at a WordPress 7.0 install.\n" );
	exit( 2 );
}

require rtrim( $wordpress_path, '/' ) . '/wp-load.php';
require ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require ABSPATH . 'wp-admin/includes/screen.php';
require ABSPATH . 'wp-admin/includes/post.php';
require ABSPATH . 'wp-admin/includes/template.php';
require $theme_directory . '/inc/seo/seo.php';

const SEO_NONCE_ACTION             = 'seo.php';
const SEO_TITLE_FIELD              = '_seo_custom_page_title';
const SEO_KEYWORDS_FIELD           = '_seo_meta_keywords';
const SEO_DESCRIPTION_FIELD        = '_seo_meta_description';
const PLACEHOLDER_PASSWORD         = 'placeholder-password';
const ATTRIBUTE_BREAKOUT_PAYLOAD   = '" autofocus onfocus="alert(1)';
const CLICK_BREAKOUT_PAYLOAD       = '" onclick="alert(1)';
const TEXTAREA_BREAKOUT_PAYLOAD    = '</textarea><img src=x onerror=alert(1)>';
const BENIGN_CUSTOM_PAGE_TITLE     = 'Spring course list';
const ALLOWED_TITLE_INPUT_ATTRIBUTES = array( 'type', 'name', 'id', 'value', 'size' );

$failures = array();

/**
 * Record a failed assertion.
 *
 * @param string $name    Test name.
 * @param string $message What was wrong.
 */
function seo_xss_fail( $name, $message ) {
	global $failures;
	$failures[] = $name . ': ' . $message;
	fwrite( STDERR, "FAIL {$name}: {$message}\n" );
}

/**
 * Record a passing assertion.
 *
 * @param string $name Test name.
 */
function seo_xss_pass( $name ) {
	fwrite( STDOUT, "PASS {$name}\n" );
}

/**
 * Return a user id for a login, creating the user when needed.
 *
 * @param string $login User login.
 * @param string $role  Role slug.
 * @return int
 */
function seo_xss_user( $login, $role ) {
	$existing = get_user_by( 'login', $login );
	if ( $existing instanceof WP_User ) {
		$existing->set_role( $role );
		return (int) $existing->ID;
	}

	$user_id = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => PLACEHOLDER_PASSWORD,
			'user_email' => $login . '@example.com',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $user_id ) ) {
		throw new RuntimeException( $user_id->get_error_message() );
	}

	return (int) $user_id;
}

/**
 * Create a post owned by the user who will save its SEO fields.
 *
 * @param int    $author_id  Author user id.
 * @param string $post_type  Post type.
 * @param string $post_status Status that still grants the author's edit capability.
 * @return int
 */
function seo_xss_create_post( $author_id, $post_type, $post_status ) {
	wp_set_current_user( $author_id );
	$post_id = wp_insert_post(
		array(
			'post_title'  => 'Review queue item',
			'post_status' => $post_status,
			'post_type'   => $post_type,
			'post_author' => $author_id,
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		throw new RuntimeException( $post_id->get_error_message() );
	}

	return (int) $post_id;
}

/**
 * Save SEO fields the way the editor form does.
 *
 * WordPress slashes request data before save_post. The theme unslashes it.
 *
 * @param int   $post_id Post being saved.
 * @param array $fields  Unslashed SEO field values.
 */
function seo_xss_save_fields( $post_id, $fields ) {
	$fields['seo_seo_meta_box_nonce'] = wp_create_nonce( SEO_NONCE_ACTION );
	$_POST                            = add_magic_quotes( $fields );
	$_REQUEST                         = array_merge( $_GET, $_POST );

	$result = wp_update_post(
		array(
			'ID' => $post_id,
		),
		true
	);
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_message() );
	}
}

/**
 * Render the SEO meta box the way the post editor does.
 *
 * @param WP_Post $post Post being edited.
 * @return string Meta box HTML.
 */
function seo_xss_render_meta_box( $post ) {
	$GLOBALS['post'] = $post;
	set_current_screen( $post->post_type );
	add_seo_seo_meta_box();

	ob_start();
	do_meta_boxes( $post->post_type, 'normal', $post );
	return (string) ob_get_clean();
}

/**
 * Load an HTML fragment into a DOM document.
 *
 * @param string $html Fragment or document.
 * @return DOMDocument
 */
function seo_xss_document( $html ) {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	return $document;
}

/**
 * Attribute map for an element id, or null when the element is missing.
 *
 * @param string $html       HTML to parse.
 * @param string $element_id Element id.
 * @return array<string, string>|null
 */
function seo_xss_attributes( $html, $element_id ) {
	$element = seo_xss_document( $html )->getElementById( $element_id );
	if ( ! $element instanceof DOMElement ) {
		return null;
	}

	$attributes = array();
	foreach ( $element->attributes as $attribute ) {
		$attributes[ $attribute->name ] = $attribute->value;
	}

	return $attributes;
}

/**
 * Require a user who can edit this object and cannot publish raw HTML.
 *
 * @param string $name       Test name.
 * @param string $capability Meta capability for the object.
 * @param int    $post_id    Object the capability must apply to.
 * @return bool Whether the user is in that position.
 */
function seo_xss_user_is_low_privilege_editor( $name, $capability, $post_id ) {
	if ( ! current_user_can( $capability, $post_id ) ) {
		seo_xss_fail( $name, "user cannot {$capability} the post they just created" );
		return false;
	}
	if ( current_user_can( 'unfiltered_html' ) ) {
		seo_xss_fail( $name, 'this user already has unfiltered_html' );
		return false;
	}

	return true;
}

/**
 * Save the title payload and the textarea breakout on one post.
 *
 * @param int    $post_id Post being saved.
 * @param string $payload Custom Page Title.
 */
function seo_xss_save_title_and_textareas( $post_id, $payload ) {
	seo_xss_save_fields(
		$post_id,
		array(
			SEO_TITLE_FIELD       => $payload,
			SEO_KEYWORDS_FIELD    => TEXTAREA_BREAKOUT_PAYLOAD,
			SEO_DESCRIPTION_FIELD => TEXTAREA_BREAKOUT_PAYLOAD,
		)
	);
}

/**
 * Report whether the rendered title input kept the payload as its value.
 *
 * @param string $name     Test name.
 * @param int    $post_id  Post whose meta box is rendered.
 * @param string $payload  Expected input value.
 * @return bool Whether the rendered input is safe and preserves the title.
 */
function seo_xss_rendered_title_is_only_a_value( $name, $post_id, $payload ) {
	$html       = seo_xss_render_meta_box( get_post( $post_id ) );
	$attributes = seo_xss_attributes( $html, SEO_TITLE_FIELD );
	if ( null === $attributes ) {
		seo_xss_fail( $name, 'Custom Page Title input was not rendered' );
		return false;
	}

	$unexpected = array_diff( array_keys( $attributes ), ALLOWED_TITLE_INPUT_ATTRIBUTES );
	$value      = $attributes['value'] ?? null;
	if ( array() !== $unexpected || $value !== $payload ) {
		$rendered = wp_json_encode( $attributes );
		seo_xss_fail( $name, "title broke out of the value attribute: {$rendered}" );
		return false;
	}

	$image_count = seo_xss_document( $html )->getElementsByTagName( 'img' )->length;
	if ( $image_count > 0 ) {
		seo_xss_fail( $name, 'textarea breakout rendered an image element' );
		return false;
	}

	return true;
}

/**
 * Assert a saved title is still only the input's value after rendering.
 *
 * @param array $scenario name, user_id, post_type, post_status, payload, capability.
 */
function seo_xss_assert_title_stays_in_value( $scenario ) {
	$post_id = seo_xss_create_post( $scenario['user_id'], $scenario['post_type'], $scenario['post_status'] );
	wp_set_current_user( $scenario['user_id'] );
	if ( ! seo_xss_user_is_low_privilege_editor( $scenario['name'], $scenario['capability'], $post_id ) ) {
		return;
	}

	seo_xss_save_title_and_textareas( $post_id, $scenario['payload'] );
	$stored_title = get_post_meta( $post_id, SEO_TITLE_FIELD, true );
	if ( $stored_title !== $scenario['payload'] ) {
		seo_xss_fail( $scenario['name'], 'saved title was changed before rendering' );
		return;
	}

	if ( seo_xss_rendered_title_is_only_a_value( $scenario['name'], $post_id, $scenario['payload'] ) ) {
		seo_xss_pass( $scenario['name'] );
	}
}

/**
 * Role that can edit pages and does not have unfiltered_html.
 *
 * Single-site editors have unfiltered_html. Multisite takes that capability
 * away from everyone except super admins, while edit_pages remains.
 */
function seo_xss_page_editor_role() {
	$role = get_role( 'seo_page_editor' );
	if ( $role instanceof WP_Role ) {
		return;
	}

	add_role(
		'seo_page_editor',
		'SEO Page Editor',
		array(
			'read'                 => true,
			'edit_pages'           => true,
			'edit_published_pages' => true,
			'publish_pages'        => true,
			'delete_pages'         => true,
		)
	);
}

$contributor_id = seo_xss_user( 'seo_contributor', 'contributor' );
seo_xss_page_editor_role();
$page_editor_id = seo_xss_user( 'seo_page_editor', 'seo_page_editor' );
$subscriber_id  = seo_xss_user( 'seo_subscriber', 'subscriber' );

seo_xss_assert_title_stays_in_value(
	array(
		'name'        => 'contributor_custom_page_title_attribute_breakout',
		'user_id'     => $contributor_id,
		'post_type'   => 'post',
		'post_status' => 'pending',
		'payload'     => ATTRIBUTE_BREAKOUT_PAYLOAD,
		'capability'  => 'edit_post',
	)
);

seo_xss_assert_title_stays_in_value(
	array(
		'name'        => 'contributor_custom_page_title_click_handler_breakout',
		'user_id'     => $contributor_id,
		'post_type'   => 'post',
		'post_status' => 'pending',
		'payload'     => CLICK_BREAKOUT_PAYLOAD,
		'capability'  => 'edit_post',
	)
);

seo_xss_assert_title_stays_in_value(
	array(
		'name'        => 'page_editor_without_unfiltered_html_custom_page_title',
		'user_id'     => $page_editor_id,
		'post_type'   => 'page',
		'post_status' => 'draft',
		'payload'     => ATTRIBUTE_BREAKOUT_PAYLOAD,
		'capability'  => 'edit_page',
	)
);

$benign_post_id = seo_xss_create_post( $contributor_id, 'post', 'pending' );
wp_set_current_user( $contributor_id );
seo_xss_save_fields(
	$benign_post_id,
	array(
		SEO_TITLE_FIELD => BENIGN_CUSTOM_PAGE_TITLE,
	)
);
$benign_attributes = seo_xss_attributes(
	seo_xss_render_meta_box( get_post( $benign_post_id ) ),
	SEO_TITLE_FIELD
);
if ( ( $benign_attributes['value'] ?? null ) !== BENIGN_CUSTOM_PAGE_TITLE ) {
	seo_xss_fail( 'benign_custom_page_title_round_trip', 'ordinary title was not kept as the input value' );
} else {
	seo_xss_pass( 'benign_custom_page_title_round_trip' );
}

$protected_post_id = seo_xss_create_post( $contributor_id, 'post', 'pending' );
wp_set_current_user( $contributor_id );
seo_xss_save_fields(
	$protected_post_id,
	array(
		SEO_TITLE_FIELD => BENIGN_CUSTOM_PAGE_TITLE,
	)
);
wp_set_current_user( $subscriber_id );
seo_xss_save_fields(
	$protected_post_id,
	array(
		SEO_TITLE_FIELD => ATTRIBUTE_BREAKOUT_PAYLOAD,
	)
);
$protected_title = get_post_meta( $protected_post_id, SEO_TITLE_FIELD, true );
if ( $protected_title !== BENIGN_CUSTOM_PAGE_TITLE ) {
	seo_xss_fail( 'subscriber_cannot_overwrite_custom_page_title', 'a user who cannot edit the post changed its title' );
} else {
	seo_xss_pass( 'subscriber_cannot_overwrite_custom_page_title' );
}

$other_post_id = seo_xss_create_post( $contributor_id, 'post', 'pending' );
wp_set_current_user( $contributor_id );
seo_xss_save_fields(
	$protected_post_id,
	array(
		SEO_TITLE_FIELD => 'Only this post',
	)
);
$other_title = get_post_meta( $other_post_id, SEO_TITLE_FIELD, true );
if ( '' !== $other_title && false !== $other_title ) {
	seo_xss_fail( 'save_does_not_write_a_different_post', 'saving one post wrote SEO meta onto another post' );
} else {
	seo_xss_pass( 'save_does_not_write_a_different_post' );
}

if ( array() !== $failures ) {
	fwrite( STDERR, count( $failures ) . " assertion(s) failed.\n" );
	exit( 1 );
}

fwrite( STDOUT, "All SEO meta box XSS assertions passed.\n" );
exit( 0 );
