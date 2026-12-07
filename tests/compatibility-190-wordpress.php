<?php
/** Loaded 1.9 compatibility: native discovery, legacy work limits and refusal. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) ) {
	throw new RuntimeException( 'An isolated GetMCP 1.9 fixture is required.' );
}
global $wpdb;
$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$check( \GetMCPExtensions\Runtime::ready() && 'vendor-original-1.9.0' === \GetMCPExtensions\Runtime::profile(), 'The reviewed 1.9 runtime must boot.' );
$check( \GetMCPExtensions\Upgrade180::reviewed_core(), 'The loaded core and compatibility adapters must be reviewed.' );
$profile = \GetMCPExtensions\Runtime::inspect( GETMCP_PATH );
$check( \GetMCPExtensions\Upgrade180::reviewed_adapter_files( $profile['classes'] ), 'Every 1.9 adapter must match its reviewed bytes.' );
$altered = $profile['classes'];
$altered['GetMCP\\Gateway\\FeatureHandler'] = 'compat/includes/gateway/class-feature-handler.php';
$check( ! \GetMCPExtensions\Upgrade180::reviewed_adapter_files( $altered ), 'An older gateway handler must not load for 1.9.' );

$manager = new \GetMCP\Core\ServerManager();
$tools = new \GetMCP\Core\ToolManager();
$old_user = get_current_user_id();
$row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' );
$old_row = $row_property->getValue();
$options = array();
foreach ( array( 'getmcp_gateway_enabled', 'getmcp_gateway_mode', 'getmcp_gateway_auth_type', 'getmcp_gateway_servers', \GetMCP\Gateway\McpGateway::DISCOVERY_OPTION ) as $option ) { $options[ $option ] = get_option( $option, null ); }
$suffix = substr( wp_generate_uuid4(), 0, 8 );
$member = null; $gateway = null; $other_gateway = null; $tool = null; $provider = null; $provider_tool = null; $legacy_remote = null; $second_user = 0; $calls = 0; $provider_calls = 0;
$http = static function ( $pre, $args, $url ) use ( &$calls, &$provider_calls ) {
	if ( 'https://api.ouraring.com/qa-190-personal' === $url ) {
		if ( 'Bearer synthetic-190-personal' !== ( $args['headers']['Authorization'] ?? '' ) ) { throw new RuntimeException( 'The personal provider credential was not isolated.' ); }
		++$provider_calls;
		return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"synthetic_health":"private"}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	if ( 'https://8.8.8.8/qa-190-limits' !== $url ) { return $pre; }
	++$calls;
	return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"ok":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $http, 1, 3 );
try {
	wp_set_current_user( 1 );
	$auth = wp_json_encode( array( 'allowed_user_ids' => array( 1 ) ) );
	$member = $manager->create( array( 'name' => 'QA 190 member', 'slug' => 'qa-190-member-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => $auth, 'rate_limit_per_min' => 1, 'settings' => '{}' ) );
	$gateway = $manager->create( array( 'name' => 'QA 190 legacy gateway', 'slug' => 'qa-190-gateway-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => $auth, 'rate_limit_per_min' => 1, 'settings' => wp_json_encode( array( 'gateway' => array( 'server_ids' => array( $member->id ) ) ) ) ) );
	$other_gateway = $manager->create( array( 'name' => 'QA 190 second gateway', 'slug' => 'qa-190-other-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => $auth, 'rate_limit_per_min' => 2, 'settings' => wp_json_encode( array( 'gateway' => array( 'server_ids' => array( $member->id ) ) ) ) ) );
	if ( ! $member || ! $gateway || ! $other_gateway ) { throw new RuntimeException( 'Could not create fixture servers.' ); }
	foreach ( array( $gateway, $other_gateway ) as $item ) { $wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'server_kind' => 'gateway' ), array( 'id' => $item->id ) ); }
	$gateway = $manager->get( $gateway->id ); $other_gateway = $manager->get( $other_gateway->id );
	$invalid_update = false;
	try { $manager->update( $gateway->id, array( 'server_kind' => 'native', 'auth_type' => 'none' ) ); } catch ( \InvalidArgumentException $e ) { $invalid_update = true; }
	$current = $manager->get( $gateway->id );
	$check( $invalid_update && 'gateway' === \GetMCPExtensions\LegacyBridge::kind( $current ) && 'wordpress' === $current->auth_type, 'A legacy gateway authentication downgrade is rejected without changing its stored identity.' );
	$invalid_update = false;
	try { $manager->update( $gateway->id, array( 'auth_type' => null ) ); } catch ( \InvalidArgumentException $e ) { $invalid_update = true; }
	$check( $invalid_update && 'wordpress' === $manager->get( $gateway->id )->auth_type, 'A null authentication type is also refused.' );
	$valid_update = $manager->update( $gateway->id, array( 'server_kind' => 'gateway', 'auth_type' => 'wordpress', 'name' => 'QA 190 renamed gateway' ) );
	$check( $valid_update && 'QA 190 renamed gateway' === $valid_update->name, 'A valid legacy gateway edit remains available.' );
	$export_request = new \WP_REST_Request( 'GET' ); $export_request->set_param( 'id', $gateway->uuid );
	$export = ( new \GetMCP\Api\ServersController() )->export_item( $export_request )->get_data();
	$check( 'getmcp/connections-v1' === ( $export['format'] ?? '' ) && array() === ( $export['connection']['server_ids'] ?? null ) && array() === ( $export['connection']['allowed_user_ids'] ?? null ), 'Export identifies the legacy gateway and requires users and membership to be reselected.' );
	$native_request = new \WP_REST_Request( 'GET' ); $native_request->set_param( 'id', $member->uuid );
	$native_export = ( new \GetMCP\Api\ServersController() )->export_item( $native_request )->get_data();
	$check( 'getmcp/server-v1' === ( $native_export['format'] ?? '' ), 'Native server exports retain the native format.' );
	$legacy_remote = $manager->create( array( 'name' => 'QA export remote', 'slug' => 'qa-190-export-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => $auth, 'outbound_auth_credentials' => wp_json_encode( array( 'token' => 'synthetic-private-credential' ) ), 'settings' => wp_json_encode( array( 'remote_mcp' => array( 'endpoint' => 'https://example.org/mcp?token=synthetic-private-query', 'resource_metadata_url' => 'https://example.org/meta?key=synthetic-private-metadata', 'auth_mode' => 'oauth' ) ) ) ) );
	if ( ! $legacy_remote ) { throw new RuntimeException( 'Could not create synthetic remote export fixture.' ); }
	$wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'server_kind' => 'remote-mcp' ), array( 'id' => $legacy_remote->id ) );
	\GetMCP\Remote\UpstreamConnections::save( $legacy_remote->id, 1, array( 'access_token' => 'synthetic-private-grant', 'expires_at' => time() + 3600 ) );
	$remote_request = new \WP_REST_Request( 'GET' ); $remote_request->set_param( 'id', $legacy_remote->uuid );
	$remote_export = ( new \GetMCP\Api\ServersController() )->export_item( $remote_request )->get_data(); $export_json = wp_json_encode( $remote_export );
	$check( 'getmcp/connections-v1' === ( $remote_export['format'] ?? '' ) && 'https://example.org/mcp' === ( $remote_export['connection']['remote']['endpoint'] ?? '' ) && 'https://example.org/meta' === ( $remote_export['connection']['remote']['resource_metadata_url'] ?? '' ) && ! str_contains( $export_json, 'synthetic-private-' ), 'Legacy remote exports retain a usable connection shape without credentials, grants or URL query secrets.' );
	$tool = $tools->create( array( 'server_id' => $member->id, 'name' => 'QA read', 'slug' => 'qa_190_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://8.8.8.8/qa-190-limits', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $tool ) { throw new RuntimeException( 'Could not create fixture tool.' ); }
	\GetMCP\Auth\McpAuth::reset();
	\GetMCP\Auth\McpAuth::set_current_scopes( array( 'mcp:read' ) );
	( new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'auth_mode' ) )->setValue( 'oauth' );
	$row_property->setValue( (object) array( 'id' => 98701, 'user_id' => 1, 'client_server_id' => $gateway->id, 'resource' => $gateway->get_endpoint_url() ) );
	$names = array_column( \GetMCP\Builtin\BuiltinTools::as_mcp_list(), 'name' );
	$check( ! array_diff( array( 'search_users', 'get_allowed_users', 'set_allowed_users' ), $names ) && ! array_intersect( array( 'search_oauth_users', 'get_oauth_allowed_users', 'set_oauth_allowed_users' ), $names ), 'Native access tools replace duplicate discovery entries.' );
	$old_access = \GetMCP\Builtin\BuiltinTools::call( 'get_oauth_allowed_users', array( 'server_id' => $member->id ) );
	$check( empty( $old_access['isError'] ) && \GetMCP\Builtin\BuiltinTools::has( 'get_oauth_allowed_users' ), 'Existing clients may still call the deprecated read alias.' );
	$builtins = new \GetMCP\Protocol\ToolsCallHandler( \GetMCP\Builtin\BuiltinServer::server(), null );
	$denied = false; try { $builtins->handle( 'tools/call', array( 'name' => 'set_oauth_allowed_users', 'arguments' => array( 'server_id' => $member->id, 'allowed_user_ids' => array() ) ) ); } catch ( \GetMCP\Protocol\JsonRpcException $e ) { $denied = true; }
	$check( $denied && array( 1 ) === \GetMCP\Auth\ServerUserAccess::allowed_ids( $manager->get( $member->id ) ), 'The deprecated write alias keeps the native write-scope and capability checks.' );
	$handler = new \GetMCP\Gateway\FeatureHandler( $gateway, null );
	for ( $i = 0; $i < 3; ++$i ) { $list = $handler->handle( 'tools/list', array() ); }
	$name = $member->slug . '__' . $tool->slug;
	$check( in_array( $name, array_column( $list['tools'] ?? array(), 'name' ), true ), 'Legacy gateway must expose the expected member tool.' );
	$result = $handler->handle( 'tools/call', array( 'name' => $name, 'arguments' => array() ) );
	$check( empty( $result['isError'] ) && 1 === $calls, 'Listing does not consume work limits and the first call executes.' );
	$member_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(request_count) FROM {$wpdb->prefix}getmcp_rate_limits WHERE identifier=%s", 'server_' . $member->id . '_user1' ) );
	$check( 1 === $member_count, 'The delegated member must be charged exactly once.' );
	$denied = false;
	try { $handler->handle( 'tools/call', array( 'name' => $name, 'arguments' => array() ) ); } catch ( \GetMCP\Protocol\JsonRpcException $e ) { $denied = -32000 === $e->get_rpc_code(); }
	$check( $denied && 1 === $calls, 'An exhausted gateway limit refuses work without a second upstream call.' );
	$row_property->setValue( (object) array( 'id' => 98702, 'user_id' => 1, 'client_server_id' => $other_gateway->id, 'resource' => $other_gateway->get_endpoint_url() ) );
	$second = new \GetMCP\Gateway\FeatureHandler( $other_gateway, null );
	$denied = false;
	try { $second->handle( 'tools/call', array( 'name' => $name, 'arguments' => array() ) ); } catch ( \GetMCP\Protocol\JsonRpcException $e ) { $denied = -32000 === $e->get_rpc_code(); }
	$entry_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(request_count) FROM {$wpdb->prefix}getmcp_rate_limits WHERE identifier=%s", 'server_' . $other_gateway->id . '_user1' ) );
	$check( $denied && 1 === $calls && 0 === $entry_count, 'A member limit refusal refunds the gateway work charge.' );

	\GetMCP\Gateway\McpGateway::set_enabled( true );
	\GetMCP\Gateway\McpGateway::set_auth_type( 'oauth' );
	\GetMCP\Gateway\McpGateway::set_mode( 'selected' );
	\GetMCP\Gateway\McpGateway::set_selected_server_ids( array( $member->id ) );
	\GetMCP\Gateway\McpGateway::set_tool_discovery( true );
	$row_property->setValue( (object) array( 'id' => 98703, 'user_id' => 1, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$account = \GetMCP\Gateway\McpGateway::server();
	$router = new \GetMCP\Protocol\JsonRpcRouter( $account, null );
	$response = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$discovery = array_column( $response['result']['tools'] ?? array(), 'name' ); sort( $discovery );
	$check( array( 'call_tool', 'search_tools' ) === $discovery, 'The native 1.9 account-gateway discovery mode must remain active.' );

	$provider = $manager->create( array( 'name' => 'QA 190 personal provider', 'slug' => 'qa-190-oura-' . $suffix, 'status' => 'active', 'auth_type' => 'oauth', 'auth_config' => wp_json_encode( array( 'provider' => 'external', 'authorize_url' => 'https://cloud.ouraring.com/oauth/authorize', 'token_url' => 'https://api.ouraring.com/oauth/token', 'client_id' => 'synthetic-client' ) ), 'settings' => wp_json_encode( array( 'personal_provider' => array( 'allow_all_users' => true, 'allowed_user_ids' => array() ) ) ) ) );
	if ( ! $provider ) { throw new RuntimeException( 'Could not create the synthetic provider server.' ); }
	$provider_tool = $tools->create( array( 'server_id' => $provider->id, 'name' => 'QA 190 personal read', 'slug' => 'qa_190_personal_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://api.ouraring.com/qa-190-personal', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $provider_tool ) { throw new RuntimeException( 'Could not create the synthetic provider tool.' ); }
	\GetMCP\Remote\UpstreamConnections::save( $provider->id, 1, array( 'kind' => 'rest-provider', 'config_hash' => \GetMCPExtensions\ProviderConnections::fingerprint( $provider ), 'access_token' => 'synthetic-190-personal', 'refresh_token' => 'synthetic-refresh', 'expires_at' => time() + 3600 ) );
	\GetMCP\Gateway\McpGateway::set_selected_server_ids( array( $provider->id ) );
	\GetMCP\Gateway\McpGateway::set_tool_discovery( false );
	$account = \GetMCP\Gateway\McpGateway::server(); $router = new \GetMCP\Protocol\JsonRpcRouter( $account, null );
	$response = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$provider_name = $provider->slug . '__' . $provider_tool->slug;
	$check( in_array( $provider_name, array_column( $response['result']['tools'] ?? array(), 'name' ), true ), 'The native account gateway publishes the caller’s verified personal provider.' );
	$response = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => array( 'name' => $provider_name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $response['result'] ) && empty( $response['result']['isError'] ) && 1 === $provider_calls, 'The native gateway executes with the caller’s own provider grant.' );
	$row_property->setValue( (object) array( 'id' => 98705, 'user_id' => 1, 'client_server_id' => 0, 'resource' => 'https://example.org/wrong-resource' ) );
	$response = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 31, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $provider_name, array_column( $response['result']['tools'] ?? array(), 'name' ), true ), 'A personal grant bound to another resource is not published.' );
	$row_property->setValue( (object) array( 'id' => 98706, 'user_id' => 1, 'client_server_id' => $member->id, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$response = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 32, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $provider_name, array_column( $response['result']['tools'] ?? array(), 'name' ), true ), 'A personal grant bound to another client server is not published.' );
	$second_user = wp_insert_user( array( 'user_login' => 'qa-190-user-' . $suffix, 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber' ) );
	if ( is_wp_error( $second_user ) ) { throw new RuntimeException( 'Could not create the synthetic second user.' ); }
	$row_property->setValue( (object) array( 'id' => 98704, 'user_id' => $second_user, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$response = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $provider_name, array_column( $response['result']['tools'] ?? array(), 'name' ), true ), 'A different user cannot inherit the personal provider grant.' );
	echo wp_json_encode( array( 'passed' => $checks, 'fixture' => 'reviewed 1.9 with synthetic gateway and HTTP' ) ) . PHP_EOL;
} finally {
	remove_filter( 'pre_http_request', $http, 1 );
	\GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	foreach ( $options as $name => $value ) { if ( null === $value ) { delete_option( $name ); } else { update_option( $name, $value ); } }
	if ( $tool ) { $tools->delete( $tool->id ); } if ( $provider_tool ) { $tools->delete( $provider_tool->id ); }
	foreach ( array( $gateway, $other_gateway, $member, $provider, $legacy_remote ) as $item ) { if ( $item ) { $manager->delete( $item->id ); } }
	if ( $second_user && ! is_wp_error( $second_user ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $second_user ); }
}
