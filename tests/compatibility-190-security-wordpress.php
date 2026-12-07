<?php
/** Loaded 1.9 compatibility: public gateway and signing security boundaries. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) ) {
	throw new RuntimeException( 'An isolated GetMCP 1.9 fixture is required.' );
}
global $wpdb;
$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$check( \GetMCPExtensions\Runtime::ready(), 'The reviewed runtime must boot.' );
$manager = new \GetMCP\Core\ServerManager();
$tools = new \GetMCP\Core\ToolManager();
$old_user = get_current_user_id();
$row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' );
$old_row = $row_property->getValue();
$old_auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
$options = array();
foreach ( array( 'getmcp_gateway_enabled', 'getmcp_gateway_mode', 'getmcp_gateway_auth_type', 'getmcp_gateway_servers', \GetMCP\Gateway\McpGateway::DISCOVERY_OPTION ) as $option ) { $options[ $option ] = get_option( $option, null ); }
$suffix = substr( wp_generate_uuid4(), 0, 8 );
$server = null; $tool = null; $gateway = null; $second_user = 0; $calls = 0;
$http = static function ( $pre, $args, $url ) use ( &$calls ) {
	if ( 'https://example.org/qa-public-190' !== $url ) { return $pre; }
	foreach ( array_keys( $args['headers'] ?? array() ) as $header ) { if ( 0 === strcasecmp( (string) $header, 'Authorization' ) ) { throw new RuntimeException( 'Gateway credential crossed the public boundary.' ); } }
	++$calls;
	return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"public":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $http, 1, 3 );
try {
	wp_set_current_user( 1 );
	$server = $manager->create( array( 'name' => 'QA 190 public', 'slug' => 'qa-190-public-' . $suffix, 'status' => 'active', 'auth_type' => 'api-key', 'settings' => '{}' ) );
	if ( ! $server ) { throw new RuntimeException( 'Could not create public fixture.' ); }
	$tool = $tools->create( array( 'server_id' => $server->id, 'name' => 'QA public read', 'slug' => 'qa_190_public_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://example.org/qa-public-190', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $tool ) { throw new RuntimeException( 'Could not create public tool.' ); }
	$gateway = $manager->create( array( 'name' => 'QA public gateway', 'slug' => 'qa-190-public-gateway-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => wp_json_encode( array( 'allowed_user_ids' => array( 1 ) ) ), 'settings' => wp_json_encode( array( 'gateway' => array( 'server_ids' => array( $server->id ) ) ) ) ) );
	if ( ! $gateway ) { throw new RuntimeException( 'Could not create public gateway.' ); }
	$wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'server_kind' => 'gateway' ), array( 'id' => $gateway->id ) );
	$gateway = $manager->get( $gateway->id );
	\GetMCPExtensions\PublicGateway180::configure( $server->id, 'https://example.org', \GetMCPExtensions\PublicGateway180::revision( $server ) );
	\GetMCP\Gateway\McpGateway::set_enabled( true );
	\GetMCP\Gateway\McpGateway::set_auth_type( 'oauth' );
	\GetMCP\Gateway\McpGateway::set_mode( 'selected' );
	\GetMCP\Gateway\McpGateway::set_selected_server_ids( array( $server->id ) );
	\GetMCP\Gateway\McpGateway::set_tool_discovery( false );
	\GetMCP\Auth\McpAuth::reset();
	\GetMCP\Auth\McpAuth::set_current_scopes( array( 'mcp:read' ) );
	( new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'auth_mode' ) )->setValue( 'oauth' );
	$row_property->setValue( (object) array( 'id' => 98801, 'user_id' => 1, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer synthetic-account-gateway-credential';
	$router = new \GetMCP\Protocol\JsonRpcRouter( \GetMCP\Gateway\McpGateway::server(), null );
	$name = $server->slug . '__' . $tool->slug;
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ), 'The granted caller sees the explicit public read tool.' );
	$result = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $result['result'] ) && empty( $result['result']['isError'] ) && 1 === $calls, 'The native gateway executes the explicitly public read without forwarding its credential.' );
	$second_user = wp_insert_user( array( 'user_login' => 'qa-190-public-user-' . $suffix, 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber' ) );
	if ( is_wp_error( $second_user ) ) { throw new RuntimeException( 'Could not create second user.' ); }
	$row_property->setValue( (object) array( 'id' => 98802, 'user_id' => $second_user, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ), 'A user without the project grant cannot discover the public tool.' );
	$result = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $result['error'] ) && 1 === $calls, 'A guessed tool name cannot bypass that grant.' );
	$row_property->setValue( (object) array( 'id' => 98803, 'user_id' => 1, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'auth_config' => wp_json_encode( array( 'allowed_user_ids' => array() ) ) ), array( 'id' => $gateway->id ) );
	$result = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $result['error'] ) && 1 === $calls, 'Revoking the project grant immediately refuses a previously listed tool.' );
	$row_property->setValue( (object) array( 'id' => 98804, 'user_id' => 1, 'client_server_id' => 0, 'resource' => 'https://example.org/wrong-resource' ) );
	$raw = array( 'url' => 'https://example.org/qa-public-190', 'method' => 'GET', 'headers' => array( 'Authorization' => 'Bearer entry' ) );
	$check( null === \GetMCPExtensions\PublicGateway180::inject( $raw, $manager->get( $server->id ), $tool, true ), 'A grant for a different OAuth resource is not account-gateway delegation.' );
	echo wp_json_encode( array( 'passed' => $checks, 'fixture' => 'reviewed 1.9 native gateway and synthetic HTTP' ) ) . PHP_EOL;
} finally {
	remove_filter( 'pre_http_request', $http, 1 );
	\GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	if ( null === $old_auth ) { unset( $_SERVER['HTTP_AUTHORIZATION'] ); } else { $_SERVER['HTTP_AUTHORIZATION'] = $old_auth; }
	foreach ( $options as $option => $value ) { if ( null === $value ) { delete_option( $option ); } else { update_option( $option, $value ); } }
	if ( $tool ) { $tools->delete( $tool->id ); }
	foreach ( array( $gateway, $server ) as $item ) { if ( $item ) { $manager->delete( $item->id ); } }
	if ( $second_user && ! is_wp_error( $second_user ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $second_user ); }
}
