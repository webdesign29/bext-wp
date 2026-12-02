<?php
/**
 * SDK wire auth: loopback SDK calls carry the site's scoped credential
 * (X-Bext-Caller-Site + X-Bext-Sdk-Token) read from the host-provisioned file,
 * fail open when there is none, and never send it in cloud mode.
 *
 * Run: php tests/unit/SdkCredentialTest.php
 *
 * @package Bext\WP
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Env.php';

use Bext\WP\Env;

$GLOBALS['_bext_last_request'] = null;
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args ) {
		$GLOBALS['_bext_last_request'] = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true}' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $res ) {
		return $res['response']['code'] ?? 0;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $res ) {
		return $res['body'] ?? '';
	}
}

$failures = 0;
$check    = function ( $c, $l ) use ( &$failures ) {
	echo ( $c ? '  ok   ' : '  FAIL ' ) . $l . "\n";
	if ( ! $c ) {
		++$failures;
	}
};

$dir  = sys_get_temp_dir() . '/bext-wp-cred-' . getmypid();
@mkdir( $dir, 0700 );
$file = $dir . '/site.json';

$use_file = function ( $path ) {
	add_filter( 'bext/sdk_credential_file', function () use ( $path ) {
		return $path;
	} );
};

// 1. Default path is the host credential dir + app id (the canonical host).
bext_test_reset();
$env = new Env();
$check( $env->sdk_credential_file() === '/run/bext-sdk/credentials/example.test.json', 'default credential path = /run/bext-sdk/credentials/<app id>.json' );

// 2. Missing file -> no credential, no auth headers (fail open, like before).
bext_test_reset();
$use_file( $dir . '/missing.json' );
$env = new Env();
$check( null === $env->sdk_wire_credential(), 'missing file -> no credential' );
$check( array() === $env->sdk_auth_headers(), 'missing file -> no auth headers' );

// 3. Valid file -> headers on the loopback SDK request.
file_put_contents( $file, json_encode( array( 'caller_site' => 'example.test', 'token' => str_repeat( 'ab', 32 ) ) ) . "\n" );
bext_test_reset();
$use_file( $file );
$env = new Env();
$env->sdk_request( 'POST', '/__bext/sdk/email/send', array( 'to' => array( 'a@b.co' ) ) );
$h = $GLOBALS['_bext_last_request']['args']['headers'] ?? array();
$check( ( $h['X-Bext-Caller-Site'] ?? '' ) === 'example.test', 'sends X-Bext-Caller-Site from the file' );
$check( ( $h['X-Bext-Sdk-Token'] ?? '' ) === str_repeat( 'ab', 32 ), 'sends X-Bext-Sdk-Token from the file' );
$check( ( $h['X-Bext-App-Id'] ?? '' ) === 'example.test', 'still sends X-Bext-App-Id' );
$check( 0 === strpos( $GLOBALS['_bext_last_request']['url'], 'http://127.0.0.1/' ), 'loopback endpoint' );

// 4. File is reread per call (root key rotation needs no WP change).
file_put_contents( $file, json_encode( array( 'caller_site' => 'example.test', 'token' => str_repeat( 'cd', 32 ) ) ) );
$check( ( $env->sdk_auth_headers()['X-Bext-Sdk-Token'] ?? '' ) === str_repeat( 'cd', 32 ), 'rotated token picked up on next call' );

// 5. Malformed / unsafe content is ignored.
file_put_contents( $file, 'not json' );
$check( null === $env->sdk_wire_credential(), 'malformed JSON ignored' );
file_put_contents( $file, json_encode( array( 'caller_site' => '../x', 'token' => 't' ) ) );
$check( null === $env->sdk_wire_credential(), 'unsafe caller_site ignored' );
file_put_contents( $file, json_encode( array( 'caller_site' => 'example.test', 'token' => '' ) ) );
$check( null === $env->sdk_wire_credential(), 'empty token ignored' );

// 6. Cloud mode never sends the loopback credential.
file_put_contents( $file, json_encode( array( 'caller_site' => 'example.test', 'token' => 'zz' ) ) );
bext_test_reset();
$use_file( $file );
$GLOBALS['_bext_opts'][ Env::SETTINGS_OPTION ] = array( 'mode' => 'cloud', 'cloud_url' => 'https://cloud.test', 'cloud_token' => 'bearer' );
$env = new Env();
$check( array() === $env->sdk_auth_headers(), 'cloud mode -> no wire-auth headers' );

// 7. Id validation mirrors bext.
$check( Env::is_safe_sdk_id( 'www.aceing.com' ) && Env::is_safe_sdk_id( 'gto-prism' ), 'host-style and prism ids are safe' );
$check( ! Env::is_safe_sdk_id( '' ) && ! Env::is_safe_sdk_id( 'a..b' ) && ! Env::is_safe_sdk_id( 'a/b' ), 'empty, .. and / rejected' );

@unlink( $file );
@rmdir( $dir );

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
