<?php
/** Loaded 1.9 compatibility: shared gateway and member-tool limits. */
if ( 'local' !== wp_get_environment_type() || '1.9.0' !== GETMCP_VERSION || '1' !== getenv( 'GETMCP_190_QA_ENABLE' ) ) { throw new RuntimeException( 'An isolated GetMCP 1.9 fixture is required.' ); }
global $wpdb;
$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void { ++$checks; if ( ! $ok ) { throw new RuntimeException( $message ); } };
$check( \GetMCPExtensions\Runtime::ready(), 'The reviewed runtime must boot.' );
$manager = new \GetMCP\Core\ServerManager(); $tools = new \GetMCP\Core\ToolManager();
$row_property = new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'current_token_row' ); $old_row = $row_property->getValue();
$old_user = get_current_user_id(); $suffix = substr( wp_generate_uuid4(), 0, 8 );
$user = 0; $member = null; $gateway = null; $tool = null; $calls = 0;
$http = static function ( $pre, $args, $url ) use ( &$calls ) {
	if ( 'https://8.8.8.8/qa-shared-190' !== $url ) { return $pre; }
	++$calls; return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{"ok":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $http, 1, 3 );
try {
	$user = wp_insert_user( array( 'user_login' => 'qa-shared-190-' . $suffix, 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber' ) );
	if ( is_wp_error( $user ) ) { throw new RuntimeException( 'Could not create synthetic user.' ); }
	wp_set_current_user( 1 );
	$auth = wp_json_encode( array( 'allowed_user_ids' => array( 1, $user ) ) );
	$member = $manager->create( array( 'name' => 'QA shared member', 'slug' => 'qa-shared-member-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => $auth, 'rate_limit_per_min' => -1, 'settings' => '{}' ) );
	if ( ! $member ) { throw new RuntimeException( 'Could not create member.' ); }
	$gateway = $manager->create( array( 'name' => 'QA shared gateway', 'slug' => 'qa-shared-gateway-' . $suffix, 'status' => 'active', 'auth_type' => 'wordpress', 'auth_config' => $auth, 'rate_limit_per_min' => -1, 'settings' => wp_json_encode( array( 'gateway' => array( 'server_ids' => array( $member->id ) ), 'shared_rate_limit_per_min' => 1 ) ) ) );
	if ( ! $gateway ) { throw new RuntimeException( 'Could not create gateway.' ); }
	$wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'server_kind' => 'gateway' ), array( 'id' => $gateway->id ) );
	$gateway = $manager->get( $gateway->id );
	$tool = $tools->create( array( 'server_id' => $member->id, 'name' => 'QA shared read', 'slug' => 'qa_shared_read', 'status' => 'active', 'tool_type' => 'http', 'http_method' => 'GET', 'endpoint_url' => 'https://8.8.8.8/qa-shared-190', 'input_schema' => array( 'type' => 'object', 'properties' => array() ) ) );
	if ( ! $tool ) { throw new RuntimeException( 'Could not create tool.' ); }
	\GetMCP\Auth\McpAuth::reset(); \GetMCP\Auth\McpAuth::set_current_scopes( array( 'mcp:read' ) );
	( new ReflectionProperty( \GetMCP\Auth\McpAuth::class, 'auth_mode' ) )->setValue( 'oauth' );
	$params = array( 'name' => $member->slug . '__' . $tool->slug, 'arguments' => array() );
	$set_caller = static function ( int $id ) use ( $row_property, $gateway ): void { $row_property->setValue( (object) array( 'id' => 99000 + $id, 'user_id' => $id, 'client_server_id' => $gateway->id, 'resource' => $gateway->get_endpoint_url() ) ); };
	$set_caller( 1 ); $first = new \GetMCP\Gateway\FeatureHandler( $gateway, null ); $first->handle( 'tools/list', array() ); $first->handle( 'tools/call', $params );
	$set_caller( $user ); $second = new \GetMCP\Gateway\FeatureHandler( $gateway, null ); $denied = false;
	try { $second->handle( 'tools/call', $params ); } catch ( \GetMCP\Protocol\JsonRpcException $e ) { $denied = -32000 === $e->get_rpc_code(); }
	$check( $denied && 1 === $calls, 'The gateway shared limit applies across different users and listings consume no work.' );
	$log = $wpdb->get_row( $wpdb->prepare( "SELECT response_status,user_id FROM {$wpdb->prefix}getmcp_call_logs WHERE server_id=%d AND response_status=%s ORDER BY id DESC LIMIT 1", $gateway->id, 'shared_limited' ) );
	$check( $log && (int) $log->user_id === $user, 'A shared-limit refusal is attributed to the caller and marked blocked.' );
	$wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'settings' => wp_json_encode( array( 'gateway' => array( 'server_ids' => array( $member->id ) ) ) ) ), array( 'id' => $gateway->id ) );
	$wpdb->update( $wpdb->prefix . 'getmcp_tools', array( 'shared_rate_limit_per_min' => 1 ), array( 'id' => $tool->id ) );
	$gateway = $manager->get( $gateway->id );
	$set_caller( 1 ); ( new \GetMCP\Gateway\FeatureHandler( $gateway, null ) )->handle( 'tools/call', $params );
	$set_caller( $user ); $denied = false; try { ( new \GetMCP\Gateway\FeatureHandler( $gateway, null ) )->handle( 'tools/call', $params ); } catch ( \GetMCP\Protocol\JsonRpcException $e ) { $denied = -32000 === $e->get_rpc_code(); }
	$check( $denied && 2 === $calls, 'The member tool shared limit applies across callers through a legacy gateway.' );
	echo wp_json_encode( array( 'passed' => $checks, 'fixture' => 'reviewed 1.9 with shared limits and synthetic HTTP' ) ) . PHP_EOL;
} finally {
	remove_filter( 'pre_http_request', $http, 1 ); \GetMCP\Auth\McpAuth::reset(); $row_property->setValue( $old_row ); wp_set_current_user( $old_user );
	if ( $tool ) { $tools->delete( $tool->id ); }
	foreach ( array( $gateway, $member ) as $item ) { if ( $item ) { $manager->delete( $item->id ); } }
	if ( $user && ! is_wp_error( $user ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $user ); }
}
