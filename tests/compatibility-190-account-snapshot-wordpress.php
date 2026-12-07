<?php
/** Preserve only authenticated, signed legacy account-gateway delegation. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) ) { throw new RuntimeException( 'An isolated GetMCP 1.9 fixture is required.' ); }
$checks = 0; $check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$manager = new \GetMCP\Core\ServerManager(); $tools = new \GetMCP\Core\ToolManager(); $row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' ); $old_row = $row_property->getValue(); $old_user = get_current_user_id();
$options = array(); foreach ( array( 'getmcp_gateway_enabled', 'getmcp_gateway_mode', 'getmcp_gateway_auth_type', 'getmcp_gateway_servers', \GetMCP\Gateway\McpGateway::DISCOVERY_OPTION, \GetMCPExtensions\LegacyGateway180::OPTION, \GetMCPExtensions\Upgrade180Auto::LEDGER ) as $key ) { $options[$key] = get_option( $key, null ); }
$suffix = substr( wp_generate_uuid4(), 0, 8 ); $member = null; $tool = null; $calls = 0; $restrict = null;
$http = static function ( $pre, $args, $url ) use ( &$calls ) {
	if ( 'https://8.8.8.8/qa-snapshot-190' !== $url ) { return $pre; }
	++$calls; return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"ok":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $http, 1, 3 );
try {
	wp_set_current_user( 1 );
	$member = $manager->create( array( 'name' => 'QA snapshot member', 'slug' => 'qa-snapshot-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => wp_json_encode( array( 'provider' => 'getmcp', 'allowed_user_ids' => array() ) ), 'settings' => '{}' ) );
	if ( ! $member ) { throw new RuntimeException( 'Could not create member.' ); }
	$tool = $tools->create( array( 'server_id' => $member->id, 'name' => 'QA snapshot read', 'slug' => 'qa_snapshot_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://8.8.8.8/qa-snapshot-190', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $tool ) { throw new RuntimeException( 'Could not create tool.' ); }
	\GetMCP\Gateway\McpGateway::set_enabled( true ); \GetMCP\Gateway\McpGateway::set_auth_type( 'oauth' ); \GetMCP\Gateway\McpGateway::set_mode( 'selected' ); \GetMCP\Gateway\McpGateway::set_selected_server_ids( array( $member->id ) ); \GetMCP\Gateway\McpGateway::set_tool_discovery( false );
	\GetMCP\Auth\McpAuth::reset(); \GetMCP\Auth\McpAuth::set_current_scopes( array( 'mcp:read' ) ); ( new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'auth_mode' ) )->setValue( 'oauth' );
	$row_property->setValue( (object) array( 'id' => 99301, 'user_id' => 1, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$router = new \GetMCP\Protocol\JsonRpcRouter( \GetMCP\Gateway\McpGateway::server(), null ); $name = \GetMCP\Gateway\McpGateway::published_name( $member, $tool->slug );
	delete_option( \GetMCPExtensions\LegacyGateway180::OPTION );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ), 'An ungranted member is hidden before a valid legacy snapshot.' );
	$members = array( (string) $member->id => $member->uuid );
	$signature = ( new ReflectionMethod( \GetMCPExtensions\LegacyGateway180::class, 'signature' ) )->invoke( null, $members, array(), false );
	$snapshot = array( 'members' => $members, 'keys' => array(), 'boundary_ambiguous' => false, 'signature' => $signature );
	update_option( \GetMCPExtensions\LegacyGateway180::OPTION, wp_json_encode( $snapshot ), false );
	update_option( \GetMCPExtensions\Upgrade180Auto::LEDGER, wp_json_encode( array( (string) $member->id => 'oauth' ) ), false );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ) && isset( $call['result'] ) && 1 === $calls, 'A valid captured gateway grant remains discoverable and callable without granting direct member access.' );
	$check( ! \GetMCPExtensions\LegacyBridge::can_user_access( 1, $manager->get( $member->id ) ), 'The captured gateway grant does not alter direct member access.' );
	$restrict = static fn( array $servers ): array => array_values( array_filter( $servers, static fn( $server ): bool => (int) $server->id !== (int) $member->id ) );
	add_filter( 'getmcp_gateway_servers', $restrict, 999 );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 31, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 32, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ) && isset( $call['error'] ) && 1 === $calls, 'A server publication filter still removes a captured legacy grant.' );
	remove_filter( 'getmcp_gateway_servers', $restrict, 999 ); $restrict = null;
	$snapshot['members'][(string) $member->id] = wp_generate_uuid4(); update_option( \GetMCPExtensions\LegacyGateway180::OPTION, wp_json_encode( $snapshot ), false );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ) && isset( $call['error'] ) && 1 === $calls, 'A tampered snapshot neither lists nor runs the tool.' );
	echo wp_json_encode( array( 'passed' => $checks ) ) . PHP_EOL;
} finally {
	if ( $restrict ) { remove_filter( 'getmcp_gateway_servers', $restrict, 999 ); }
	remove_filter( 'pre_http_request', $http, 1 ); \GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	foreach ( $options as $key => $value ) { if ( null === $value ) { delete_option( $key ); } else { update_option( $key, $value ); } }
	if ( $tool ) { $tools->delete( $tool->id ); } if ( $member ) { $manager->delete( $member->id ); }
}
