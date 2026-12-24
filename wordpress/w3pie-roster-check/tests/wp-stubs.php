<?php
/**
 * Minimal stand-ins for the WordPress functions the plugin calls.
 */

$GLOBALS['wp_test'] = array();

function wp_test_reset() {
	$GLOBALS['wp_test'] = array(
		'options'  => array(),
		'posts'    => array(),
		'next_id'  => 100,
		'actions'  => array(),
		'response' => null,
		'requests' => array(),
	);
}
wp_test_reset();

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
}

class WP_Post {
	public $ID;
	public $post_type   = 'page';
	public $post_status = 'publish';
	public $post_title  = '';
	public $post_name   = '';
	public $post_content = '';
	public function __construct( $data ) {
		foreach ( $data as $k => $v ) {
			$this->$k = $v;
		}
	}
}

function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
function __( $s ) {
	return $s;
}
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['wp_test']['options'] ) ? $GLOBALS['wp_test']['options'][ $key ] : $default;
}
function update_option( $key, $value ) {
	$GLOBALS['wp_test']['options'][ $key ] = $value;
	return true;
}
function get_post( $id ) {
	return isset( $GLOBALS['wp_test']['posts'][ $id ] ) ? $GLOBALS['wp_test']['posts'][ $id ] : null;
}
function wp_insert_post( $data ) {
	$id                                 = $GLOBALS['wp_test']['next_id']++;
	$data['ID']                         = $id;
	$GLOBALS['wp_test']['posts'][ $id ] = new WP_Post( $data );
	$GLOBALS['wp_test']['actions'][]    = array( 'insert', $id );
	return $id;
}
function wp_update_post( $data ) {
	$post = $GLOBALS['wp_test']['posts'][ $data['ID'] ];
	foreach ( $data as $k => $v ) {
		$post->$k = $v;
	}
	$GLOBALS['wp_test']['actions'][] = array( 'update', $data['ID'] );
	return $data['ID'];
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}
function do_action( $hook, ...$args ) {
	$GLOBALS['wp_test']['actions'][] = array( $hook, $args[0] ?? null );
}
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['wp_test']['requests'][] = array( $url, $args );
	return $GLOBALS['wp_test']['response'];
}
function wp_remote_retrieve_response_code( $r ) {
	return $r['code'];
}
function wp_remote_retrieve_body( $r ) {
	return $r['body'];
}
function wp_remote_retrieve_header( $r, $h ) {
	return $r['headers'][ $h ] ?? '';
}
function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function plugins_url( $path, $file ) {
	return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/' . $path;
}
