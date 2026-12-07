<?php
/** Native project gateway behavior while Extensions adapters are loaded. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) ) { throw new RuntimeException( 'An isolated GetMCP 1.9 fixture is required.' ); }
$checks = 0; $check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$check( \GetMCPExtensions\Runtime::ready(), 'The reviewed runtime must boot.' );
$manager = new \GetMCP\Core\ServerManager(); $tools = new \GetMCP\Core\ToolManager();
$row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' ); $old_row = $row_property->getValue(); $old_user = get_current_user_id();
$suffix = substr( wp_generate_uuid4(), 0, 8 ); $user = 0; $member = null; $bundle = null; $tool = null; $hidden = null; $resource = null; $prompt = null; $resource_filter = null; $calls = 0;
$options = array(); foreach ( array( 'getmcp_gateway_enabled', 'getmcp_gateway_mode', 'getmcp_gateway_auth_type', 'getmcp_gateway_servers', \GetMCP\Gateway\McpGateway::DISCOVERY_OPTION ) as $key ) { $options[$key] = get_option( $key, null ); }
$http = static function ( $pre, $args, $url ) use ( &$calls ) {
	if ( 'https://8.8.8.8/qa-native-190' !== $url ) { return $pre; }
	++$calls; return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"ok":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $http, 1, 3 );
try {
	wp_set_current_user( 1 );
	$user = wp_insert_user( array( 'user_login' => 'qa-native-190-' . $suffix, 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber' ) );
	if ( is_wp_error( $user ) ) { throw new RuntimeException( 'Could not create synthetic user.' ); }
	$member = $manager->create( array( 'name' => 'QA native member', 'slug' => 'qa-native-member-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => wp_json_encode( array( 'allowed_user_ids' => array( 1 ) ) ), 'settings' => '{}' ) );
	if ( ! $member ) { throw new RuntimeException( 'Could not create member.' ); }
	$bundle = $manager->create( array( 'name' => 'QA native project gateway', 'slug' => 'qa-native-gateway-' . $suffix, 'status' => 'active', 'kind' => 'bundle', 'auth_type' => 'wordpress', 'auth_config' => wp_json_encode( array( 'allowed_user_ids' => array( 1, $user ) ) ), 'settings' => '{}' ) );
	if ( ! $bundle ) { throw new RuntimeException( 'Could not create native gateway.' ); }
	$base = array( 'server_id' => $member->id, 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://8.8.8.8/qa-native-190', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) );
	$tool = $tools->create( array_merge( $base, array( 'name' => 'QA visible', 'slug' => 'qa_visible' ) ) );
	$hidden = $tools->create( array_merge( $base, array( 'name' => 'QA hidden', 'slug' => 'qa_hidden' ) ) );
	if ( ! $tool || ! $hidden ) { throw new RuntimeException( 'Could not create native tools.' ); }
	$saved = \GetMCP\Gateway\Bundle::set( $bundle, array( $member->id ), \GetMCP\Gateway\Bundle::revision( array() ), null, array( $member->id => array( 'qa_hidden*' ) ) );
	if ( is_wp_error( $saved ) ) { throw new RuntimeException( $saved->get_error_message() ); }
	\GetMCP\Auth\McpAuth::reset(); \GetMCP\Auth\McpAuth::set_current_scopes( array( 'mcp:read' ) ); ( new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'auth_mode' ) )->setValue( 'oauth' );
	$row_property->setValue( (object) array( 'id' => 99101, 'user_id' => 1, 'client_server_id' => $bundle->id, 'resource' => $bundle->get_endpoint_url() ) );
	$router = new \GetMCP\Protocol\JsonRpcRouter( $bundle, null ); $name = $member->slug . '__' . $tool->slug; $hidden_name = $member->slug . '__' . $hidden->slug;
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass() ) ) ); $names = array_column( $list['result']['tools'] ?? array(), 'name' );
	$check( in_array( $name, $names, true ) && ! in_array( $hidden_name, $names, true ), 'Native gateway hide rules are preserved.' );
	$result = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $result['result'] ) && empty( $result['result']['isError'] ) && 1 === $calls, 'An allowed native gateway tool executes.' );
	$result = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => array( 'name' => $hidden_name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $result['error'] ) && 1 === $calls, 'A hidden tool cannot be invoked by guessing its name.' );
	$row_property->setValue( (object) array( 'id' => 99102, 'user_id' => $user, 'client_server_id' => $bundle->id, 'resource' => $bundle->get_endpoint_url() ) );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ), 'Native member allowlists still narrow project-gateway access.' );
	$result = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $result['error'] ) && 1 === $calls, 'A gateway user excluded from the member cannot call its tool.' );
	$resource = ( new \GetMCP\Core\ResourceManager() )->create( array( 'server_id' => $member->id, 'uri' => 'native://qa-resource', 'name' => 'Native resource', 'data_source_config' => wp_json_encode( array( 'content' => 'native fixture content' ) ) ) );
	$prompt = ( new \GetMCP\Core\PromptManager() )->create( array( 'server_id' => $member->id, 'name' => 'native-prompt', 'template_content' => 'Hello {{person}}', 'arguments' => wp_json_encode( array( array( 'name' => 'person', 'required' => true ) ) ) ) );
	if ( ! $resource || ! $prompt ) { throw new RuntimeException( 'Could not create native resource or prompt.' ); }
	\GetMCP\Gateway\McpGateway::set_enabled( true ); \GetMCP\Gateway\McpGateway::set_auth_type( 'oauth' ); \GetMCP\Gateway\McpGateway::set_mode( 'selected' ); \GetMCP\Gateway\McpGateway::set_selected_server_ids( array( $member->id ) ); \GetMCP\Gateway\McpGateway::set_tool_discovery( false );
	$row_property->setValue( (object) array( 'id' => 99103, 'user_id' => 1, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$account = \GetMCP\Gateway\McpGateway::server(); $router = new \GetMCP\Protocol\JsonRpcRouter( $account, null );
	$native_uri = \GetMCP\Gateway\ResourcePromptMerger::uri_for( $member, 'native://qa-resource' );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/list', 'params' => new stdClass() ) ) );
	$read = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/read', 'params' => array( 'uri' => $native_uri ) ) ) );
	$check( in_array( $native_uri, array_column( $list['result']['resources'] ?? array(), 'uri' ), true ) && 'native fixture content' === ( $read['result']['contents'][0]['text'] ?? '' ), 'Native account resource URIs remain discoverable and readable.' );
	$legacy_uri = \GetMCP\Gateway\ProjectGateway::uri( $account, $member, 'native://qa-resource' );
	$read = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 8, 'method' => 'resources/read', 'params' => array( 'uri' => $legacy_uri ) ) ) );
	$check( in_array( $legacy_uri, array_column( $list['result']['resources'] ?? array(), 'uri' ), true ) && 'native fixture content' === ( $read['result']['contents'][0]['text'] ?? '' ), 'Existing legacy account resource URIs continue to work.' );
	$native_prompt = \GetMCP\Gateway\ToolMerger::name_for( $member, 'native-prompt', \GetMCP\Gateway\McpGateway::namespacing_enabled() );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 9, 'method' => 'prompts/list', 'params' => new stdClass() ) ) );
	$read = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 10, 'method' => 'prompts/get', 'params' => array( 'name' => $native_prompt, 'arguments' => array( 'person' => 'QA' ) ) ) ) );
	$check( in_array( $native_prompt, array_column( $list['result']['prompts'] ?? array(), 'name' ), true ) && str_contains( $read['result']['messages'][0]['content']['text'] ?? '', 'QA' ), 'Native account prompts remain discoverable and callable.' );
	$resource_filter = static function ( array $items, $server ) use ( $member ): array {
		if ( (int) $server->id !== (int) $member->id ) { return $items; }
		for ( $i = 0; $i < 101; ++$i ) { $items[] = array( 'name' => 'QA page ' . $i, 'uri' => 'fixture://page/' . $i ); }
		return $items;
	};
	add_filter( 'getmcp_resources_list', $resource_filter, 10, 2 );
	$cursor = null; $seen = array(); $first_cursor = null;
	for ( $page = 0; $page < 5; ++$page ) {
		$params = null === $cursor ? new stdClass() : array( 'cursor' => $cursor );
		$part = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 11 + $page, 'method' => 'resources/list', 'params' => $params ) ) );
		$seen = array_merge( $seen, array_column( $part['result']['resources'] ?? array(), 'uri' ) );
		$cursor = $part['result']['nextCursor'] ?? null; if ( 0 === $page ) { $first_cursor = $cursor; }
		if ( ! $cursor ) { break; }
	}
	$check( 204 === count( $seen ) && 204 === count( array_unique( $seen ) ) && null === $cursor, 'Native and legacy resource aliases paginate without loss or duplication.' );
	$bad = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 17, 'method' => 'resources/list', 'params' => array( 'cursor' => $first_cursor . 'x' ) ) ) );
	$check( isset( $bad['error'] ), 'A modified combined-catalogue cursor is refused.' );
	remove_filter( 'getmcp_resources_list', $resource_filter, 10 ); $resource_filter = null;
	echo wp_json_encode( array( 'passed' => $checks, 'fixture' => 'native 1.9 project gateway with synthetic HTTP' ) ) . PHP_EOL;
} finally {
	if ( $resource_filter ) { remove_filter( 'getmcp_resources_list', $resource_filter, 10 ); }
	remove_filter( 'pre_http_request', $http, 1 ); \GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	foreach ( $options as $key => $value ) { if ( null === $value ) { delete_option( $key ); } else { update_option( $key, $value ); } }
	if ( $resource ) { ( new \GetMCP\Core\ResourceManager() )->delete( $resource->id ); } if ( $prompt ) { ( new \GetMCP\Core\PromptManager() )->delete( $prompt->id ); }
	foreach ( array( $tool, $hidden ) as $item ) { if ( $item ) { $tools->delete( $item->id ); } }
	foreach ( array( $bundle, $member ) as $item ) { if ( $item ) { $manager->delete( $item->id ); } }
	if ( $user && ! is_wp_error( $user ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $user ); }
}
