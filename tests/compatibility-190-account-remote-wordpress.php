<?php
/** Native account Gateway must preserve explicitly published legacy remotes. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) || ! get_option( 'getmcp_qa_paid_fixture' ) ) { throw new RuntimeException( 'An isolated licensed-test-double GetMCP 1.9 fixture is required.' ); }
$checks = 0; $check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$manager = new \GetMCP\Core\ServerManager(); $row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' ); $old_row = $row_property->getValue(); $old_user = get_current_user_id();
$options = array(); foreach ( array( 'getmcp_gateway_enabled', 'getmcp_gateway_mode', 'getmcp_gateway_auth_type', 'getmcp_gateway_servers', \GetMCP\Gateway\McpGateway::DISCOVERY_OPTION ) as $key ) { $options[$key] = get_option( $key, null ); }
$suffix = substr( wp_generate_uuid4(), 0, 8 ); $remote = null; $clone = null; $project = null; $project_clone = null; $phantom = null; $second = 0; $hide = null;
try {
	wp_set_current_user( 1 );
	$created = \GetMCP\Gateway\FeatureManager::run( 'save', array( 'kind' => 'remote-mcp', 'name' => 'QA 190 published remote ' . $suffix, 'status' => 'active', 'allowed_user_ids' => array( 1 ), 'remote' => array( 'endpoint' => 'https://example.org/getmcp-qa/json?token=synthetic-private-query', 'auth_mode' => 'shared', 'publish_original' => true ), 'credentials' => array( 'headers' => array( 'Authorization' => 'Bearer fixture-shared' ) ) ) );
	$remote = $manager->get( $created['id'] );
	$phantom = ( new \GetMCP\Core\ToolManager() )->create( array( 'server_id' => $remote->id, 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://8.8.8.8/qa-phantom', 'name' => 'QA phantom', 'slug' => 'qa_phantom', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	$phantom_resource = ( new \GetMCP\Core\ResourceManager() )->create( array( 'server_id' => $remote->id, 'uri' => 'phantom://qa-resource', 'name' => 'QA phantom resource', 'data_source_config' => wp_json_encode( array( 'content' => 'private fixture content' ) ) ) );
	$phantom_prompt = ( new \GetMCP\Core\PromptManager() )->create( array( 'server_id' => $remote->id, 'name' => 'qa-phantom-prompt', 'template_content' => 'private fixture prompt' ) );
	if ( ! $phantom || ! $phantom_resource || ! $phantom_prompt ) { throw new RuntimeException( 'Could not create inconsistent local rows.' ); }
	$clone = $manager->duplicate( $remote->id ); $clone_settings = json_decode( (string) ( $clone->settings ?? '' ), true );
	$check( $clone && 'remote-mcp' === \GetMCPExtensions\LegacyBridge::kind( $clone ) && 'draft' === $clone->status && empty( $clone->outbound_auth_credentials ) && empty( $clone_settings['remote_mcp']['publish_original'] ) && 'https://example.org/getmcp-qa/json' === ( $clone_settings['remote_mcp']['endpoint'] ?? '' ) && array() === \GetMCP\Auth\ServerUserAccess::allowed_ids( $clone ), 'A duplicate legacy remote retains its type but starts as a private draft without credentials or URL query secrets.' );
	$created_project = \GetMCP\Gateway\FeatureManager::run( 'save', array( 'kind' => 'gateway', 'name' => 'QA clone project ' . $suffix, 'status' => 'active', 'allowed_user_ids' => array( 1 ), 'server_ids' => array( $remote->id ) ) );
	$project = $manager->get( $created_project['id'] ); $project_clone = $manager->duplicate( $project->id ); $project_settings = json_decode( (string) ( $project_clone->settings ?? '' ), true );
	$check( $project_clone && 'gateway' === \GetMCPExtensions\LegacyBridge::kind( $project_clone ) && 'draft' === $project_clone->status && array() === ( $project_settings['gateway']['server_ids'] ?? null ) && array() === \GetMCP\Auth\ServerUserAccess::allowed_ids( $project_clone ), 'A duplicate legacy gateway starts as a private draft with no members.' );
	\GetMCP\Gateway\McpGateway::set_enabled( true ); \GetMCP\Gateway\McpGateway::set_auth_type( 'oauth' ); \GetMCP\Gateway\McpGateway::set_mode( 'selected' ); \GetMCP\Gateway\McpGateway::set_selected_server_ids( array( $remote->id ) ); \GetMCP\Gateway\McpGateway::set_tool_discovery( false );
	\GetMCP\Auth\McpAuth::reset(); \GetMCP\Auth\McpAuth::set_current_scopes( array( 'mcp:read' ) ); ( new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'auth_mode' ) )->setValue( 'oauth' );
	$row_property->setValue( (object) array( 'id' => 99201, 'user_id' => 1, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$router = new \GetMCP\Protocol\JsonRpcRouter( \GetMCP\Gateway\McpGateway::server(), null );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$name = \GetMCP\Gateway\ProjectGateway::name( $remote, 'echo' );
	$phantom_name = \GetMCP\Gateway\McpGateway::published_name( $remote, 'qa_phantom' );
	$phantom_call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 100, 'method' => 'tools/call', 'params' => array( 'name' => $phantom_name, 'arguments' => new stdClass() ) ) ) );
	$check( ! in_array( $phantom_name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ) && isset( $phantom_call['error'] ), 'Local rows attached to a legacy remote are neither advertised nor executable through the native account Gateway.' );
	$check( in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ), 'An explicitly published legacy remote remains discoverable through the native account Gateway.' );
	global $wpdb;
	$account_id = (int) \GetMCP\Gateway\McpGateway::server()->id;
	$count = static fn( string $id ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(request_count),0) FROM {$wpdb->prefix}getmcp_rate_limits WHERE identifier=%s", $id ) );
	$account_before = $count( 'server_' . $account_id . '_user1' ); $member_before = $count( 'server_' . $remote->id . '_user1' );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $call['result'] ) && empty( $call['result']['isError'] ), 'The authorized legacy remote can be called through the account Gateway.' );
	$check( $count( 'server_' . $account_id . '_user1' ) === $account_before + 1 && $count( 'server_' . $remote->id . '_user1' ) === $member_before + 1, 'Native account and legacy member work are each charged once.' );
	$log = $wpdb->get_row( $wpdb->prepare( "SELECT entry_server_id,user_id FROM {$wpdb->prefix}getmcp_call_logs WHERE server_id=%d AND method=%s ORDER BY id DESC LIMIT 1", $remote->id, 'tools/call' ) );
	$check( $log && (int) $log->entry_server_id === $account_id && (int) $log->user_id === 1, 'The remote call log identifies the account gateway and caller.' );
	$resources = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 20, 'method' => 'resources/list', 'params' => new stdClass() ) ) );
	$phantom_uri = \GetMCP\Gateway\ResourcePromptMerger::uri_for( $remote, 'phantom://qa-resource' );
	$phantom_read = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 101, 'method' => 'resources/read', 'params' => array( 'uri' => $phantom_uri ) ) ) );
	$check( ! in_array( $phantom_uri, array_column( $resources['result']['resources'] ?? array(), 'uri' ), true ) && isset( $phantom_read['error'] ), 'Local resources attached to a legacy remote remain hidden and unreadable.' );
	$uri = $resources['result']['resources'][0]['uri'] ?? '';
	$read = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 21, 'method' => 'resources/read', 'params' => array( 'uri' => $uri ) ) ) );
	$check( '' !== $uri && ( $read['result']['contents'][0]['uri'] ?? '' ) === $uri, 'Legacy remote resources keep their account-gateway URI and route.' );
	$prompts = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 22, 'method' => 'prompts/list', 'params' => new stdClass() ) ) );
	$phantom_prompt_name = \GetMCP\Gateway\McpGateway::published_name( $remote, 'qa-phantom-prompt' );
	$phantom_get = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 102, 'method' => 'prompts/get', 'params' => array( 'name' => $phantom_prompt_name ) ) ) );
	$check( ! in_array( $phantom_prompt_name, array_column( $prompts['result']['prompts'] ?? array(), 'name' ), true ) && isset( $phantom_get['error'] ), 'Local prompts attached to a legacy remote remain hidden and unreadable.' );
	$prompt = $prompts['result']['prompts'][0]['name'] ?? '';
	$read_prompt = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 23, 'method' => 'prompts/get', 'params' => array( 'name' => $prompt, 'arguments' => array( 'person' => 'QA' ) ) ) ) );
	$check( '' !== $prompt && str_contains( $read_prompt['result']['messages'][0]['content']['text'] ?? '', 'QA' ), 'Legacy remote prompts remain available through the account Gateway.' );
	$hide = static fn( array $items ): array => array_values( array_filter( $items, static fn( $item ): bool => ( $item['name'] ?? '' ) !== $name ) );
	add_filter( 'getmcp_gateway_tools', $hide, 20 );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 24, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 25, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ) && isset( $call['error'] ), 'A native publication filter hides and blocks the legacy tool.' );
	remove_filter( 'getmcp_gateway_tools', $hide, 20 ); $hide = null;
	\GetMCP\Gateway\McpGateway::set_tool_discovery( true );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 26, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$search = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 27, 'method' => 'tools/call', 'params' => array( 'name' => 'search_tools', 'arguments' => array( 'query' => 'echo' ) ) ) ) );
	$found = json_decode( $search['result']['content'][0]['text'] ?? '', true );
	$check( array( 'search_tools', 'call_tool' ) === array_column( $list['result']['tools'] ?? array(), 'name' ) && in_array( $name, array_column( $found['tools'] ?? array(), 'name' ), true ), 'Native discovery mode can search legacy remote tools.' );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 28, 'method' => 'tools/call', 'params' => array( 'name' => 'call_tool', 'arguments' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) ) );
	$check( isset( $call['result'] ) && empty( $call['result']['isError'] ), 'Native discovery mode can call a legacy remote tool.' );
	\GetMCP\Gateway\McpGateway::set_tool_discovery( false );
	$settings = json_decode( $remote->settings, true ); $settings['remote_mcp']['publish_original'] = false; $manager->update( $remote->id, array( 'settings' => wp_json_encode( $settings ) ) );
	$unpublished_list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 103, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$unpublished_call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 104, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( ! in_array( $name, array_column( $unpublished_list['result']['tools'] ?? array(), 'name' ), true ) && isset( $unpublished_call['error'] ), 'Revoking account publication immediately hides and blocks the legacy remote.' );
	$settings['remote_mcp']['publish_original'] = true; $manager->update( $remote->id, array( 'settings' => wp_json_encode( $settings ) ) );
	$second = wp_insert_user( array( 'user_login' => 'qa-remote-190-' . $suffix, 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber' ) );
	if ( is_wp_error( $second ) ) { throw new RuntimeException( 'Could not create synthetic user.' ); }
	$row_property->setValue( (object) array( 'id' => 99202, 'user_id' => $second, 'client_server_id' => 0, 'resource' => \GetMCP\Gateway\McpGateway::resource() ) );
	$list = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list', 'params' => new stdClass() ) ) );
	$check( ! in_array( $name, array_column( $list['result']['tools'] ?? array(), 'name' ), true ), 'A user outside the remote allowlist cannot discover it.' );
	$call = $router->process( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => array( 'name' => $name, 'arguments' => new stdClass() ) ) ) );
	$check( isset( $call['error'] ), 'A guessed remote tool name cannot bypass the user grant.' );
	echo wp_json_encode( array( 'passed' => $checks ) ) . PHP_EOL;
} finally {
	if ( $hide ) { remove_filter( 'getmcp_gateway_tools', $hide, 20 ); }
	\GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	foreach ( $options as $key => $value ) { if ( null === $value ) { delete_option( $key ); } else { update_option( $key, $value ); } }
	foreach ( array( $project_clone, $project, $remote, $clone ) as $item ) { if ( $item ) { $manager->delete( $item->id ); } }
	if ( $second && ! is_wp_error( $second ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $second ); }
}
