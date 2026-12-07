<?php
/** Merge reviewed legacy members into native 1.9 account-gateway discovery. */
namespace GetMCPExtensions;

use GetMCP\Gateway\FeatureHandler;
use GetMCP\Gateway\McpGateway;
use GetMCP\Gateway\ProjectGateway;
use GetMCP\Gateway\ResourcePromptMerger;
use GetMCP\Remote\RemoteException;

final class AccountBridge190 {
	private static array $last_entries = array();
	private static int $legacy_lookup = 0;

	/** Only the legacy handler may enumerate legacy member rows. */
	public static function included_for_legacy(): array {
		++self::$legacy_lookup;
		try { return McpGateway::included_servers(); } finally { --self::$legacy_lookup; }
	}

	public static function native_member( $server ): bool {
		return self::$legacy_lookup > 0 || 'native' === LegacyBridge::kind( $server );
	}
	/** @wp-test feature=compat.190 scenario=account-legacy-discovery */
	public static function publish( array $tools ): array {
		if ( ! Runtime::ready() || ! Runtime::is_reviewed_190() ) { return $tools; }
		$seen = array_fill_keys( array_column( $tools, 'name' ), true );
		self::$last_entries = self::entries();
		foreach ( self::$last_entries as $entry ) {
			$definition = $entry['definition']; $name = $definition['name'] ?? '';
			if ( ! is_string( $name ) || '' === $name || isset( $seen[$name] ) ) { throw new RemoteException( 'Duplicate gateway tool names require review.', -32602 ); }
			$seen[$name] = true; $tools[] = $definition;
		}
		return $tools;
	}

	/** Recheck publication filters and live membership immediately before routing. */
	public static function contains( string $name ): bool {
		self::$last_entries = array();
		$visible = McpGateway::tools();
		foreach ( self::$last_entries as $entry ) {
			if ( $name === ( $entry['definition']['name'] ?? null ) ) { return in_array( $name, array_column( $visible, 'name' ), true ); }
		}
		return false;
	}

	/** The native 1.9 handler already charged the entry gateway for this call. */
	public static function call( $gateway, ?string $session, array $params ): array {
		return \GetMCP\Analytics\CallLogger::via( (int) $gateway->id, static fn() => ( new FeatureHandler( $gateway, $session, null, true ) )->handle( 'tools/call', $params ) );
	}

	/** Keep native resource/prompt names and provide the older gateway aliases. */
	public static function merge_capabilities( $gateway, ?string $session, string $method, array $params, $native ): array {
		$keys = array( 'resources/list' => array( 'resources', 'uri' ), 'resources/templates/list' => array( 'resourceTemplates', 'uriTemplate' ), 'prompts/list' => array( 'prompts', 'name' ) );
		[ $field, $identity ] = $keys[$method];
		$core = $native->handle( $method, array() );
		if ( ! is_array( $core[$field] ?? null ) ) { throw new RemoteException( 'The native gateway catalogue is unavailable.', -32603 ); }
		$items = $core[$field]; $seen = array_fill_keys( array_column( $items, $identity ), true );
		$legacy = new FeatureHandler( $gateway, $session ); $cursor = null; $cursors = array();
		for ( $page = 0; $page < 200; ++$page ) {
			$result = $legacy->handle( $method, null === $cursor ? array() : array( 'cursor' => $cursor ) );
			foreach ( $result[$field] ?? array() as $item ) {
				$key = $item[$identity] ?? null;
				if ( ! is_string( $key ) || '' === $key ) { throw new RemoteException( 'The gateway catalogue contains an invalid identifier.', -32603 ); }
				if ( ! isset( $seen[$key] ) ) { $seen[$key] = true; $items[] = $item; }
			}
			if ( count( $items ) > 10000 ) { throw new RemoteException( 'The gateway catalogue exceeds the supported limit.', -32603 ); }
			$cursor = $result['nextCursor'] ?? null;
			if ( null === $cursor || '' === $cursor ) { return $legacy->page( $method, $items, $params['cursor'] ?? null ); }
			if ( ! is_string( $cursor ) || isset( $cursors[$cursor] ) ) { throw new RemoteException( 'The gateway returned an invalid catalogue cursor.', -32603 ); }
			$cursors[$cursor] = true;
		}
		throw new RemoteException( 'The gateway catalogue exceeds the supported page limit.', -32603 );
	}

	public static function legacy_resource( $gateway, $uri ): bool {
		if ( ! is_string( $uri ) || '' === $uri ) { return false; }
		$scope = ResourcePromptMerger::scope( $gateway );
		if ( $scope && null !== ResourcePromptMerger::resolve_uri( $scope['servers'], $uri ) ) { return false; }
		try { ProjectGateway::resolve_uri( $gateway, $uri ); return true; } catch ( RemoteException $e ) { return false; }
	}

	public static function legacy_prompt( $gateway, ?string $session, $name ): bool {
		if ( ! is_string( $name ) || '' === $name ) { return false; }
		$scope = ResourcePromptMerger::scope( $gateway );
		return $scope && null === ResourcePromptMerger::resolve_prompt( $scope['servers'], $name, $scope['namespaced'], $session );
	}

	private static function entries(): array {
		return ( new FeatureHandler( McpGateway::server(), null ) )->account_extra_tools();
	}
}
