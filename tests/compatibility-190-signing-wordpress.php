<?php
/** Loaded 1.9 compatibility: native signing and personal provider conflicts. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) ) {
	throw new RuntimeException( 'An isolated GetMCP 1.9 fixture is required.' );
}
$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$check( \GetMCPExtensions\Runtime::ready(), 'The reviewed runtime must boot.' );
$manager = new \GetMCP\Core\ServerManager(); $tools = new \GetMCP\Core\ToolManager();
$row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' ); $old_row = $row_property->getValue();
$old_user = get_current_user_id(); $suffix = substr( wp_generate_uuid4(), 0, 8 );
$signed = null; $broker = null; $signed_tool = null; $broker_tool = null; $calls = 0; $refresh_calls = 0; $token_id = 0;
$http = static function ( $pre, $args, $url ) use ( &$calls, &$refresh_calls ) {
	if ( 'https://api.ouraring.com/oauth/token' === $url ) {
		++$refresh_calls;
		return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"access_token":"synthetic-refreshed","refresh_token":"synthetic-rotated","expires_in":3600}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	if ( 'https://8.8.8.8/qa-signed?foo=bar' !== $url && 'https://api.ouraring.com/qa-sign-broker' !== $url ) { return $pre; }
	++$calls;
	if ( 'https://8.8.8.8/qa-signed?foo=bar' === $url && ( $args['headers']['X-QA-Signature'] ?? '' ) !== hash_hmac( 'sha256', 'foo=bar', 'synthetic-signing-secret' ) ) { throw new RuntimeException( 'Native signing did not sign the actual request.' ); }
	return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"ok":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $http, 1, 3 );
try {
	wp_set_current_user( 1 );
	$credentials = wp_json_encode( array( 'secret' => 'synthetic-signing-secret', 'algorithm' => 'hmac-sha256', 'template' => '{payload}', 'location' => 'header', 'name' => 'X-QA-Signature' ) );
	$signed = $manager->create( array( 'name' => 'QA signed', 'slug' => 'qa-190-signed-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => wp_json_encode( array( 'allowed_user_ids' => array( 1 ) ) ), 'outbound_auth_type' => 'signature', 'outbound_auth_credentials' => $credentials, 'settings' => '{}' ) );
	if ( ! $signed ) { throw new RuntimeException( 'Could not create signed fixture.' ); }
	$signed_tool = $tools->create( array( 'server_id' => $signed->id, 'name' => 'QA signed read', 'slug' => 'qa_190_signed_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://8.8.8.8/qa-signed?foo=bar', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $signed_tool ) { throw new RuntimeException( 'Could not create signed tool.' ); }
	$result = ( new \GetMCP\Execution\ToolExecutor() )->execute( $signed_tool, array(), false, $signed );
	$check( empty( $result['isError'] ) && 1 === $calls, 'The unmodified native signer receives the resolved request and signs it.' );
	$broken = clone $signed; $broken->outbound_auth_credentials = '';
	$refused = false; try { ( new \GetMCP\Execution\ToolExecutor() )->execute( $signed_tool, array(), false, $broken ); } catch ( \Throwable $e ) { $refused = true; }
	$check( $refused && 1 === $calls, 'Missing signing credentials never send an unsigned request.' );
	$broker = $manager->create( array( 'name' => 'QA Oura broker', 'slug' => 'qa-190-broker-' . $suffix, 'status' => 'active', 'auth_type' => 'oauth', 'auth_config' => wp_json_encode( array( 'provider' => 'external', 'authorize_url' => 'https://cloud.ouraring.com/oauth/authorize', 'token_url' => 'https://api.ouraring.com/oauth/token', 'client_id' => 'synthetic-client' ) ), 'auth_credentials' => wp_json_encode( array( 'client_secret' => 'synthetic-client-secret' ) ), 'outbound_auth_type' => 'signature', 'settings' => '{}' ) );
	if ( ! $broker ) { throw new RuntimeException( 'Could not create broker fixture.' ); }
	$broker_tool = $tools->create( array( 'server_id' => $broker->id, 'name' => 'QA broker read', 'slug' => 'qa_190_broker_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://api.ouraring.com/qa-sign-broker', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $broker_tool ) { throw new RuntimeException( 'Could not create broker tool.' ); }
	$row_property->setValue( (object) array( 'id' => 98901, 'user_id' => 0, 'server_id' => $broker->id, 'upstream_access_token' => \GetMCP\Utils\Encryption::encrypt( 'synthetic-broker-token' ), 'upstream_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ) );
	$refused = false; try { ( new \GetMCP\Execution\ToolExecutor() )->execute( $broker_tool, array(), false, $broker ); } catch ( \Throwable $e ) { $refused = true; }
	$check( $refused && 1 === $calls, 'An OAuth broker configured for signing never falls back to an unsigned bearer request.' );
	$refused = false; try { \GetMCPExtensions\ProviderExecution::inject( array( 'url' => 'https://api.ouraring.com/qa-sign-broker', 'method' => 'GET', 'headers' => array() ), $broker, $broker_tool, array(), true ); } catch ( \GetMCP\Remote\RemoteException $e ) { $refused = true; }
	$check( $refused, 'The test path also refuses missing signing credentials when no separate test credentials exist.' );
	$test_override = clone $broker; $test_override->test_auth_type = 'bearer'; $test_override->test_auth_credentials = \GetMCP\Utils\Encryption::encrypt( wp_json_encode( array( 'token' => 'synthetic-test-token' ) ) );
	$check( null === \GetMCPExtensions\ProviderExecution::inject( array( 'url' => 'https://api.ouraring.com/qa-sign-broker', 'method' => 'GET', 'headers' => array() ), $test_override, $broker_tool, array(), true ), 'An explicit separate test credential remains available to the native test injector.' );
	$personal = clone $broker; $personal->outbound_auth_credentials = $signed->outbound_auth_credentials;
	$row_property->setValue( (object) array( 'id' => 98902, 'user_id' => 1, 'server_id' => $broker->id ) );
	$refused = false; try { ( new \GetMCP\Execution\ToolExecutor() )->execute( $broker_tool, array(), false, $personal ); } catch ( \GetMCP\Remote\RemoteException $e ) { $refused = true; }
	$check( $refused && 1 === $calls, 'Personal bearer grants cannot silently replace required request signing.' );
	global $wpdb;
	$token = array( 'client_id' => 0, 'access_token_hash' => hash( 'sha256', $suffix ), 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'upstream_access_token' => \GetMCP\Utils\Encryption::encrypt( 'synthetic-expired' ), 'upstream_refresh_token' => \GetMCP\Utils\Encryption::encrypt( 'synthetic-refresh' ), 'upstream_expires_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) );
	if ( false === $wpdb->insert( $wpdb->prefix . 'getmcp_oauth_tokens', $token ) ) { throw new RuntimeException( 'Could not create synthetic OAuth token.' ); }
	$token_id = (int) $wpdb->insert_id; $token['id'] = $token_id; $token['server_id'] = $broker->id; $token['user_id'] = 0;
	$row_property->setValue( (object) $token );
	$context = \GetMCPExtensions\ProviderExecution::context( $broker );
	$stored = $wpdb->get_row( $wpdb->prepare( "SELECT upstream_access_token, upstream_refresh_token FROM {$wpdb->prefix}getmcp_oauth_tokens WHERE id=%d", $token_id ) );
	$check( 'synthetic-refreshed' === $context['token'] && 1 === $refresh_calls && 'synthetic-refreshed' === \GetMCP\Utils\Encryption::decrypt_strict( $stored->upstream_access_token ) && 'synthetic-rotated' === \GetMCP\Utils\Encryption::decrypt_strict( $stored->upstream_refresh_token ), 'Expired broker grants use the native refresh API and persist rotated credentials.' );
	$token['upstream_refresh_token'] = ''; $row_property->setValue( (object) $token );
	$refused = false; try { \GetMCPExtensions\ProviderExecution::context( $broker ); } catch ( \GetMCP\Remote\RemoteException $e ) { $refused = true; }
	$check( $refused && 1 === $refresh_calls, 'An expired grant without a refresh token fails closed.' );
	$identity_tool = clone $signed_tool;
	$identity_tool->endpoint_url = 'https://8.8.8.8/users/{{caller_user_id}}?tenant={{caller_name}}';
	$resolver = new \GetMCP\Execution\ParameterResolver();
	$resolved = $resolver->resolve( $identity_tool, array( 'caller_user_id' => '99', 'caller_name' => 'forged', 'tenant' => 'forged' ), array(), array( 'caller_user_id' => '1', 'caller_name' => 'actual-user' ) );
	$check( str_contains( $resolved['url'], '/users/1' ) && str_contains( $resolved['url'], 'tenant=actual-user' ) && ! str_contains( $resolved['url'], 'forged' ), 'Tool arguments cannot impersonate native caller placeholders.' );
	$refused = false; try { $resolver->resolve( $identity_tool, array( 'caller_user_id' => '99', 'caller_name' => 'forged' ), array(), array() ); } catch ( \Throwable $e ) { $refused = true; }
	$check( $refused, 'Missing caller identity cannot be filled by client arguments.' );
	echo wp_json_encode( array( 'passed' => $checks, 'fixture' => 'reviewed 1.9 with synthetic signing and HTTP' ) ) . PHP_EOL;
} finally {
	remove_filter( 'pre_http_request', $http, 1 );
	\GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	foreach ( array( $signed_tool, $broker_tool ) as $item ) { if ( $item ) { $tools->delete( $item->id ); } }
	foreach ( array( $signed, $broker ) as $item ) { if ( $item ) { $manager->delete( $item->id ); } }
	if ( $token_id ) { $wpdb->delete( $wpdb->prefix . 'getmcp_oauth_tokens', array( 'id' => $token_id ) ); }
}
